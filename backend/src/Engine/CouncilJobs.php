<?php

declare(strict_types=1);

namespace App\Engine;

use App\Repository\JobQueue;
use App\Repository\RoomRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\UsageMeter;
use App\Service\CouncilService;
use App\Service\ProxyClientService;

/**
 * Job handlers of the council engine (server port of the orchestration in CouncilPage.tsx).
 *
 * Every handler first does the slow model call without any lock, then applies the result in a
 * short row-locked transaction that re-checks the room state. That keeps handlers idempotent:
 * a job re-run after a crash, or a job of a stopped run, never adds a second speech.
 */
final class CouncilJobs
{
    public const TYPES = ['stage1_seat', 'discussion_bid', 'discussion_turn', 'reply_turn', 'summary_seat', 'synthesis', 'tts'];

    private const BID_ORDER = ['raise_hand' => 0, 'wait' => 1, 'pass' => 2];

    public function __construct(
        private readonly RoomRepository $rooms,
        private readonly JobQueue $jobs,
        private readonly RoomService $roomService,
        private readonly CouncilService $council,
        private readonly ProxyClientService $proxy,
        private readonly UsageMeter $meter,
        private readonly BillingService $billing,
    ) {}

    /**
     * @param array<string, mixed> $job
     */
    public function run(array $job): void
    {
        match ($job['type']) {
            'stage1_seat' => $this->stage1Seat($job),
            'discussion_bid' => $this->discussionBid($job),
            'discussion_turn' => $this->discussionTurn($job),
            'reply_turn' => $this->replyTurn($job),
            'summary_seat' => $this->summarySeat($job),
            'synthesis' => $this->synthesis($job),
            'tts' => $this->tts($job),
        };
    }

    /**
     * Called once when a job failed for good (all retries spent): the table never hangs.
     *
     * @param array<string, mixed> $job
     */
    public function onFinalFailure(array $job, string $reason): void
    {
        $roomId = (int) $job['room_id'];
        $p = $job['payload'];

        if ($job['type'] === 'tts') {
            $this->rooms->updateMessage((int) ($p['message_id'] ?? 0), ['voice_status' => 'failed']);
            return;
        }

        $this->roomService->mutate($roomId, function (array &$r) use ($job, $p, $reason): void {
            $seat = self::findSeat($r, (string) ($p['seat_id'] ?? ''));
            $name = $seat['persona']['name'] ?? 'Участник';
            $model = $seat['model'] ?? '';

            switch ($job['type']) {
                case 'stage1_seat':
                    if (!$this->stillActive($r, $job) || ($r['state']['seat_status'][$p['seat_id']] ?? '') !== 'thinking') {
                        return;
                    }
                    $r['state']['seat_status'][$p['seat_id']] = 'error';
                    $this->roomService->append($r, Messages::event("⚠️ {$name} ({$model}) не смог ответить: {$reason}", 'initial', 1, Messages::ERROR_COLOR), ['telegram' => true]);
                    $this->stage1Settled($r);
                    return;

                case 'discussion_bid':
                    if ($this->stillActive($r, $job)) {
                        $this->endDiscussion($r, 'Дискуссия прервана: ' . $reason);
                    }
                    return;

                case 'discussion_turn':
                    if (!$this->stillActive($r, $job) || ($r['state']['disc']['awaiting'] ?? '') !== ($p['token'] ?? '')) {
                        return;
                    }
                    $r['state']['disc']['awaiting'] = null;
                    $r['state']['seat_status'][$p['seat_id']] = 'error';
                    $this->roomService->append($r, Messages::event("⚠️ {$name} не смог ответить: {$reason}", 'discussion', (int) $r['current_round'], Messages::ERROR_COLOR), ['telegram' => true]);
                    $this->jobs->enqueue('discussion_bid', (int) $r['id'], [], '', (int) $r['run_id'], 0, 0, 3);
                    return;

                case 'reply_turn':
                    $userUid = (string) ($p['user_uid'] ?? '');
                    if (!isset($r['state']['pending_replies'][$userUid])) {
                        return;
                    }
                    unset($r['state']['pending_replies'][$userUid]);
                    $isPrivate = ($p['mode'] ?? 'public') !== 'public';
                    $event = Messages::event("⚠️ {$name} не ответил (после 3 повторов): {$reason}. Сообщение сохранено — можно отправить ещё раз.", 'reply', (int) $r['current_round'], Messages::ERROR_COLOR);
                    if ($isPrivate) {
                        $event['visibility'] = 'private';
                        $event['thread_seat_id'] = (string) $p['seat_id'];
                    }
                    if ($r['status'] !== 'running') {
                        $r['state']['seat_status'][$p['seat_id']] = 'error';
                    }
                    $this->roomService->append($r, $event, ['telegram' => !$isPrivate]);
                    return;

                case 'summary_seat':
                    if (!$this->stillActive($r, $job) || ($r['state']['seat_status'][$p['seat_id']] ?? '') !== 'thinking') {
                        return;
                    }
                    $r['state']['seat_status'][$p['seat_id']] = 'error';
                    $last = $this->summarySettled($r);
                    $this->roomService->append($r, Messages::event("⚠️ {$name} ({$model}) не смог подвести итог: {$reason}", 'summary', (int) $r['current_round'], Messages::ERROR_COLOR), ['telegram' => true, 'buttons' => $last ? 'end' : null]);
                    if ($last) {
                        $this->summariesDone($r);
                    }
                    return;

                case 'synthesis':
                    if (!$this->stillActive($r, $job)) {
                        return;
                    }
                    $this->roomService->append($r, Messages::event("⚠️ Оракул не смог собрать итог: {$reason}", 'synthesis', (int) $r['current_round'], Messages::ERROR_COLOR), ['telegram' => true, 'buttons' => 'end']);
                    $this->afterFinalStage($r, 'Ошибка');
                    return;
            }
        });
    }

    // ------------------------------------------------------------ Stage 1

    /**
     * @param array<string, mixed> $job
     */
    private function stage1Seat(array $job): void
    {
        $room = $this->activeRoom($job);
        $seatId = (string) ($job['payload']['seat_id'] ?? '');
        $seat = $room !== null ? self::findSeat($room, $seatId) : null;
        if ($room === null || $seat === null || ($room['state']['seat_status'][$seatId] ?? '') !== 'thinking') {
            return;
        }

        // Stage 1 is blind: no seat sees the others
        $res = $this->council->executeSeatTurn([
            'question' => $room['question'],
            'seat' => $seat,
            'all_seats' => $room['seats'],
            'phase' => 'initial',
            'round' => 1,
            'history' => [],
            'web_search' => (bool) ($room['settings']['web_search'] ?? true),
            'author_name' => $this->roomService->authorName($room),
        ]);
        if (trim((string) $res['content']) === '') {
            throw new \RuntimeException('пустой ответ модели');
        }

        $this->roomService->mutate($room['id'], function (array &$r) use ($job, $seat, $seatId, $res): void {
            if (!$this->stillActive($r, $job) || ($r['state']['seat_status'][$seatId] ?? '') !== 'thinking') {
                return;
            }
            $this->roomService->append($r, Messages::seat($seat, $this->voiceFor($r, $seat), (string) $res['model'], 'initial', 1, (string) $res['content'], self::turnMeta($res)));
            $r['state']['seat_status'][$seatId] = 'done';
            $r['state']['stage1']['ok'] = (int) ($r['state']['stage1']['ok'] ?? 0) + 1;
            $this->stage1Settled($r);
        });
    }

    /**
     * One Stage 1 seat finished (answered or failed); the last one starts the live discussion.
     *
     * @param array<string, mixed> $r
     */
    private function stage1Settled(array &$r): void
    {
        $r['state']['stage1']['pending'] = max(0, (int) ($r['state']['stage1']['pending'] ?? 1) - 1);
        if ($r['state']['stage1']['pending'] > 0) {
            return;
        }
        if ((int) ($r['state']['stage1']['ok'] ?? 0) === 0) {
            $this->roomService->finish($r, 'Ошибка');
            $this->roomService->append($r, Messages::event('⚠️ Ни одна модель не ответила на Этапе 1. Проверьте модели за столом и запустите заново.', 'initial', 1, Messages::ERROR_COLOR), ['telegram' => true]);
            return;
        }
        if ((bool) ($r['state']['followup_queued'] ?? false)) {
            // The author wrote during Stage 1: everyone answers him first
            $this->roomService->beginDiscussion($r, 2, 'author');
            return;
        }
        // Stage 1 was cycle 1: the seats now decide who wants to speak again
        $this->roomService->beginDiscussion($r, 2, 'after_stage1');
    }

    // ---------------------------------------------------- live discussion

    /**
     * One step of the discussion (re-queued after every speech):
     * - the author has just spoken → a mandatory cycle: every seat answers in turn
     *   (seats the author named go first);
     * - the current cycle still has speakers → the next one gets the floor;
     * - the cycle is over → every seat decides to raise a hand or stay silent; the raised hands
     *   form the next cycle. Nobody raised a hand, or max_cycles is reached → the discussion ends.
     *
     * @param array<string, mixed> $job
     */
    private function discussionBid(array $job): void
    {
        $room = $this->activeRoom($job);
        if ($room === null || ($room['state']['phase'] ?? '') !== 'discussion' || !is_array($room['state']['disc'] ?? null)) {
            return;
        }

        $poll = $this->roomService->mutate($room['id'], function (array &$r) use ($job): ?array {
            if (!$this->stillActive($r, $job) || ($r['state']['phase'] ?? '') !== 'discussion' || !is_array($r['state']['disc'] ?? null)) {
                return null;
            }
            $d = $r['state']['disc'];
            if (($d['awaiting'] ?? null) !== null) {
                // A speech is in flight; its job queues the next step
                return null;
            }
            $owner = (int) $r['owner_tg_id'];
            if (!$this->billing->canSpend($owner)) {
                // Billing: the money ran out mid-discussion — the table stops after the last speech
                $this->endDiscussion($r, '💳 Баланс исчерпан (' . BillingService::money($this->billing->balance($owner)) . '). Пополните его — и стол продолжит с этого места.');
                return null;
            }
            $round = (int) $r['current_round'];
            $max = (int) ($d['max_cycles'] ?? RoomService::DEFAULT_CYCLES);

            if ((bool) ($d['restart'] ?? false)) {
                $seatIds = array_map(static fn(array $s): string => (string) $s['seat_id'], $r['seats']);
                $focus = array_values(array_filter(
                    (array) ($r['state']['author_focus'] ?? []),
                    static fn(mixed $id): bool => in_array($id, $seatIds, true)
                ));
                $order = array_values(array_unique(array_merge($focus, $seatIds)));
                $d['restart'] = false;
                $d['cycle'] = 1;
                $d['mandatory'] = true;
                $d['order'] = $order;
                $d['intents'] = (object) [];
                $r['state']['queue'] = [];
                $names = array_map(static fn(string $id): string => (string) (self::findSeat($r, $id)['persona']['name'] ?? ''), $order);
                $this->roomService->append($r, Messages::event('🔁 Круг 1 из ' . $max . ' · отвечают все по очереди: ' . implode(' → ', $names), 'discussion', $round));
            }

            $order = array_values((array) ($d['order'] ?? []));
            while ($order !== []) {
                $seatId = (string) array_shift($order);
                $seat = self::findSeat($r, $seatId);
                if ($seat === null) {
                    continue;
                }
                $cycle = max(1, (int) ($d['cycle'] ?? 1));
                $intents = (array) ($d['intents'] ?? []);
                $d['order'] = $order;
                $d['turns'] = (int) ($d['turns'] ?? 0) + 1;
                $d['last_speaker'] = $seatId;
                $token = $seatId . '#' . $d['turns'] . '#' . bin2hex(random_bytes(3));
                $d['awaiting'] = $token;
                $r['state']['disc'] = $d;
                $r['state']['floor_seat_id'] = $seatId;
                $r['state']['phase_label'] = 'Этап ' . $round . ' · Круг ' . $cycle . ' из ' . $max . ' · Говорит ' . $seat['persona']['name'];
                foreach ($r['seats'] as $s) {
                    $id = (string) $s['seat_id'];
                    $current = (string) ($r['state']['seat_status'][$id] ?? '');
                    $r['state']['seat_status'][$id] = match (true) {
                        $id === $seatId => 'thinking',
                        in_array($id, $order, true) => 'hand',
                        $current === 'passed' || $current === 'error' => $current,
                        default => 'done',
                    };
                }
                $this->jobs->enqueue('discussion_turn', (int) $r['id'], [
                    'seat_id' => $seatId,
                    'intent' => (string) ($intents[$seatId] ?? ''),
                    'token' => $token,
                    'cycle' => $cycle,
                    'must_speak' => (bool) ($d['mandatory'] ?? false),
                ], '', (int) $r['run_id'], 0, 0, 4);

                return null;
            }
            $d['order'] = [];
            $r['state']['disc'] = $d;

            $cycle = (int) ($d['cycle'] ?? 0);
            if ($cycle >= $max) {
                $this->endDiscussion($r, 'Прошли все круги (' . $max . '). Можно ответить столу, продолжить дискуссию или собрать итог.');
                return null;
            }

            $r['state']['floor_seat_id'] = null;
            $r['state']['phase_label'] = 'Этап ' . $round . ' · ' . ($cycle > 0 ? 'Круг ' . $cycle . ' закончен — кто поднимет руку?' : 'Кто поднимет руку?');
            foreach ($r['seats'] as $s) {
                $r['state']['seat_status'][$s['seat_id']] = 'bidding';
            }

            return ['cycle' => $cycle, 'max' => $max];
        });
        if ($poll === null) {
            return;
        }

        // Every seat decides at the same time: raise a hand for the next cycle or stay silent
        $history = Messages::transcript($this->rooms->listPayloads($room['id']));
        $bids = [];
        $raw = $this->council->bidMany($room['question'], $room['seats'], $history, $this->roomService->authorName($room), $poll['cycle'] + 1, $poll['max']);
        foreach ($raw as $i => $bid) {
            $persona = $room['seats'][$i]['persona'];
            $bid['initials'] = (string) ($persona['initials'] ?? '');
            $bid['color'] = (string) ($persona['color'] ?? '#94a3b8');
            if ($bid['action'] !== 'raise_hand') {
                // «wait» from an old prompt counts as silence too
                $bid['action'] = 'pass';
            }
            if ($bid['error'] !== '') {
                $bid['intent'] = '⚠️ модель ' . $room['seats'][$i]['model'] . ' не ответила: ' . $bid['error'];
            }
            unset($bid['error'], $bid['model']);
            $bids[] = $bid;
        }

        $this->roomService->mutate($room['id'], function (array &$r) use ($job, $bids, $poll): void {
            if (!$this->stillActive($r, $job) || ($r['state']['phase'] ?? '') !== 'discussion' || !is_array($r['state']['disc'] ?? null)) {
                return;
            }
            $d = $r['state']['disc'];
            if (($d['awaiting'] ?? null) !== null) {
                return;
            }
            if ((bool) ($d['restart'] ?? false)) {
                // The author spoke during the poll: everyone answers him first
                $this->jobs->enqueue('discussion_bid', (int) $r['id'], [], '', (int) $r['run_id'], 0, 0, 3);
                return;
            }
            $spoken = (array) ($d['spoken'] ?? []);

            $queue = $bids;
            usort($queue, static fn(array $a, array $b): int => (self::BID_ORDER[$a['action']] <=> self::BID_ORDER[$b['action']]) ?: ($b['urgency'] <=> $a['urgency']));
            $r['state']['queue'] = $queue;
            foreach ($bids as $b) {
                $r['state']['seat_status'][$b['seat_id']] = $b['action'] === 'raise_hand' ? 'hand' : 'passed';
            }

            $hands = array_values(array_filter($bids, static fn(array $b): bool => $b['action'] === 'raise_hand'));
            usort($hands, static fn(array $a, array $b): int => ($b['urgency'] <=> $a['urgency']) ?: (($spoken[$a['seat_id']] ?? 0) <=> ($spoken[$b['seat_id']] ?? 0)));

            $cycle = (int) $poll['cycle'];
            if ($hands === []) {
                $silent = implode(', ', array_map(static fn(array $b): string => (string) $b['persona_name'], $bids));
                $this->endDiscussion($r, ($cycle > 0
                    ? 'Круг ' . $cycle . ' закончен, рук больше нет: все высказались.'
                    : 'Никто не поднял руку: новых аргументов нет.') . ($silent !== '' ? ' 🤐 Молчат: ' . $silent . '.' : ''));
                return;
            }

            $next = $cycle + 1;
            $intents = [];
            foreach ($hands as $h) {
                $intents[$h['seat_id']] = (string) $h['intent'];
            }
            $d['cycle'] = $next;
            $d['mandatory'] = false;
            $d['order'] = array_map(static fn(array $h): string => (string) $h['seat_id'], $hands);
            $d['intents'] = (object) $intents;
            $r['state']['disc'] = $d;
            $evt = Messages::event(
                'Круг ' . $next . ' из ' . (int) $poll['max'] . ' · ' . Messages::describeCycleBids($hands, $bids),
                'discussion',
                (int) $r['current_round']
            );
            $evt['bids'] = $bids;
            $this->roomService->append($r, $evt);
            $this->jobs->enqueue('discussion_bid', (int) $r['id'], [], '', (int) $r['run_id'], 0, 0, 3);
        });
    }

    /**
     * @param array<string, mixed> $job
     */
    private function discussionTurn(array $job): void
    {
        $p = $job['payload'];
        $room = $this->activeRoom($job);
        $seat = $room !== null ? self::findSeat($room, (string) ($p['seat_id'] ?? '')) : null;
        if ($room === null || $seat === null || ($room['state']['disc']['awaiting'] ?? '') !== ($p['token'] ?? '')) {
            return;
        }

        $res = $this->council->executeSeatTurn([
            'question' => $room['question'],
            'seat' => $seat,
            'all_seats' => $room['seats'],
            'phase' => 'discussion',
            'round' => (int) $room['current_round'],
            'intent' => (string) ($p['intent'] ?? ''),
            'cycle' => (int) ($p['cycle'] ?? 0),
            'must_speak' => (bool) ($p['must_speak'] ?? false),
            'history' => Messages::transcript($this->rooms->listPayloads($room['id'])),
            'web_search' => (bool) ($room['settings']['web_search'] ?? true),
            'author_name' => $this->roomService->authorName($room),
        ]);

        $this->roomService->mutate($room['id'], function (array &$r) use ($job, $p, $seat, $res): void {
            if (!$this->stillActive($r, $job) || ($r['state']['disc']['awaiting'] ?? '') !== ($p['token'] ?? '')) {
                return;
            }
            $seatId = $seat['seat_id'];
            $r['state']['disc']['awaiting'] = null;

            if (($res['passed'] ?? false) || trim((string) $res['content']) === '') {
                $r['state']['seat_status'][$seatId] = 'passed';
                $this->roomService->append($r, Messages::event('🤐 ' . $seat['persona']['name'] . ' промолчал', 'discussion', (int) $r['current_round'], (string) ($seat['persona']['color'] ?? Messages::EVENT_COLOR)));
            } else {
                $spoken = (array) ($r['state']['disc']['spoken'] ?? []);
                $spoken[$seatId] = ($spoken[$seatId] ?? 0) + 1;
                $r['state']['disc']['spoken'] = $spoken;
                $extra = self::turnMeta($res) + [
                    'intent' => (string) ($p['intent'] ?? ''),
                ];
                if ((int) ($p['cycle'] ?? 0) > 0) {
                    $extra['cycle'] = (int) $p['cycle'];
                }
                $this->roomService->append($r, Messages::seat($seat, $this->voiceFor($r, $seat), (string) $res['model'], 'discussion', (int) $r['current_round'], (string) $res['content'], $extra));
                $r['state']['seat_status'][$seatId] = 'done';
            }

            $this->jobs->enqueue('discussion_bid', (int) $r['id'], [], '', (int) $r['run_id'], 0, 0, 3);
        });
    }

    /**
     * @param array<string, mixed> $r
     */
    private function endDiscussion(array &$r, string $note): void
    {
        $round = (int) $r['current_round'];
        if (is_array($r['state']['disc'] ?? null)) {
            $r['state']['disc']['awaiting'] = null;
        }
        $this->roomService->finish($r, $round <= 2 ? 'Дискуссия завершена' : 'Раунд ' . $round . ' завершён');
        $this->roomService->append($r, Messages::event('🏁 ' . $note, 'discussion', $round), ['telegram' => true, 'buttons' => 'end']);
    }

    // ------------------------------------------------- replies to one seat

    /**
     * @param array<string, mixed> $job
     */
    private function replyTurn(array $job): void
    {
        $p = $job['payload'];
        $userUid = (string) ($p['user_uid'] ?? '');
        $room = $this->rooms->findById((int) $job['room_id']);
        $seat = $room !== null ? self::findSeat($room, (string) ($p['seat_id'] ?? '')) : null;
        if ($room === null || $seat === null || !isset($room['state']['pending_replies'][$userUid])) {
            return;
        }

        $payloads = $this->rooms->listPayloads($room['id']);
        $index = null;
        foreach ($payloads as $i => $m) {
            if (($m['id'] ?? '') === $userUid) {
                $index = $i;
                break;
            }
        }
        if ($index === null) {
            return;
        }
        $userMsg = $payloads[$index];
        $mode = (string) ($p['mode'] ?? 'public');

        // The model gets the history BEFORE the author's message (the message itself is author_message)
        $author = $this->roomService->authorName($room);
        $res = $this->council->executeSeatTurn([
            'author_name' => $author,
            'question' => $room['question'],
            'seat' => $seat,
            'all_seats' => $room['seats'],
            'phase' => 'reply',
            'round' => (int) ($userMsg['round'] ?? $room['current_round']),
            'context_mode' => $mode,
            'author_message' => (string) $userMsg['content'],
            'quote' => (string) ($userMsg['quote'] ?? ''),
            'quote_author' => (string) ($userMsg['quote_author'] ?? ''),
            'history' => Messages::transcript(array_slice($payloads, 0, $index)),
            'web_search' => (bool) ($room['settings']['web_search'] ?? true),
        ]);
        if (trim((string) $res['content']) === '') {
            throw new \RuntimeException('пустой ответ модели');
        }

        $this->roomService->mutate($room['id'], function (array &$r) use ($userUid, $userMsg, $seat, $mode, $res, $author): void {
            if (!isset($r['state']['pending_replies'][$userUid])) {
                return;
            }
            unset($r['state']['pending_replies'][$userUid]);
            $isPrivate = $mode !== 'public';
            $extra = self::turnMeta($res) + [
                'visibility' => $isPrivate ? 'private' : 'public',
                'reply_to_id' => $userUid,
            ];
            if ($author !== '') {
                $extra['reply_to_name'] = $author;
            }
            if ($isPrivate) {
                $extra['thread_seat_id'] = $seat['seat_id'];
                $extra['context_mode'] = $mode === 'private_own' ? 'own' : 'full';
            }
            $this->roomService->append($r, Messages::seat($seat, $this->voiceFor($r, $seat), (string) $res['model'], 'reply', (int) ($userMsg['round'] ?? $r['current_round']), (string) $res['content'], $extra), [
                'buttons' => !$isPrivate && $r['status'] !== 'running' ? 'end' : null,
            ]);
            if ($r['status'] !== 'running') {
                $r['state']['seat_status'][$seat['seat_id']] = 'done';
            }
        });
    }

    // ------------------------------------------------ summaries and Oracle

    /**
     * @param array<string, mixed> $job
     */
    private function summarySeat(array $job): void
    {
        $seatId = (string) ($job['payload']['seat_id'] ?? '');
        $room = $this->activeRoom($job);
        $seat = $room !== null ? self::findSeat($room, $seatId) : null;
        if ($room === null || $seat === null || ($room['state']['phase'] ?? '') !== 'summary' || ($room['state']['seat_status'][$seatId] ?? '') !== 'thinking') {
            return;
        }
        $round = (int) ($job['payload']['round'] ?? $room['current_round']);

        $res = $this->council->executeSeatTurn([
            'author_name' => $this->roomService->authorName($room),
            'question' => $room['question'],
            'seat' => $seat,
            'all_seats' => $room['seats'],
            'phase' => 'summary',
            'round' => $round,
            'history' => Messages::transcript($this->rooms->listPayloads($room['id'])),
            'web_search' => false,
        ]);
        if (trim((string) $res['content']) === '') {
            throw new \RuntimeException('пустой ответ');
        }

        $this->roomService->mutate($room['id'], function (array &$r) use ($job, $seat, $seatId, $round, $res): void {
            if (!$this->stillActive($r, $job) || ($r['state']['seat_status'][$seatId] ?? '') !== 'thinking') {
                return;
            }
            $r['state']['seat_status'][$seatId] = 'done';
            $last = $this->summarySettled($r);
            $this->roomService->append($r, Messages::seat($seat, $this->voiceFor($r, $seat), (string) $res['model'], 'summary', $round, (string) $res['content'], self::turnMeta($res)), [
                'buttons' => $last ? 'end' : null,
            ]);
            if ($last) {
                $this->summariesDone($r);
            }
        });
    }

    /**
     * @param array<string, mixed> $r
     * @return bool true when this was the last summary
     */
    private function summarySettled(array &$r): bool
    {
        $pending = max(0, (int) ($r['state']['summary']['pending'] ?? 1) - 1);
        $r['state']['summary']['pending'] = $pending;

        return $pending === 0;
    }

    /**
     * @param array<string, mixed> $r
     */
    private function summariesDone(array &$r): void
    {
        $this->afterFinalStage($r, 'Итоги подведены');
    }

    /**
     * @param array<string, mixed> $job
     */
    private function synthesis(array $job): void
    {
        $room = $this->activeRoom($job);
        if ($room === null || ($room['state']['phase'] ?? '') !== 'synthesis') {
            return;
        }
        $p = $job['payload'];
        $oracleModel = trim((string) ($p['oracle_model'] ?? ''))
            ?: trim((string) ($room['settings']['oracle_model'] ?? ''))
            ?: (string) ($room['seats'][0]['model'] ?? '');
        $oracleEffort = trim((string) ($p['oracle_reasoning_effort'] ?? ''))
            ?: trim((string) ($room['settings']['oracle_reasoning_effort'] ?? ''))
            ?: (string) ($room['seats'][0]['reasoning_effort'] ?? '');

        $res = $this->council->synthesizeCouncil([
            'author_name' => $this->roomService->authorName($room),
            'question' => $room['question'],
            'history' => Messages::transcript($this->rooms->listPayloads($room['id'])),
            'model' => $oracleModel,
            'reasoning_effort' => $oracleEffort,
        ]);

        $this->roomService->mutate($room['id'], function (array &$r) use ($job, $res): void {
            if (!$this->stillActive($r, $job) || ($r['state']['phase'] ?? '') !== 'synthesis') {
                return;
            }
            $this->roomService->append($r, Messages::oracle((string) $res['model'], (int) $r['current_round'], (string) $res['content'], self::turnMeta($res)), ['buttons' => 'end']);
            $this->afterFinalStage($r, 'Итог готов');
        });
    }

    /**
     * After summaries / Oracle: a remark the author sent meanwhile starts the next discussion round.
     *
     * @param array<string, mixed> $r
     */
    private function afterFinalStage(array &$r, string $label): void
    {
        if ((bool) ($r['state']['followup_queued'] ?? false)) {
            $this->roomService->beginDiscussion($r, max(2, (int) $r['current_round']) + 1, 'author');
            return;
        }
        $this->roomService->finish($r, $label);
    }

    // ---------------------------------------------------------------- voice

    /**
     * @param array<string, mixed> $job
     */
    private function tts(array $job): void
    {
        $row = $this->rooms->findMessageById((int) ($job['payload']['message_id'] ?? 0));
        if ($row === null || $row['voice_status'] !== 'pending') {
            return;
        }
        $msg = $row['payload'];
        // Billing: the clip's characters belong to the speech it voices
        $this->meter->attachTo($row['db_id']);
        $this->proxy->synthesizeSpeech((string) ($msg['content'] ?? ''), (string) ($msg['voice_id'] ?? '') ?: Messages::DEFAULT_VOICE);
        $this->rooms->updateMessage($row['db_id'], ['voice_status' => 'ready']);
    }

    // -------------------------------------------------------------- helpers

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>|null the room while this job's run is still current
     */
    private function activeRoom(array $job): ?array
    {
        $room = $this->rooms->findById((int) $job['room_id']);
        if ($room === null || !$this->stillActive($room, $job)) {
            return null;
        }

        return $room;
    }

    /**
     * @param array<string, mixed> $room
     * @param array<string, mixed> $job
     */
    private function stillActive(array $room, array $job): bool
    {
        return $room['status'] === 'running' && (int) $room['run_id'] === (int) $job['run_id'];
    }

    /**
     * @param array<string, mixed> $room
     * @return array<string, mixed>|null
     */
    public static function findSeat(array $room, string $seatId): ?array
    {
        foreach ($room['seats'] as $seat) {
            if (($seat['seat_id'] ?? '') === $seatId) {
                return $seat;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $room
     * @param array<string, mixed> $seat
     */
    private function voiceFor(array $room, array $seat): string
    {
        return (string) ($room['state']['voices'][$seat['seat_id']] ?? '')
            ?: (string) ($seat['persona']['voice_id'] ?? '')
            ?: Messages::DEFAULT_VOICE;
    }

    /**
     * Extracts searches, reasoning trace, reasoning_effort and reasoning_tokens from a turn/synthesis result.
     *
     * @param array<string, mixed> $res
     * @return array<string, mixed>
     */
    private static function turnMeta(array $res): array
    {
        $meta = [];
        if (isset($res['searches']) && is_array($res['searches']) && $res['searches'] !== []) {
            $meta['searches'] = $res['searches'];
        }
        $effort = trim((string) ($res['reasoning_effort'] ?? ''));
        if ($effort !== '') {
            $meta['reasoning_effort'] = $effort;
        }
        $reasoning = trim((string) ($res['reasoning'] ?? ''));
        if ($reasoning !== '') {
            $meta['reasoning'] = $reasoning;
        }
        $rTokens = (int) ($res['usage']['reasoning_tokens'] ?? 0);
        if ($rTokens > 0) {
            $meta['reasoning_tokens'] = $rTokens;
        }

        return $meta;
    }
}
