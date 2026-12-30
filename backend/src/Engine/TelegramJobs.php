<?php

declare(strict_types=1);

namespace App\Engine;

use App\Repository\JobQueue;
use App\Repository\RoomRepository;
use App\Service\Billing\UsageMeter;
use App\Service\ProxyClientService;
use App\Service\TelegramClient;
use App\Service\TelegramException;
use Psr\Log\LoggerInterface;

/**
 * Telegram side of a room: the bot creates one topic per room in the private chat
 * (users cannot create topics) and delivers every public speech there, strictly in order:
 * text first, then a real Telegram voice message when voice is on.
 */
final class TelegramJobs
{
    public const TYPES = ['tg_open', 'tg_deliver'];

    /** How long a delivery waits for its voice clip before sending the text alone. */
    private const VOICE_WAIT_SECONDS = 420;

    public function __construct(
        private readonly RoomRepository $rooms,
        private readonly JobQueue $jobs,
        private readonly TelegramClient $telegram,
        private readonly ProxyClientService $proxy,
        private readonly LoggerInterface $logger,
        private readonly UsageMeter $meter,
    ) {}

    /**
     * @param array<string, mixed> $job
     */
    public function run(array $job): void
    {
        if (!$this->telegram->isConfigured()) {
            return;
        }
        try {
            match ($job['type']) {
                'tg_open' => $this->openTopic($job),
                'tg_deliver' => $this->deliver($job),
            };
        } catch (TelegramException $e) {
            if ($e->getCode() === 429) {
                throw new RetryLater(max(3, $e->retryAfter() + 1), 'Telegram flood control');
            }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $job
     */
    public function onFinalFailure(array $job, string $reason): void
    {
        if ($job['type'] === 'tg_deliver') {
            $this->rooms->updateMessage((int) ($job['payload']['message_id'] ?? 0), ['tg_status' => 'failed'], false);
        }
        $this->logger->warning('Telegram job failed', ['type' => $job['type'], 'room' => $job['room_id'], 'reason' => $reason]);
    }

    /**
     * Creates the room topic (named after the question) and posts the header with the table.
     *
     * @param array<string, mixed> $job
     */
    private function openTopic(array $job): void
    {
        $room = $this->rooms->findById((int) $job['room_id']);
        if ($room === null || $room['tg_thread_id'] !== null) {
            return;
        }
        $chatId = (int) $room['owner_tg_id'];
        $threadId = $this->telegram->createTopic($chatId, '🔮 ' . $room['question']);
        if ($threadId === 0) {
            throw new \RuntimeException('createForumTopic returned no thread id');
        }
        $this->rooms->connection()->executeStatement(
            'UPDATE oracul_room SET tg_thread_id = ?, version = version + 1 WHERE id = ? AND tg_thread_id IS NULL',
            [$threadId, $room['id']]
        );

        $lines = [];
        foreach ($room['seats'] as $seat) {
            $p = $seat['persona'];
            $eff = trim((string) ($seat['reasoning_effort'] ?? ''));
            $modelBadge = $seat['model'] . ($eff !== '' ? ' · ' . $eff : '');
            $lines[] = '- **' . $p['name'] . '**' . (($p['era'] ?? '') !== '' ? ' · ' . $p['era'] : '') . ' — `' . $modelBadge . '`';
        }
        $voice = match ((string) ($room['settings']['voice_mode'] ?? 'off')) {
            'all' => 'голосом озвучивается каждая речь',
            'conclusions' => 'голосом озвучиваются только итоги',
            // Summaries and the Oracle verdict are voiced in every mode (Messages::wantsVoice)
            default => 'речи без озвучки, итоги озвучиваются голосом',
        };
        $this->telegram->sendText($chatId, $threadId, "## 🔮 Совет собрался\n\n**Вопрос:** " . $room['question'] . "\n\n**За столом:**\n" . implode("\n", $lines)
            . "\n\n_Сначала каждый выскажется независимо, потом начнётся живой спор ({$voice}). Пишите или наговаривайте голосовые прямо сюда — стол ответит. Ответ реплаем на речь участника — вопрос лично ему при всех._");
    }

    /**
     * @param array<string, mixed> $job
     */
    private function deliver(array $job): void
    {
        $p = $job['payload'];
        $row = $this->rooms->findMessageById((int) ($p['message_id'] ?? 0));
        if ($row === null || in_array($row['tg_status'], ['sent', 'none'], true)) {
            return;
        }
        $room = $this->rooms->findById((int) $job['room_id']);
        if ($room === null) {
            return;
        }
        if ($room['tg_thread_id'] === null) {
            // tg_open runs first in the same lane; without a topic there is nowhere to deliver
            throw new \RuntimeException('Room topic is not created yet');
        }

        $chatId = (int) $room['owner_tg_id'];
        $threadId = (int) $room['tg_thread_id'];
        $msg = $row['payload'];

        // Text first (once), so the topic shows the speech the moment it is said
        if ($row['tg_message_id'] === null) {
            if (($msg['role'] ?? '') === 'seat' || ($msg['role'] ?? '') === 'oracle') {
                $this->telegram->sendChatAction($chatId, $threadId);
            }
            $replyTo = null;
            if (($msg['reply_to_id'] ?? '') !== '') {
                $parent = $this->rooms->findMessage($room['id'], (string) $msg['reply_to_id']);
                $replyTo = $parent['tg_message_id'] ?? null;
            }
            $role = (string) ($msg['role'] ?? '');
            $voiced = in_array($row['voice_status'], ['pending', 'ready'], true);
            $buttons = $this->buttons($room, $p['buttons'] ?? null);
            if ($voiced && ($role === 'seat' || $role === 'oracle')) {
                // A voice message follows: the text stays folded so the topic is not a wall of text
                $tgId = $this->telegram->sendCollapsed($chatId, $threadId, $this->collapsedHeader($msg), (string) ($msg['content'] ?? ''), $this->format($msg), $buttons, $replyTo);
            } else {
                $tgId = $this->telegram->sendText($chatId, $threadId, $this->format($msg), $buttons, $replyTo);
            }
            $this->rooms->updateMessage($row['db_id'], ['tg_message_id' => $tgId], false);
            $row['tg_message_id'] = $tgId;
        }

        // Then the voice message, when this speech is voiced
        if ($row['voice_status'] === 'pending') {
            $started = (int) ($p['voice_wait_started'] ?? time());
            if (time() - $started < self::VOICE_WAIT_SECONDS) {
                $p['voice_wait_started'] = $started;
                throw new RetryLater(4, 'waiting for the voice clip', $p);
            }
        }
        if ($row['voice_status'] === 'ready' && $row['tg_voice_message_id'] === null) {
            // Billing: a clip generated here (cache miss) belongs to this speech
            $this->meter->attachTo($row['db_id']);
            try {
                $voiceId = $this->sendVoice($chatId, $threadId, $msg, (int) $row['tg_message_id']);
                $this->rooms->updateMessage($row['db_id'], ['tg_voice_message_id' => $voiceId], false);
            } catch (\App\Service\Keys\MissingKeysException) {
                // The clip is gone from the cache and this worker has no voice key of the owner (his keys
                // live in his browser): the text is already in the topic, skip the voice
            }
        }

        $this->rooms->updateMessage($row['db_id'], ['tg_status' => 'sent'], false);
    }

    /**
     * @param array<string, mixed> $msg
     */
    private function sendVoice(int $chatId, int $threadId, array $msg, int $replyTo): int
    {
        $mp3 = $this->proxy->ttsCachePath((string) $msg['content'], (string) ($msg['voice_id'] ?? '') ?: Messages::DEFAULT_VOICE);
        if (!is_file($mp3)) {
            $this->proxy->synthesizeSpeech((string) $msg['content'], (string) ($msg['voice_id'] ?? '') ?: Messages::DEFAULT_VOICE);
        }
        [$file, $duration] = $this->toOgg($mp3);
        $caption = '🎙 ' . ($msg['role'] === 'oracle' ? 'Оракул' : (string) ($msg['persona_name'] ?? ''));

        try {
            return $this->telegram->sendVoice($chatId, $threadId, $file, $caption, $duration, $replyTo);
        } finally {
            if ($file !== $mp3) {
                @unlink($file);
            }
        }
    }

    /**
     * Telegram shows OGG/Opus as a real voice message with a waveform; MP3 is the fallback.
     *
     * @return array{0: string, 1: int} file path, duration in seconds (0 = unknown)
     */
    private function toOgg(string $mp3): array
    {
        $ffmpeg = '';
        foreach (['/usr/bin/ffmpeg', '/usr/local/bin/ffmpeg', '/opt/homebrew/bin/ffmpeg'] as $candidate) {
            if (is_executable($candidate)) {
                $ffmpeg = $candidate;
                break;
            }
        }
        if ($ffmpeg === '' || !function_exists('proc_open')) {
            return [$mp3, 0];
        }

        $ogg = sys_get_temp_dir() . '/oracul_voice_' . bin2hex(random_bytes(6)) . '.ogg';
        $cmd = [$ffmpeg, '-hide_banner', '-loglevel', 'error', '-y', '-i', $mp3, '-vn', '-ac', '1', '-c:a', 'libopus', '-b:a', '48k', $ogg];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            return [$mp3, 0];
        }
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0 || !is_file($ogg) || filesize($ogg) === 0) {
            $this->logger->warning('ffmpeg mp3→ogg failed, sending mp3', ['stderr' => mb_substr((string) $stderr, 0, 300)]);
            @unlink($ogg);

            return [$mp3, 0];
        }

        // 128 kbps MP3 → duration from the file size
        $duration = (int) round(filesize($mp3) / 16000);

        return [$ogg, max(1, $duration)];
    }

    /**
     * @param array<string, mixed> $msg
     */
    private function format(array $msg): string
    {
        $role = (string) ($msg['role'] ?? '');
        $content = trim((string) ($msg['content'] ?? ''));
        $quote = trim((string) ($msg['quote'] ?? ''));
        $quoteBlock = $quote !== '' ? '> ❝' . mb_substr($quote, 0, 600) . '❞' . (($msg['quote_author'] ?? '') !== '' ? ' — ' . $msg['quote_author'] : '') . "\n\n" : '';
        $shared = ($msg['shared_from_id'] ?? '') !== '' ? ' · 📢 из личной беседы' : '';

        return match ($role) {
            'seat' => '**' . $msg['persona_name'] . '** · _' . Messages::kindLabel($msg) . $shared . "_\n\n" . $content,
            'oracle' => "## 👁 Итог Оракула\n\n" . $content,
            'user' => '**🗣 Вы' . (($msg['addressed_name'] ?? '') !== '' ? ' → ' . $msg['addressed_name'] : '') . '**' . $shared . "\n\n" . $quoteBlock . $content,
            default => '_' . $content . '_',
        };
    }

    /**
     * Header line of a collapsed (voiced) speech, Telegram HTML.
     *
     * @param array<string, mixed> $msg
     */
    private function collapsedHeader(array $msg): string
    {
        if (($msg['role'] ?? '') === 'oracle') {
            return '👁 <b>Итог Оракула</b> · 🎙';
        }
        $shared = ($msg['shared_from_id'] ?? '') !== '' ? ' · 📢 из личной беседы' : '';

        return '<b>' . TelegramClient::escapeHtml((string) ($msg['persona_name'] ?? '')) . '</b> · <i>'
            . TelegramClient::escapeHtml(Messages::kindLabel($msg) . $shared) . '</i> · 🎙';
    }

    /**
     * @param array<string, mixed> $room
     * @return array<string, mixed>|null
     */
    private function buttons(array $room, mixed $kind): ?array
    {
        if ($kind !== 'end') {
            return null;
        }
        $uid = $room['uid'];

        return ['inline_keyboard' => [
            [
                ['text' => '🔄 Продолжить спор', 'callback_data' => 'c:' . $uid],
                ['text' => '🧾 Итоги участников', 'callback_data' => 's:' . $uid],
            ],
            [
                ['text' => '👁 Вердикт Оракула', 'callback_data' => 'o:' . $uid],
            ],
        ]];
    }
}
