<?php

declare(strict_types=1);

namespace App\Engine;

use App\Repository\JobQueue;
use App\Repository\RoomRepository;
use App\Repository\UserRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\UsageMeter;
use App\Service\Keys\KeyRing;
use App\Service\PersonaService;
use App\Service\ProxyClientService;
use App\Support\Env;

/**
 * Server-side council rooms: the public API used by the WebApp and the Telegram bot.
 * Every action only writes to MySQL and enqueues jobs; CouncilJobs / TelegramJobs do the work.
 *
 * Flow: question → Stage 1 (all seats in parallel, blind; counts as cycle 1) → discussion in
 * cycles → idle. A remark from the author starts a mandatory cycle (everyone answers in turn);
 * after every cycle each seat decides to raise a hand or stay silent, and the next cycle runs
 * only with the raised hands, up to max_cycles.
 */
final class RoomService
{
    public const MAX_SEATS = 8;
    public const DEFAULT_CYCLES = 4;
    public const MAX_CYCLES = 6;

    /** @var array<int, string> owner tg id → Telegram first name */
    private array $authorNames = [];

    public function __construct(
        private readonly RoomRepository $rooms,
        private readonly JobQueue $jobs,
        private readonly UserRepository $users,
        private readonly PersonaService $personas,
        private readonly ProxyClientService $proxy,
        private readonly EngineKicker $kicker,
        private readonly UsageMeter $meter,
        private readonly BillingService $billing,
        private readonly KeyRing $keys,
    ) {}

    /**
     * Paid actions (a new room, a remark, a reply, continue, summaries, Oracle) need keys for the
     * models (own browser keys on a public install) and, with ORACUL_BILLING_ENFORCE=1, a positive
     * balance of the room owner; admins are never blocked.
     *
     * @param array<string, mixed> $room
     */
    private function assertCanSpend(array $room): void
    {
        $this->assertCanSpendFor((int) ($room['owner_tg_id'] ?? 0));
    }

    private function assertCanSpendFor(int $tgId): void
    {
        $this->billing->assertCanSpend($tgId);
        // Telegram has no keys of a browser-key user: his action is queued and runs when his page is open
        if (KeyRing::requiresBrowser($tgId) && !$this->keys->hasBrowserKeysFor($tgId) && !$this->viaTelegram) {
            throw new \DomainException(KeyRing::NO_KEYS);
        }
    }

    /** Set while the Telegram bot handles an update (no browser keys there by design). */
    private bool $viaTelegram = false;

    public function setViaTelegram(bool $value): void
    {
        $this->viaTelegram = $value;
    }

    /**
     * Telegram first name of the room owner: the table calls the author by it.
     *
     * @param array<string, mixed> $room
     */
    public function authorName(array $room): string
    {
        $tgId = (int) ($room['owner_tg_id'] ?? 0);
        if (!isset($this->authorNames[$tgId])) {
            $user = $tgId > 0 ? $this->users->find($tgId) : null;
            $this->authorNames[$tgId] = trim((string) ($user['first_name'] ?? ''));
        }

        return $this->authorNames[$tgId];
    }

    /**
     * Speaking order of a mandatory cycle: seats the author names in the text go first.
     *
     * @param array<string, mixed> $r
     * @return list<string>
     */
    public static function cycleOrder(array $r, string $authorText): array
    {
        $named = [];
        $rest = [];
        $text = mb_strtolower($authorText);
        foreach ($r['seats'] as $seat) {
            $name = mb_strtolower(trim((string) ($seat['persona']['name'] ?? '')));
            $pos = false;
            if ($name !== '' && $text !== '') {
                // The earliest mention of the full name or any word of it («Стив», «Джобс», «Никколо»)
                foreach (array_merge([$name], preg_split('/[\s\-]+/u', $name) ?: []) as $part) {
                    if (mb_strlen($part) < 4) {
                        continue;
                    }
                    $at = mb_strpos($text, $part);
                    if ($at !== false && ($pos === false || $at < $pos)) {
                        $pos = $at;
                    }
                }
            }
            if ($pos !== false) {
                $named[(string) $seat['seat_id']] = $pos;
            } else {
                $rest[] = (string) $seat['seat_id'];
            }
        }
        // In the order the author mentions them
        asort($named);

        return array_merge(array_map('strval', array_keys($named)), $rest);
    }

    /**
     * @param array<string, mixed> $r
     */
    public static function maxCycles(array $r): int
    {
        $n = (int) ($r['settings']['max_cycles'] ?? 0);

        return $n > 0 ? min(self::MAX_CYCLES, $n) : self::DEFAULT_CYCLES;
    }

    /**
     * Runs $fn on a row-locked room and saves it. $fn receives the room by reference.
     *
     * @param callable(array<string, mixed>&): mixed $fn
     */
    public function mutate(int $roomId, callable $fn): mixed
    {
        return $this->rooms->transactional(function () use ($roomId, $fn): mixed {
            $room = $this->rooms->lockById($roomId);
            if ($room === null) {
                throw new \OutOfBoundsException('Room not found');
            }
            $result = $fn($room);
            $this->rooms->saveRoom($room);

            return $result;
        });
    }

    /**
     * Stores a message and queues its voice clip and Telegram delivery.
     * opts: telegram (bool, default: seat/oracle/user yes, events no), buttons ('end' | null).
     *
     * @param array<string, mixed> $room
     * @param array<string, mixed> $msg
     * @param array<string, mixed> $opts
     * @return array<string, mixed> stored row
     */
    public function append(array $room, array $msg, array $opts = []): array
    {
        $settings = $room['settings'];
        $wantsVoice = Messages::wantsVoice($msg, (string) ($settings['voice_mode'] ?? 'off'));
        // Own keys without a voice key: speeches stay text-only (nothing to wait for in Telegram)
        if ($wantsVoice && $this->keys->tts() === null) {
            $wantsVoice = false;
        }
        $toTelegram = !\App\Service\AuthService::local() && (bool) ($settings['telegram'] ?? true)
            && Messages::isPublic($msg)
            && (bool) ($opts['telegram'] ?? ($msg['role'] ?? '') !== 'event');

        $row = $this->rooms->appendMessage((int) $room['id'], $msg, [
            'voice_status' => $wantsVoice ? 'pending' : 'none',
            'tg_status' => $toTelegram ? 'pending' : 'none',
        ]);
        // Billing: the money spent by this unit of work so far belongs to this message
        $this->meter->attach((int) $row['db_id']);

        if ($wantsVoice) {
            $this->jobs->enqueue('tts', (int) $room['id'], ['message_id' => $row['db_id']], 'mutex:tts', 0, 0, 5, 4);
        }
        if ($toTelegram) {
            $this->jobs->enqueue('tg_deliver', (int) $room['id'], [
                'message_id' => $row['db_id'],
                'buttons' => $opts['buttons'] ?? null,
            ], 'tg:' . $room['id'], 0, 0, 10, 6);
        }

        return $row;
    }

    /**
     * @param list<array<string, mixed>> $seats
     * @param array<string, mixed> $settingsPatch
     * @return array<string, mixed>
     */
    public function createRoom(int $tgId, string $question, array $seats, array $settingsPatch = []): array
    {
        $question = trim($question);
        if ($question === '') {
            throw new \InvalidArgumentException('Вопрос пустой');
        }
        $this->assertCanSpendFor($tgId);
        $question = mb_substr($question, 0, 8000);
        $seats = $this->sanitizeSeats($seats);
        if (count($seats) < 2) {
            throw new \InvalidArgumentException('За столом нужно минимум 2 участника');
        }

        $settings = array_merge($this->users->getSettings($tgId), UserRepository::sanitizeSettings($settingsPatch));
        if (\App\Service\AuthService::local()) $settings['telegram'] = false;
        $seatStatus = [];
        foreach ($seats as $seat) {
            $seatStatus[$seat['seat_id']] = 'thinking';
        }
        $state = [
            'phase' => 'initial',
            'phase_label' => 'Этап 1 · Все ' . count($seats) . ' думают одновременно',
            'seat_status' => $seatStatus,
            'floor_seat_id' => null,
            'queue' => [],
            'voices' => Messages::castVoices($seats, $this->personas->getVoiceCatalog()),
            'stage1' => ['pending' => count($seats), 'ok' => 0],
            'disc' => null,
            'summary' => null,
            'pending_replies' => [],
            'followup_queued' => false,
        ];

        $room = $this->rooms->transactional(function () use ($tgId, $question, $seats, $settings, $state): array {
            $room = $this->rooms->createRoom($tgId, $question, $seats, $settings, $state, 'running', 1);
            foreach ($seats as $seat) {
                $this->jobs->enqueue('stage1_seat', $room['id'], ['seat_id' => $seat['seat_id']], '', 0, 0, 0, 4);
            }
            if ((bool) ($settings['telegram'] ?? true)) {
                $this->jobs->enqueue('tg_open', $room['id'], [], 'tg:' . $room['id'], 0, 0, 20, 5);
            }

            return $room;
        });

        $this->kicker->kick(count($seats) + 1);

        return $room;
    }

    /**
     * A remark from the author to the whole table (WebApp composer, Telegram topic text / voice).
     *
     * @param array<string, mixed> $room
     */
    public function postUserMessage(array $room, string $text, string $quote = '', string $quoteAuthor = '', bool $fromTelegram = false): void
    {
        $text = trim($text);
        if ($text === '') {
            throw new \InvalidArgumentException('Пустое сообщение');
        }
        $this->assertCanSpend($room);

        $author = $this->authorName($room);
        $this->mutate((int) $room['id'], function (array &$r) use ($text, $quote, $quoteAuthor, $fromTelegram, $author): void {
            $running = $r['status'] === 'running';
            $phase = (string) ($r['state']['phase'] ?? '');
            $extra = array_filter(['quote' => $quote, 'quote_author' => $quoteAuthor], static fn(string $v): bool => $v !== '');
            // Seats the author names go first in the mandatory cycle
            $r['state']['author_focus'] = self::cycleOrder($r, $text . ' ' . $quoteAuthor);

            if ($running && $phase === 'discussion' && is_array($r['state']['disc'] ?? null)) {
                // The loop finishes the current speech, then everyone answers the author in a new cycle
                $r['current_round']++;
                $r['state']['disc']['restart'] = true;
                $this->append($r, Messages::user($text, 'followup', $r['current_round'], $extra, $author), ['telegram' => !$fromTelegram]);
            } elseif ($running) {
                $this->append($r, Messages::user($text, 'followup', $r['current_round'], $extra, $author), ['telegram' => !$fromTelegram]);
                $r['state']['followup_queued'] = true;
            } else {
                $round = max(2, (int) $r['current_round']) + 1;
                $this->append($r, Messages::user($text, 'followup', $round, $extra, $author), ['telegram' => !$fromTelegram]);
                $this->beginDiscussion($r, $round, 'author');
            }
        });

        $this->kicker->kick(1);
    }

    /**
     * Sets up a discussion on a locked room and queues its first step (CouncilJobs::discussionBid).
     *
     * Modes:
     * - author: the author has just spoken → mandatory cycle 1, everyone answers in turn;
     * - after_stage1: Stage 1 was cycle 1 → the seats raise hands for cycle 2;
     * - continue: «Продолжить дискуссию» → the seats raise hands for cycle 1.
     *
     * @param array<string, mixed> $r
     * @param 'author'|'after_stage1'|'continue' $mode
     */
    public function beginDiscussion(array &$r, int $round, string $mode = 'author'): void
    {
        $r['status'] = 'running';
        $r['current_round'] = $round;
        $r['state']['phase'] = 'discussion';
        $r['state']['phase_label'] = $mode === 'author'
            ? 'Этап ' . $round . ' · Круг 1 · отвечают все'
            : 'Этап ' . $round . ' · Кто поднимет руку?';
        $r['state']['followup_queued'] = false;
        $r['state']['floor_seat_id'] = null;
        $r['state']['queue'] = [];
        $r['state']['disc'] = [
            'cycle' => $mode === 'after_stage1' ? 1 : 0,
            'max_cycles' => self::maxCycles($r),
            'mandatory' => false,
            'order' => [],
            'intents' => (object) [],
            'restart' => $mode === 'author',
            'turns' => 0,
            'spoken' => (object) [],
            'last_speaker' => null,
            'awaiting' => null,
        ];
        $this->jobs->enqueue('discussion_bid', (int) $r['id'], [], '', (int) $r['run_id'], 0, 0, 3);
    }

    /**
     * @param array<string, mixed> $room
     */
    public function continueDiscussion(array $room): void
    {
        $this->assertCanSpend($room);
        $this->mutate((int) $room['id'], function (array &$r): void {
            $this->assertIdle($r);
            $this->beginDiscussion($r, max(2, (int) $r['current_round']) + 1, 'continue');
        });
        $this->kicker->kick(1);
    }

    /**
     * «🧾 Подвести итог»: every seat writes a personal summary of the whole conversation in parallel.
     *
     * @param array<string, mixed> $room
     */
    public function startSummaries(array $room): void
    {
        $this->assertCanSpend($room);
        $count = $this->mutate((int) $room['id'], function (array &$r): int {
            $this->assertIdle($r);
            $round = max(2, (int) $r['current_round']) + 1;
            $r['status'] = 'running';
            $r['current_round'] = $round;
            $r['state']['phase'] = 'summary';
            $r['state']['phase_label'] = 'Итоги · Все ' . count($r['seats']) . ' подводят итог';
            $r['state']['summary'] = ['pending' => count($r['seats']), 'round' => $round];
            foreach ($r['seats'] as $seat) {
                $r['state']['seat_status'][$seat['seat_id']] = 'thinking';
                $this->jobs->enqueue('summary_seat', (int) $r['id'], ['seat_id' => $seat['seat_id'], 'round' => $round], '', (int) $r['run_id'], 0, 0, 4);
            }

            return count($r['seats']);
        });
        $this->kicker->kick($count);
    }

    /**
     * @param array<string, mixed> $room
     */
    public function startSynthesis(array $room, string $oracleModel = '', string $oracleReasoningEffort = ''): void
    {
        $this->assertCanSpend($room);
        $oracleModel = trim($oracleModel);
        if ($oracleModel !== '' && !$this->proxy->isAllowedModel($oracleModel)) {
            throw new \InvalidArgumentException('Модель Оракула недоступна. Проверьте провайдеров.');
        }
        $oracleReasoningEffort = ProxyClientService::sanitizeReasoningEffort($oracleReasoningEffort);

        $this->mutate((int) $room['id'], function (array &$r) use ($oracleModel, $oracleReasoningEffort): void {
            $this->assertIdle($r);
            $r['status'] = 'running';
            $r['state']['phase'] = 'synthesis';
            $r['state']['phase_label'] = 'Оракул подводит итог...';
            if ($oracleModel !== '') {
                $r['settings']['oracle_model'] = $oracleModel;
            }
            if ($oracleReasoningEffort !== '') {
                $r['settings']['oracle_reasoning_effort'] = $oracleReasoningEffort;
            }
            $this->jobs->enqueue('synthesis', (int) $r['id'], [
                'round' => (int) $r['current_round'],
                'oracle_model' => $oracleModel,
                'oracle_reasoning_effort' => $oracleReasoningEffort,
            ], '', (int) $r['run_id'], 0, 0, 4);
        });
        $this->kicker->kick(1);
    }

    /**
     * ⏹: cancels the running stage. Everything already said still reaches Telegram.
     *
     * @param array<string, mixed> $room
     */
    public function stop(array $room): void
    {
        $this->mutate((int) $room['id'], function (array &$r): void {
            if ($r['status'] !== 'running') {
                return;
            }
            $r['run_id']++;
            $this->finish($r, 'Пауза');
            $this->append($r, Messages::event('⏹ Дискуссия остановлена', (string) ($r['state']['phase'] ?? 'discussion'), (int) $r['current_round']), ['telegram' => true, 'buttons' => 'end']);
        });
        $this->jobs->cancelRoomEngineJobs((int) $room['id']);
        $this->kicker->kick(1);
    }

    /**
     * Puts a locked room back to idle: seats that were busy become "done".
     *
     * @param array<string, mixed> $r
     */
    public function finish(array &$r, string $label): void
    {
        $r['status'] = 'idle';
        $r['state']['phase_label'] = $label;
        $r['state']['floor_seat_id'] = null;
        $r['state']['queue'] = [];
        foreach ($r['state']['seat_status'] ?? [] as $seatId => $status) {
            if (!in_array($status, ['error', 'passed'], true)) {
                $r['state']['seat_status'][$seatId] = 'done';
            }
        }
    }

    /**
     * Updates room settings and optionally remembers them as the user's defaults for new rooms.
     *
     * @param array<string, mixed> $room
     * @param array<string, mixed> $patch
     */
    public function updateSettings(array $room, array $patch, bool $persistUserDefaults = true): void
    {
        $clean = UserRepository::sanitizeSettings($patch);
        if (\App\Service\AuthService::local()) {
            $clean['telegram'] = false;
        }
        $openTopic = false;
        $this->mutate((int) $room['id'], function (array &$r) use ($clean, &$openTopic): void {
            $wasTg = (bool) ($r['settings']['telegram'] ?? true);
            $r['settings'] = array_merge($r['settings'], $clean);
            if (!\App\Service\AuthService::local() && !$wasTg && (bool) ($r['settings']['telegram'] ?? false) && $r['tg_thread_id'] === null) {
                $this->jobs->enqueue('tg_open', (int) $r['id'], [], 'tg:' . $r['id'], 0, 0, 20, 5);
                $openTopic = true;
            }
        });
        if ($openTopic) {
            $this->kicker->kick(1);
        }
        if ($persistUserDefaults) {
            $this->users->updateSettings((int) $room['owner_tg_id'], $clean);
        }
    }

    /**
     * Live seat reconfiguration while a council room is idle (change models, reasoning_effort,
     * personas, or add/remove seats before the next round, reply, or synthesis).
     *
     * @param array<string, mixed> $room
     * @param list<mixed> $seats
     */
    public function updateSeats(array $room, array $seats): void
    {
        $cleanSeats = $this->sanitizeSeats($seats);
        if (count($cleanSeats) < 2) {
            throw new \InvalidArgumentException('За столом нужно минимум 2 участника');
        }
        $catalog = $this->personas->getVoiceCatalog();

        $this->mutate((int) $room['id'], function (array &$r) use ($cleanSeats, $catalog): void {
            $this->assertIdle($r);
            $oldById = [];
            foreach ($r['seats'] as $old) {
                $oldById[(string) $old['seat_id']] = $old;
            }

            $freshCast = Messages::castVoices($cleanSeats, $catalog);
            $oldVoices = is_array($r['state']['voices'] ?? null) ? $r['state']['voices'] : [];
            $oldStatuses = is_array($r['state']['seat_status'] ?? null) ? $r['state']['seat_status'] : [];
            $newVoices = [];
            $newStatuses = [];

            foreach ($cleanSeats as $s) {
                $sid = (string) $s['seat_id'];
                $prev = $oldById[$sid] ?? null;
                $sameVoice = $prev !== null
                    && ($prev['persona']['id'] ?? '') === ($s['persona']['id'] ?? '')
                    && ($prev['persona']['voice_id'] ?? '') === ($s['persona']['voice_id'] ?? '');
                $newVoices[$sid] = $sameVoice && isset($oldVoices[$sid])
                    ? (string) $oldVoices[$sid]
                    : ($freshCast[$sid] ?? (string) ($s['persona']['voice_id'] ?? Messages::DEFAULT_VOICE));
                $newStatuses[$sid] = isset($oldStatuses[$sid]) ? (string) $oldStatuses[$sid] : 'idle';
            }

            $r['seats'] = $cleanSeats;
            $r['state']['voices'] = $newVoices;
            $r['state']['seat_status'] = $newStatuses;
        });
    }

    /**
     * Queues ElevenLabs voice synthesis (and optional Telegram voice message delivery) for existing
     * speeches in a room, e.g. when voiceover was off initially and enabled later via MCP or UI.
     *
     * @param array<string, mixed> $room
     * @param list<string> $messageUids empty = select automatically by $scope ('all' | 'conclusions' | 'latest')
     * @return array{queued_tts: int, already_ready: int, queued_telegram: int, message_ids: list<string>}
     */
    public function voiceMessages(array $room, array $messageUids = [], string $scope = 'all', bool $deliverTelegram = true): array
    {
        $this->assertCanSpend($room);
        if ($this->keys->tts() === null) {
            throw new \DomainException('Озвучка недоступна: добавьте ключ ElevenLabs в раздел «Провайдеры».');
        }

        $wanted = array_values(array_unique(array_filter(array_map('trim', $messageUids))));
        $queuedTts = 0;
        $alreadyReady = 0;
        $queuedTg = 0;
        $touchedIds = [];
        $openTopic = false;

        $this->mutate((int) $room['id'], function (array &$r) use ($wanted, $scope, $deliverTelegram, &$queuedTts, &$alreadyReady, &$queuedTg, &$touchedIds, &$openTopic): void {
            $rows = $this->rooms->listMessages((int) $r['id']);
            $candidates = [];
            foreach ($rows as $row) {
                $msg = $row['payload'];
                $role = (string) ($msg['role'] ?? '');
                if (($role !== 'seat' && $role !== 'oracle') || trim((string) ($msg['content'] ?? '')) === '') {
                    continue;
                }
                if ($wanted !== []) {
                    if (in_array((string) $row['uid'], $wanted, true)) {
                        $candidates[] = $row;
                    }
                    continue;
                }
                if (!Messages::isPublic($msg)) {
                    continue;
                }
                if ($scope === 'conclusions' && !in_array($msg['phase'] ?? '', ['summary', 'synthesis'], true)) {
                    continue;
                }
                $candidates[] = $row;
            }
            if ($wanted === [] && $scope === 'latest' && $candidates !== []) {
                $candidates = [end($candidates)];
            }

            $tgEnabled = !\App\Service\AuthService::local() && $deliverTelegram && (bool) ($r['settings']['telegram'] ?? true);
            if ($tgEnabled && $r['tg_thread_id'] === null && $candidates !== []) {
                $this->jobs->enqueue('tg_open', (int) $r['id'], [], 'tg:' . $r['id'], 0, 0, 20, 5);
                $openTopic = true;
            }

            foreach ($candidates as $row) {
                $msg = $row['payload'];
                $voiceId = (string) ($msg['voice_id'] ?? '') ?: Messages::DEFAULT_VOICE;
                $cached = false;
                try {
                    $path = $this->proxy->ttsCachePath((string) $msg['content'], $voiceId);
                    $cached = is_file($path) && filesize($path) > 0;
                } catch (\InvalidArgumentException) {
                    continue;
                }

                $dbId = (int) $row['db_id'];
                $touchedIds[] = (string) $row['uid'];
                $fields = [];

                if ($cached) {
                    $alreadyReady++;
                    if ($row['voice_status'] !== 'ready') {
                        $fields['voice_status'] = 'ready';
                    }
                } elseif ($row['voice_status'] !== 'pending') {
                    $fields['voice_status'] = 'pending';
                    $this->jobs->enqueue('tts', (int) $r['id'], ['message_id' => $dbId], 'mutex:tts', 0, 0, 5, 4);
                    $queuedTts++;
                }

                $wantsTgVoice = $tgEnabled && Messages::isPublic($msg) && $row['tg_voice_message_id'] === null;
                if ($wantsTgVoice && $row['tg_status'] !== 'pending') {
                    $fields['tg_status'] = 'pending';
                    $this->jobs->enqueue('tg_deliver', (int) $r['id'], [
                        'message_id' => $dbId,
                        'buttons' => null,
                    ], 'tg:' . $r['id'], 0, 0, 10, 6);
                    $queuedTg++;
                }

                if ($fields !== []) {
                    $this->rooms->updateMessage($dbId, $fields, false);
                }
            }
        });

        $kicks = min(4, ($queuedTts > 0 ? 1 : 0) + ($queuedTg > 0 || $openTopic ? 1 : 0));
        if ($kicks > 0) {
            $this->kicker->kick($kicks);
        }

        return [
            'queued_tts' => $queuedTts,
            'already_ready' => $alreadyReady,
            'queued_telegram' => $queuedTg,
            'message_ids' => $touchedIds,
        ];
    }

    /**
     * The author talks to ONE seat: publicly (the whole table hears it) or privately
     * (private_full = the seat knows the table, private_own = only its own speeches).
     * Several seats can answer in parallel; a public reply may also come while the table talks.
     *
     * @param array<string, mixed> $room
     * @return string the author's message uid
     */
    public function sendToSeat(array $room, string $seatId, string $text, string $mode = 'public', string $quote = '', string $quoteAuthor = '', string $replyToId = '', bool $fromTelegram = false): string
    {
        $text = trim($text);
        $seat = CouncilJobs::findSeat($room, $seatId);
        if ($seat === null || $text === '') {
            throw new \InvalidArgumentException('Нужны участник и текст');
        }
        $this->assertCanSpend($room);
        if (!in_array($mode, ['public', 'private_full', 'private_own'], true)) {
            $mode = 'public';
        }
        $isPrivate = $mode !== 'public';

        $author = $this->authorName($room);
        $uid = $this->mutate((int) $room['id'], function (array &$r) use ($seat, $text, $mode, $isPrivate, $quote, $quoteAuthor, $replyToId, $fromTelegram, $author): string {
            $extra = [
                'visibility' => $isPrivate ? 'private' : 'public',
                'addressed_seat_id' => $seat['seat_id'],
                'addressed_name' => (string) $seat['persona']['name'],
            ];
            if ($isPrivate) {
                $extra['thread_seat_id'] = $seat['seat_id'];
                $extra['context_mode'] = $mode === 'private_own' ? 'own' : 'full';
            }
            foreach (['quote' => $quote, 'quote_author' => $quoteAuthor, 'reply_to_id' => $replyToId] as $key => $value) {
                if ($value !== '') {
                    $extra[$key] = mb_substr($value, 0, 1200);
                }
            }
            $msg = Messages::user($text, 'reply', max(2, (int) $r['current_round']), $extra, $author);
            $this->append($r, $msg, ['telegram' => !$fromTelegram]);

            $r['state']['pending_replies'][$msg['id']] = $seat['seat_id'];
            if ($r['status'] !== 'running') {
                $r['state']['seat_status'][$seat['seat_id']] = 'thinking';
            }
            $this->jobs->enqueue('reply_turn', (int) $r['id'], [
                'user_uid' => $msg['id'],
                'seat_id' => $seat['seat_id'],
                'mode' => $mode,
            ], '', 0, 0, 1, 4);

            return (string) $msg['id'];
        });

        $this->kicker->kick(1);

        return $uid;
    }

    /**
     * «📢 В общий стол»: a private message (and the author's question it answers) is copied
     * into the shared table, so everyone hears it and can react.
     *
     * @param array<string, mixed> $room
     */
    public function shareToTable(array $room, string $messageUid): void
    {
        $this->mutate((int) $room['id'], function (array &$r) use ($messageUid): void {
            $payloads = $this->rooms->listPayloads((int) $r['id']);
            $byId = [];
            $alreadyShared = [];
            foreach ($payloads as $m) {
                $byId[(string) $m['id']] = $m;
                if (($m['shared_from_id'] ?? '') !== '') {
                    $alreadyShared[(string) $m['shared_from_id']] = true;
                }
            }
            $msg = $byId[$messageUid] ?? null;
            if ($msg === null || Messages::isPublic($msg) || isset($alreadyShared[$messageUid])) {
                return;
            }

            $toShare = [];
            $question = $byId[(string) ($msg['reply_to_id'] ?? '')] ?? null;
            if (($msg['role'] ?? '') === 'seat' && $question !== null && !isset($alreadyShared[(string) $question['id']])) {
                $toShare[] = $question;
            }
            $toShare[] = $msg;

            $prevCopyId = null;
            foreach ($toShare as $i => $m) {
                $copy = $m;
                $copy['id'] = Messages::id('msg_shared');
                $copy['visibility'] = 'public';
                $copy['shared_from_id'] = (string) $m['id'];
                $copy['created_at'] = Messages::nowMs() + $i;
                unset($copy['thread_seat_id'], $copy['context_mode']);
                if ($i > 0 && $prevCopyId !== null) {
                    $copy['reply_to_id'] = $prevCopyId;
                }
                $this->append($r, $copy);
                $prevCopyId = $copy['id'];
            }
        });
    }

    /**
     * Imports one discussion saved by the old browser-only version (localStorage `oracul_sessions_v1`).
     * Idempotent: the same session id is imported only once. Voice clips already in the disk
     * cache are marked ready; nothing is sent to Telegram.
     *
     * @param array<string, mixed> $session
     * @return bool true when imported, false when it already existed or was empty
     */
    public function importSession(int $tgId, array $session): bool
    {
        $sid = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($session['id'] ?? '')) ?: '';
        $question = trim((string) ($session['question'] ?? ''));
        $messages = is_array($session['messages'] ?? null) ? $session['messages'] : [];
        if ($sid === '' || $question === '' || $messages === []) {
            return false;
        }
        $uid = 'imp_' . substr($sid, 0, 50);
        if ($this->rooms->findByUid($uid) !== null) {
            return false;
        }

        $seats = [];
        foreach (is_array($session['seats'] ?? null) ? $session['seats'] : [] as $seat) {
            if (is_array($seat) && is_array($seat['persona'] ?? null) && $this->proxy->isAllowedModel((string) ($seat['model'] ?? ''))) {
                $seats[] = $seat;
            }
        }
        $seats = $this->sanitizeSeats($seats);

        $voices = [];
        $seatStatus = [];
        foreach ($messages as $m) {
            if (is_array($m) && ($m['role'] ?? '') === 'seat' && ($m['seat_id'] ?? '') !== '' && ($m['voice_id'] ?? '') !== '') {
                $voices[(string) $m['seat_id']] = (string) $m['voice_id'];
            }
        }
        foreach ($seats as $seat) {
            $seatStatus[$seat['seat_id']] = 'done';
        }
        $settings = $this->users->getSettings($tgId);
        $state = [
            'phase' => 'discussion',
            'phase_label' => 'Импортировано из браузера',
            'seat_status' => $seatStatus,
            'floor_seat_id' => null,
            'queue' => [],
            'voices' => array_merge(Messages::castVoices($seats, $this->personas->getVoiceCatalog()), $voices),
            'stage1' => ['pending' => 0, 'ok' => count($seats)],
            'disc' => null,
            'summary' => null,
            'pending_replies' => [],
            'followup_queued' => false,
        ];

        $this->rooms->transactional(function () use ($tgId, $question, $seats, $settings, $state, $session, $messages, $uid): void {
            $room = $this->rooms->createRoom($tgId, $question, $seats, $settings, $state, 'idle', max(1, (int) ($session['current_round'] ?? 1)), $uid);
            foreach ($messages as $m) {
                if (!is_array($m) || trim((string) ($m['content'] ?? '')) === '') {
                    continue;
                }
                $ready = false;
                if (in_array($m['role'] ?? '', ['seat', 'oracle'], true) && ($m['voice_id'] ?? '') !== '') {
                    try {
                        $ready = is_file($this->proxy->ttsCachePath((string) $m['content'], (string) $m['voice_id']));
                    } catch (\InvalidArgumentException) {
                        $ready = false;
                    }
                }
                $this->rooms->appendMessage($room['id'], $m, ['voice_status' => $ready ? 'ready' : 'none']);
            }
            $created = (int) ($session['created_at'] ?? 0);
            $updated = (int) ($session['updated_at'] ?? $created);
            if ($created > 0) {
                $this->rooms->setTimestamps($room['id'], $created, max($created, $updated));
            }
        });

        return true;
    }

    /**
     * @param array<string, mixed> $r
     */
    private function assertIdle(array $r): void
    {
        if ($r['status'] === 'running') {
            throw new \DomainException('Стол ещё работает — дождитесь окончания или нажмите «Стоп»');
        }
    }

    /**
     * @param list<mixed> $seats
     * @return list<array<string, mixed>>
     */
    public function sanitizeSeats(array $seats): array
    {
        $result = [];
        $usedIds = [];
        foreach (array_slice($seats, 0, self::MAX_SEATS) as $i => $seat) {
            if (!is_array($seat) || !is_array($seat['persona'] ?? null)) {
                continue;
            }
            $model = trim((string) ($seat['model'] ?? ''));
            if (!$this->proxy->isAllowedModel($model)) {
                throw new \InvalidArgumentException('Модель недоступна. Проверьте провайдеров.');
            }
            $seatId = (string) ($seat['seat_id'] ?? '');
            if (!preg_match('/^[\w-]{1,64}$/', $seatId) || isset($usedIds[$seatId])) {
                $seatId = 'seat_' . ($i + 1) . '_' . bin2hex(random_bytes(2));
            }
            $usedIds[$seatId] = true;

            $persona = [];
            foreach (['id', 'name', 'era', 'category', 'initials', 'color', 'gender', 'voice_id', 'tagline'] as $key) {
                $persona[$key] = mb_substr(trim((string) ($seat['persona'][$key] ?? '')), 0, 300);
            }
            $persona['persona_prompt'] = mb_substr(trim((string) ($seat['persona']['persona_prompt'] ?? '')), 0, 12000);
            if ($persona['name'] === '') {
                continue;
            }
            $entry = ['seat_id' => $seatId, 'persona' => $persona, 'model' => $model];
            $effort = ProxyClientService::sanitizeReasoningEffort($seat['reasoning_effort'] ?? '');
            if ($effort !== '') {
                $entry['reasoning_effort'] = $effort;
            }
            $result[] = $entry;
        }

        return $result;
    }

    public static function topicUrl(?int $threadId): ?string
    {
        if ($threadId === null) {
            return null;
        }

        return 'https://t.me/' . Env::get('TELEGRAM_BOT_USERNAME') . '/' . $threadId;
    }
}
