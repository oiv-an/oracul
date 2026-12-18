<?php

declare(strict_types=1);

namespace App\Engine;

use App\Repository\RoomRepository;
use App\Service\AuthService;
use App\Service\Billing\BillingService;
use App\Service\Billing\UsageMeter;
use App\Service\Keys\KeyRing;
use App\Service\ProxyClientService;
use App\Service\TelegramClient;
use App\Support\Env;

/**
 * Incoming Telegram updates (job `tg_update`, queued by the webhook so Telegram gets 200 at once).
 *
 * - text / voice inside a room topic → the whole table reacts (voice is transcribed first);
 * - a reply to a seat's speech → a question to that seat in front of the table;
 * - /start, /login, /stop; anything outside topics → «войдите в веб-апп»;
 * - inline buttons under end notes: continue / summaries / Oracle.
 */
final class TelegramBot
{
    public function __construct(
        private readonly RoomRepository $rooms,
        private readonly RoomService $roomService,
        private readonly TelegramClient $telegram,
        private readonly AuthService $auth,
        private readonly ProxyClientService $proxy,
        private readonly UsageMeter $meter,
        private readonly BillingService $billing,
        private readonly KeyRing $keys,
    ) {}

    /**
     * @param array<string, mixed> $job
     */
    public function run(array $job): void
    {
        $update = is_array($job['payload']['update'] ?? null) ? $job['payload']['update'] : [];

        if (is_array($update['callback_query'] ?? null)) {
            $this->handleCallback($update['callback_query']);
            return;
        }
        $message = $update['message'] ?? null;
        if (!is_array($message) || ($message['chat']['type'] ?? '') !== 'private') {
            return;
        }
        $this->handleMessage($message);
    }

    /**
     * @param array<string, mixed> $message
     */
    private function handleMessage(array $message): void
    {
        $chatId = (int) ($message['chat']['id'] ?? 0);
        $from = is_array($message['from'] ?? null) ? $message['from'] : [];
        $tgId = (int) ($from['id'] ?? 0);
        $threadId = isset($message['message_thread_id']) ? (int) $message['message_thread_id'] : null;
        $text = trim((string) ($message['text'] ?? ''));

        // Service messages (topic created, pinned...) need no answer
        if (isset($message['forum_topic_created']) || isset($message['forum_topic_edited']) || isset($message['pinned_message'])) {
            return;
        }

        if (!$this->auth->isAllowed($tgId)) {
            $this->sendPublicWelcome($chatId, $threadId, $tgId, $from);
            return;
        }

        $command = str_starts_with($text, '/') ? strtolower(explode('@', explode(' ', $text)[0])[0]) : '';
        if ($command === '/start') {
            $this->sendWelcome($chatId, $tgId, $from);
            return;
        }
        if ($command === '/login') {
            $this->sendLoginLink($chatId, $tgId, $threadId);
            return;
        }
        if ($command === '/balance') {
            $this->sendBalance($chatId, $threadId, $tgId);
            return;
        }
        if ($command === '/topup') {
            $this->handleTopUp($chatId, $threadId, $tgId, $text);
            return;
        }

        $room = $threadId !== null ? $this->rooms->findByThread($tgId, $threadId) : null;
        if ($room === null) {
            $this->telegram->sendPlain(
                $chatId,
                $threadId,
                "Здесь я не слушаю 🙂\nВойдите в веб-апп: нажмите «🔮 Открыть Оракул», создайте новый совет — я сам заведу для него тему, и обсуждение пойдёт там.",
                $this->openAppKeyboard()
            );
            return;
        }

        if ($command === '/stop') {
            $this->roomService->stop($room);
            return;
        }

        // Billing: the sender pays (voice recognition here, the table's answers in the jobs)
        $this->meter->begin($tgId, (int) $room['id']);
        // Keys: server keys for admins / self-hosted; a user with own keys has none here (they live in his browser)
        $this->keys->useFor($tgId);
        $ownKeys = KeyRing::requiresBrowser($tgId);
        $isVoice = is_array($message['voice'] ?? null) || is_array($message['audio'] ?? null);
        if (($isVoice || ($text !== '' && $command === '')) && !$this->billing->canSpend($tgId)) {
            $this->telegram->sendPlain($chatId, $threadId, BillingService::EMPTY_BALANCE . "\nСейчас: " . BillingService::money($this->billing->balance($tgId)) . '. Проверить: /balance');
            return;
        }

        if ($isVoice && $ownKeys) {
            $this->telegram->sendPlain(
                $chatId,
                $threadId,
                "🎙 Голосовые здесь распознать не могу: ваши ключи хранятся только в вашем браузере.\nНапишите текстом или скажите голосом в веб-аппе.",
                $this->openAppKeyboard()
            );
            return;
        }

        if ($isVoice) {
            $text = $this->transcribe($message, $chatId, $threadId);
            if ($text === '') {
                return;
            }
        }
        if ($text === '' || $command !== '') {
            return;
        }

        $this->roomService->setViaTelegram(true);
        try {
            // A reply to a seat's speech = a question to that seat in front of the whole table
            $replyTo = is_array($message['reply_to_message'] ?? null) ? (int) ($message['reply_to_message']['message_id'] ?? 0) : 0;
            $sent = false;
            if ($replyTo > 0) {
                $target = $this->rooms->findMessageByTgId($room['id'], $replyTo);
                $payload = $target['payload'] ?? null;
                if (is_array($payload) && ($payload['role'] ?? '') === 'seat' && ($payload['seat_id'] ?? '') !== '') {
                    $this->roomService->sendToSeat($room, (string) $payload['seat_id'], $text, 'public', '', '', (string) $payload['id'], true);
                    $sent = true;
                }
            }
            if (!$sent) {
                $this->roomService->postUserMessage($room, $text, '', '', true);
            }

            if ($ownKeys) {
                // His keys are in his browser: the table answers while the web app is open
                $this->telegram->sendPlain(
                    $chatId,
                    $threadId,
                    '📝 Принято. Стол ответит, когда откроете веб-апп: ваши ключи хранятся только в вашем браузере.',
                    $this->openAppKeyboard()
                );
            }
        } catch (\DomainException $e) {
            $this->telegram->sendPlain($chatId, $threadId, $e->getMessage());
        } finally {
            $this->roomService->setViaTelegram(false);
        }
    }

    /**
     * /balance — the user's balance and what the table spent today / this month.
     */
    private function sendBalance(int $chatId, ?int $threadId, int $tgId): void
    {
        $s = $this->billing->summary($tgId);
        $lines = [
            '💳 Баланс: ' . BillingService::money((float) $s['balance_usd']) . ($s['is_admin'] ? ' (админ: без ограничений)' : ''),
            '💰 Потрачено сегодня: ' . BillingService::money((float) $s['today']['usd']),
            '💰 За месяц: ' . BillingService::money((float) $s['month']['usd']),
        ];
        $kinds = ['llm' => '🧠 модели', 'tts' => '🔊 озвучка', 'stt' => '🎙 распознавание', 'search' => '🌐 поиск'];
        foreach ($kinds as $kind => $label) {
            $usd = (float) ($s['month']['by_kind'][$kind] ?? 0);
            if ($usd > 0) {
                $lines[] = '   ' . $label . ': ' . BillingService::money($usd);
            }
        }
        $this->telegram->sendPlain($chatId, $threadId, implode("\n", $lines));
    }

    /**
     * /topup <tg_id> <usd> — admins only: adds money to a user's balance (negative = takes it away).
     */
    private function handleTopUp(int $chatId, ?int $threadId, int $tgId, string $text): void
    {
        if (!$this->billing->isAdmin($tgId)) {
            $this->telegram->sendPlain($chatId, $threadId, 'Команда только для администратора.');
            return;
        }
        $parts = preg_split('/\s+/', trim($text)) ?: [];
        $target = (int) ($parts[1] ?? 0);
        $amount = str_replace(',', '.', (string) ($parts[2] ?? ''));
        if ($target === 0 || !is_numeric($amount)) {
            $this->telegram->sendPlain($chatId, $threadId, "Формат: /topup <tg_id> <сумма в $>\nНапример: /topup 123456789 5");
            return;
        }
        try {
            $balance = $this->billing->topUp($target, (float) $amount, 'bot /topup by ' . $tgId);
            $this->telegram->sendPlain($chatId, $threadId, '✅ Баланс ' . $target . ': ' . BillingService::money($balance));
        } catch (\InvalidArgumentException $e) {
            $this->telegram->sendPlain($chatId, $threadId, '⚠️ ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $message
     */
    private function transcribe(array $message, int $chatId, ?int $threadId): string
    {
        $media = is_array($message['voice'] ?? null) ? $message['voice'] : $message['audio'];
        $tmp = sys_get_temp_dir() . '/oracul_in_' . bin2hex(random_bytes(6)) . '.ogg';
        try {
            $this->telegram->sendChatAction($chatId, $threadId, 'typing');
            $this->telegram->downloadFile((string) $media['file_id'], $tmp);
            $mime = (string) ($media['mime_type'] ?? 'audio/ogg');
            $name = str_contains($mime, 'mpeg') ? 'voice.mp3' : 'voice.ogg';
            $text = trim($this->proxy->transcribeAudio($tmp, $mime, $name, (float) ($media['duration'] ?? 0)));
        } catch (\Throwable $e) {
            $this->telegram->sendPlain($chatId, $threadId, '⚠️ Не удалось распознать голосовое: ' . Messages::shortError($e) . "\nПопробуйте ещё раз или напишите текстом.");

            return '';
        } finally {
            @unlink($tmp);
        }

        if ($text === '') {
            $this->telegram->sendPlain($chatId, $threadId, '🤷 В голосовом не удалось разобрать слов. Попробуйте ещё раз.');

            return '';
        }

        // Show what was heard, so a recognition slip is visible at once
        $this->telegram->sendPlain($chatId, $threadId, '🎙 Распознал: «' . mb_substr($text, 0, 3500) . '»');

        return $text;
    }

    /**
     * @param array<string, mixed> $query
     */
    private function handleCallback(array $query): void
    {
        $tgId = (int) ($query['from']['id'] ?? 0);
        $data = (string) ($query['data'] ?? '');
        $callbackId = (string) ($query['id'] ?? '');

        if (!preg_match('/^([csox]):([\w-]{1,64})$/', $data, $m) || !$this->auth->isAllowed($tgId)) {
            $this->telegram->answerCallback($callbackId);
            return;
        }
        $room = $this->rooms->findByUid($m[2]);
        if ($room === null || (int) $room['owner_tg_id'] !== $tgId) {
            $this->telegram->answerCallback($callbackId, 'Совет не найден');
            return;
        }

        $this->roomService->setViaTelegram(true);
        try {
            match ($m[1]) {
                'c' => $this->roomService->continueDiscussion($room),
                's' => $this->roomService->startSummaries($room),
                'o' => $this->roomService->startSynthesis($room),
                'x' => $this->roomService->stop($room),
            };
            $later = $m[1] !== 'x' && KeyRing::requiresBrowser($tgId) ? ' — когда откроете веб-апп (ключи в вашем браузере)' : '';
            $this->telegram->answerCallback($callbackId, match ($m[1]) {
                'c' => '🔄 Стол продолжает спор',
                's' => '🧾 Каждый подводит итог',
                'o' => '👁 Оракул собирает вердикт',
                default => '⏹ Остановлено',
            } . $later);
        } catch (\DomainException $e) {
            $this->telegram->answerCallback($callbackId, $e->getMessage());
        } finally {
            $this->roomService->setViaTelegram(false);
        }
    }

    /**
     * @param array<string, mixed> $from
     */
    private function sendWelcome(int $chatId, int $tgId, array $from): void
    {
        $name = trim((string) ($from['first_name'] ?? ''));
        $this->telegram->sendText(
            $chatId,
            null,
            '## 🔮 Оракул · Совет личностей' . "\n\n"
                . ($name !== '' ? "Привет, {$name}! " : '') . "Соберите за одним столом великих людей — каждого ведёт своя нейросеть с доступом в интернет — и задайте им вопрос.\n\n"
                . "1. Нажмите **«🔮 Открыть Оракул»** и создайте новый совет: кто сидит за столом, какие модели, озвучка.\n"
                . "2. После первого вопроса я сам заведу **тему** для этого совета — туда придут все речи, текстом и голосом.\n"
                . "3. Пишите или наговаривайте голосовые прямо в тему — стол ответит. Ответ реплаем на речь участника — вопрос лично ему.\n\n"
                . "Для входа с компьютера отправьте /login.\n\n"
                . "⭐ Оракул — открытый проект: " . self::githubUrl() . "\n\n`Ваш Telegram ID: {$tgId}`",
            $this->openAppKeyboard(true)
        );
    }

    /**
     * Anyone outside the allowlist: what Oracul is, plus the GitHub link to run their own copy.
     *
     * @param array<string, mixed> $from
     */
    private function sendPublicWelcome(int $chatId, ?int $threadId, int $tgId, array $from): void
    {
        $name = trim((string) ($from['first_name'] ?? ''));
        $github = self::githubUrl();
        $this->telegram->sendText(
            $chatId,
            $threadId,
            '## 🔮 Оракул · Совет личностей' . "\n\n"
                . ($name !== '' ? "Привет, {$name}! " : '') . "Оракул сажает за один стол великих людей — Сократа, Джобса, Наполеона, Марию Кюри, Достоевского и ещё десятки других. "
                . "Каждого ведёт своя нейросеть с доступом в интернет. Вы задаёте вопрос — они спорят, перебивают друг друга, подводят итоги, а Оракул выносит вердикт. Текстом и голосом.\n\n"
                . "Этот бот — личный экземпляр автора и работает в закрытом режиме.\n\n"
                . "**Хотите такой же?** Код открыт: разверните свою копию и подключите свои ключи (OpenAI, Anthropic, Gemini и любые совместимые API, озвучка, поиск).\n"
                . "👉 {$github}\n\n"
                . "`Ваш Telegram ID: {$tgId}`",
            ['inline_keyboard' => [[['text' => '⭐ Оракул на GitHub', 'url' => $github]]]]
        );
    }

    public static function githubUrl(): string
    {
        return Env::get('ORACUL_GITHUB_URL', 'https://github.com/oiv-an/oracul');
    }

    private function sendLoginLink(int $chatId, int $tgId, ?int $threadId): void
    {
        $token = $this->auth->createLoginToken($tgId);
        $url = Env::publicUrl() . '/?login=' . $token;
        $this->telegram->sendPlain(
            $chatId,
            $threadId,
            "🔑 Ссылка для входа с компьютера (действует 15 минут, один раз):\n{$url}",
            ['inline_keyboard' => [[['text' => '🔑 Войти в браузере', 'url' => $url]]]]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function openAppKeyboard(bool $withGithub = false): array
    {
        $rows = [[['text' => '🔮 Открыть Оракул', 'web_app' => ['url' => Env::publicUrl() . '/']]]];
        if ($withGithub) {
            $rows[] = [['text' => '⭐ Код на GitHub', 'url' => self::githubUrl()]];
        }

        return ['inline_keyboard' => $rows];
    }
}
