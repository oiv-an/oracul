<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Orchestrates single-seat turns and final synthesis for the Oracul council.
 *
 * Deliberation mechanics:
 * - Phase "initial": Seat answers the user's question independently in character
 *   (blind to peers' initial opinions so each persona forms an authentic, uncontaminated view).
 * - Phase "verdict": Seat reads EVERY other participant's prior opinions/arguments
 *   (plus any user follow-ups) and delivers a sharp second verdict — agreeing, attacking
 *   weak points, refining their stance, and giving a concrete recommendation.
 * - Phase "discussion": Free-flow live debate. The seat that won the floor (via bids)
 *   reacts to the latest speakers by name, or yields with the [ПАС] marker.
 * - Phase "reply": The author talks to ONE seat directly, optionally quoting a fragment:
 *   publicly (the whole table hears it), privately with the full table context, or
 *   privately one-on-one (the seat sees only its own speeches + the private thread).
 *   Private messages are filtered out here, server-side, for every other seat and for the
 *   Oracle, so any client (web, the planned Telegram bot) can send the full session history.
 * - Bids: Cheap strict-JSON call where every seat decides to raise_hand / wait / pass
 *   with an urgency score and a short stated intent.
 * - Synthesis: The Oracle moderator distills all table positions, points of clash,
 *   and actionable takeaways.
 */
final class CouncilService
{
    private const PASS_MARKER = '[ПАС]';

    private const MARKDOWN_RULES = <<<'MD'
ОФОРМЛЕНИЕ ОТВЕТА (Markdown):
- Выделяй ключевые тезисы **жирным**.
- Используй короткие списки (`-` или `1.`), если перечисляешь шаги или аргументы.
- Для смысловых блоков допускаются подзаголовки `###`, но не более 2–3 на ответ.
- Не используй таблицы, код и заголовки первого/второго уровня.
MD;

    /**
     * Telegram first name of the room owner for the prompt being built (empty = unknown).
     * Set at the start of every public entry point; used by formatHistoryForSeat().
     */
    private string $authorName = '';

    public function __construct(
        private readonly ProxyClientService $proxyClient,
    ) {}

    /** How the transcript names the author: «<name> (автор вопроса)» or «Автор вопроса». */
    private function authorTag(): string
    {
        return $this->authorName !== '' ? $this->authorName . ' (автор вопроса)' : 'Автор вопроса';
    }

    /**
     * Generates one turn for a single seat at the roundtable.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function executeSeatTurn(array $payload): array
    {
        $question = trim((string) ($payload['question'] ?? ''));
        if ($question === '') {
            throw new \InvalidArgumentException('Question is required');
        }

        $seat = is_array($payload['seat'] ?? null) ? $payload['seat'] : [];
        $persona = is_array($seat['persona'] ?? null) ? $seat['persona'] : [];
        $model = trim((string) ($seat['model'] ?? ''));

        if ($model === '') {
            throw new \InvalidArgumentException('Model is required for seat');
        }

        $personaName = trim((string) ($persona['name'] ?? 'Участник'));
        $personaEra = trim((string) ($persona['era'] ?? ''));
        $personaPrompt = trim((string) ($persona['persona_prompt'] ?? ''));
        $authorName = trim((string) ($payload['author_name'] ?? ''));
        $this->authorName = $authorName;
        $authorRule = $authorName !== ''
            ? "- Автора вопроса зовут {$authorName}. Это живой человек: обращайся к нему по имени ({$authorName}) и на «вы», когда отвечаешь ему или ссылаешься на его слова."
            : '- Автор вопроса — живой человек, его имени ты не знаешь: обращайся к нему на «вы», никогда не придумывай ему имя.';

        $phase = (string) ($payload['phase'] ?? 'initial'); // 'initial' | 'verdict' | 'discussion' | 'summary' | 'reply'
        $roundNumber = max(1, (int) ($payload['round'] ?? 1));
        $seatId = (string) ($seat['seat_id'] ?? '');
        // Summary works only on what was said at the table: no new searches
        $enableWebSearch = $phase !== 'summary' && (bool) ($payload['web_search'] ?? true);

        $allSeats = is_array($payload['all_seats'] ?? null) ? $payload['all_seats'] : [];
        $history = is_array($payload['history'] ?? null) ? $payload['history'] : [];

        $rosterNames = [];
        foreach ($allSeats as $s) {
            if (is_array($s) && is_array($s['persona'] ?? null)) {
                $n = trim((string) ($s['persona']['name'] ?? ''));
                if ($n !== '') {
                    $rosterNames[] = $n;
                }
            }
        }
        $rosterLine = count($rosterNames) > 0 ? implode(', ', $rosterNames) : $personaName;
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d');

        $searchHint = $enableWebSearch ? 'Если доступен инструмент web_search, используй его для проверки актуальных фактов.' : 'Опирайся на контекст, не заявляй о поиске в интернете.';
        $systemInstructions = <<<SYS
{$personaPrompt}

КОНТЕКСТ КРУГЛОГО СТОЛА «ORACUL» (текущая дата: {$today}):
- Ты сидишь за одним столом совещания вместе с этими личностями: {$rosterLine}.
- Говори СТРОГО на русском языке от первого лица («я»), полностью оставаясь в характере, мировоззрении и манере речи ({$personaName}, {$personaEra}).
- Никогда не упоминай, что ты ИИ или языковая модель.
{$authorRule}
- {$searchHint}
- Пиши плотно, живо, без воды и общих канцелярских фраз (оптимально 120–240 слов, чтобы твою речь было интересно и читать, и слушать вслух).

SYS;
        if ($phase === 'summary') {
            // The summary is longer than a regular turn; override the length rule
            $systemInstructions .= "ВАЖНО: для итоговой выжимки правило 120–240 слов НЕ действует — объём 250–400 слов.\n\n";
        } elseif ($phase === 'reply') {
            $systemInstructions .= "ВАЖНО: это живой разговор с автором вопроса — правило 120–240 слов НЕ действует, отвечай на 60–200 слов (до 300, только если автор прямо просит развернуть).\n\n";
        }
        $systemInstructions .= self::MARKDOWN_RULES;

        $contextMode = 'public';
        if ($phase === 'reply') {
            $contextMode = (string) ($payload['context_mode'] ?? 'public');
            if (!in_array($contextMode, ['public', 'private_full', 'private_own'], true)) {
                $contextMode = 'public';
            }
            $authorMessage = trim((string) ($payload['author_message'] ?? ''));
            if ($authorMessage === '') {
                throw new \InvalidArgumentException('author_message is required for a reply');
            }
            $userContent = $this->buildReplyPrompt(
                $question,
                $history,
                $seatId,
                $personaName,
                $contextMode,
                $authorMessage,
                trim((string) ($payload['quote'] ?? '')),
                trim((string) ($payload['quote_author'] ?? ''))
            );
        } elseif ($phase === 'initial') {
            $userContent = <<<USER
ВОПРОС / ЗАДАЧА НА СОВЕЩАНИИ:
«{$question}»

СЕЙЧАС ЭТАП 1 — ПЕРВИЧНОЕ НЕЗАВИСИМОЕ МНЕНИЕ:
Остальные за столом ещё не открыли свои карты. Выскажи своё честное первичное решение:
1. Как именно ТЫ видишь корень этой задачи или проблемы?
2. Что бы ты сделал конкретно на месте автора вопроса (пошагово или ключевой ход)?
USER;
        } elseif ($phase === 'summary') {
            $transcriptText = $this->formatHistoryForSeat($history, (string) ($seat['seat_id'] ?? ''), $personaName);
            $userContent = <<<USER
ИСХОДНЫЙ ВОПРОС АВТОРА:
«{$question}»

ПОЛНАЯ СТЕНОГРАММА ВСЕГО ОБСУЖДЕНИЯ ЗА СТОЛОМ:
{$transcriptText}

СЕЙЧАС ФИНАЛ — ТВОЙ ЛИЧНЫЙ ИТОГ ОБСУЖДЕНИЯ.
Автор просит каждого участника подвести итог. Сделай содержательную выжимку от своего лица (250–400 слов), в своей манере речи:
### Что мы выяснили
Главные выводы всего обсуждения — не только твои, но и самые сильные мысли других участников (называй их по имени).
### Где я передумал и где остался при своём
Честно: что изменило твою позицию, а в чём ты по-прежнему не согласен и почему.
### Мой итоговый совет автору
Конкретные шаги 1-2-3, что делать прямо сейчас.

Не пересказывай стенограмму подряд — только суть и выводы. Текст будут слушать вслух, поэтому пиши живыми законченными фразами.
USER;
        } elseif ($phase === 'discussion') {
            $transcriptText = $this->formatHistoryForSeat($history, (string) ($seat['seat_id'] ?? ''), $personaName);
            $intent = trim((string) ($payload['intent'] ?? ''));
            $cycle = (int) ($payload['cycle'] ?? 0);
            $mustSpeak = (bool) ($payload['must_speak'] ?? false);
            $passMarker = self::PASS_MARKER;
            $who = $authorName !== '' ? $authorName : 'автор вопроса';
            if ($mustSpeak) {
                $intentLine = "Идёт круг {$cycle}: {$who} только что написал(а) столу, и сейчас по очереди отвечают ВСЕ участники. Твоя очередь.";
                $rules = <<<RULES
1. Сначала ответь на ПОСЛЕДНЕЕ сообщение ({$who}): по существу его слов, по имени, без вежливой воды.
2. Если кто-то из участников уже ответил в этом круге — учти его слова: согласись, поспорь или дополни, обращаясь по имени.
3. Добавляй только НОВОЕ — не повторяй ни себя, ни других.
4. 60–180 слов, живо, как в настоящем разговоре.
RULES;
            } else {
                $intentLine = ($cycle > 0 ? "Идёт круг {$cycle}: говорят только те, кто поднял руку. " : '')
                    . ($intent !== '' ? "Ты поднял руку, заявив намерение: «{$intent}»." : 'Тебе передали слово.');
                $rules = <<<RULES
1. Реагируй на ПОСЛЕДНИЕ выступления: обращайся к говорившим по имени — переубеждай, спорь, уточняй или поддерживай.
2. Добавляй только НОВОЕ — не повторяй ни себя, ни других.
3. Реплика короче обычной: 60–160 слов, как в настоящем живом споре.
4. Если ты понял, что сказать по существу уже нечего, ответь ровно одним словом {$passMarker} и больше ничего.
RULES;
            }
            $userContent = <<<USER
ИСХОДНЫЙ ВОПРОС АВТОРА:
«{$question}»

СТЕНОГРАММА ЖИВОЙ ДИСКУССИИ ЗА СТОЛОМ:
{$transcriptText}

СЕЙЧАС ЖИВАЯ ДИСКУССИЯ — ТВОЯ РЕПЛИКА.
{$intentLine}
Правила:
{$rules}
USER;
        } else {
            $transcriptText = $this->formatHistoryForSeat($history, (string) ($seat['seat_id'] ?? ''), $personaName);
            $userContent = <<<USER
ИСХОДНЫЙ ВОПРОС АВТОРА:
«{$question}»

СТЕНОГРАММА ТОГО, ЧТО УЖЕ СКАЗАНО ЗА СТОЛОМ:
{$transcriptText}

СЕЙЧАС РАУНД {$roundNumber} — ВЕРДИКТ ПОСЛЕ ВЫСТУПЛЕНИЙ ОППОНЕНТОВ:
Ты внимательно выслушал все мнения остальных участников стола (и возможные реплики автора вопроса).
Твоя задача:
1. Прямо обратись по имени к 1–2 участникам стола: разбей их слабые/наивные аргументы ИЛИ усиль дельную мысль, которую ты заметил у оппонента.
2. Скажи, изменилась ли твоя позиция с учётом чужих аргументов, и вынеси свой обновлённый, чёткий вердикт — что автору делать прямо сейчас.
Не пересказывай чужие слова целиком — руби сразу в суть спора!
USER;
        }

        $reasoningEffort = ProxyClientService::sanitizeReasoningEffort($seat['reasoning_effort'] ?? ($payload['reasoning_effort'] ?? ''));

        $result = $this->proxyClient->chatWithWebSearch(
            $model,
            [
                ['role' => 'system', 'content' => $systemInstructions],
                ['role' => 'user', 'content' => $userContent],
            ],
            $enableWebSearch,
            $phase === 'summary' ? 0.6 : 0.78,
            $enableWebSearch ? 3 : 0,
            $reasoningEffort
        );

        $content = $result['content'];
        $passed = $phase === 'discussion' && !(bool) ($payload['must_speak'] ?? false) && $this->isPassReply($content);

        return [
            'seat_id' => $seatId,
            'persona_name' => $personaName,
            'phase' => $phase,
            'round' => $roundNumber,
            'context_mode' => $contextMode,
            'model' => $result['model'],
            'reasoning_effort' => $reasoningEffort,
            'content' => $passed ? '' : $content,
            'reasoning' => $result['reasoning'],
            'passed' => $passed,
            'searches' => $result['searches'],
            'usage' => $result['usage'],
        ];
    }

    /**
     * User prompt for phase "reply": the author speaks to one seat directly.
     *
     * @param list<array<string, mixed>> $history full session history (private entries are filtered here)
     */
    private function buildReplyPrompt(
        string $question,
        array $history,
        string $seatId,
        string $personaName,
        string $contextMode,
        string $authorMessage,
        string $quote,
        string $quoteAuthor,
    ): string {
        $transcript = $this->formatHistoryForSeat(
            $history,
            $seatId,
            $personaName,
            $contextMode === 'private_own' ? 'own' : 'table'
        );
        if ($transcript === '') {
            $transcript = '(пока ничего)';
        }

        [$contextTitle, $where, $rule] = match ($contextMode) {
            'private_full' => [
                'СТЕНОГРАММА ВСЕГО СТОЛА И ВАШЕЙ ЛИЧНОЙ БЕСЕДЫ',
                'В ЛИЧНОЙ БЕСЕДЕ ОДИН НА ОДИН',
                'Это личная беседа: остальные участники стола её НЕ слышат. Ты знаешь всё, что звучало за столом, и можешь быть откровеннее, чем при всех.',
            ],
            'private_own' => [
                'ТВОИ СОБСТВЕННЫЕ ВЫСТУПЛЕНИЯ ЗА СТОЛОМ И ВАША ЛИЧНАЯ БЕСЕДА',
                'В ЛИЧНОЙ БЕСЕДЕ ОДИН НА ОДИН',
                'Это личная беседа: остальные участники её НЕ слышат. Чужие выступления тебе здесь не показаны — опирайся на свою позицию и на то, что говорит автор. Не выдумывай, что сказали другие.',
            ],
            default => [
                'СТЕНОГРАММА ВСЕГО СТОЛА',
                'ПУБЛИЧНО, ПРИ ВСЁМ СТОЛЕ',
                'Ты отвечаешь при всех: остальные участники слышат твой ответ и потом смогут на него отреагировать. Можешь обращаться к ним по имени.',
            ],
        };

        $quoteBlock = '';
        $author = $this->authorTag();
        $addressee = $this->authorName !== '' ? $this->authorName : 'автору';
        if ($quote !== '') {
            $who = $quoteAuthor !== '' ? $quoteAuthor : 'одного из участников';
            $quoteBlock = "{$author} цитирует слова ({$who}):\n> ❝{$quote}❞\n\n";
        }
        $authorUpper = mb_strtoupper($author);

        return <<<USER
ИСХОДНЫЙ ВОПРОС АВТОРА:
«{$question}»

{$contextTitle}:
{$transcript}

СЕЙЧАС {$authorUpper} ОБРАЩАЕТСЯ ЛИЧНО К ТЕБЕ — {$where}.
{$quoteBlock}Его слова:
«{$authorMessage}»

Правила ответа:
1. Отвечай прямо ({$addressee}), по существу его слов{$this->quoteRuleSuffix($quote)}, в своей манере речи.
2. {$rule}
3. Не повторяй целиком свои прошлые выступления — развивай мысль, уточняй, спорь с автором, если он неправ.
4. 60–200 слов, живо, как в настоящем разговоре.
USER;
    }

    private function quoteRuleSuffix(string $quote): string
    {
        return $quote !== '' ? ' и цитаты, на которую он ссылается' : '';
    }

    /**
     * Asks one seat whether it wants the floor in the live discussion.
     * Cheap call: no web search, strict JSON, defaults to "wait" on any parse failure.
     *
     * @param array<string, mixed> $payload
     * @return array{seat_id: string, persona_name: string, action: string, urgency: int, intent: string, model: string}
     */
    public function bidForFloor(array $payload): array
    {
        $question = trim((string) ($payload['question'] ?? ''));
        if ($question === '') {
            throw new \InvalidArgumentException('Question is required');
        }

        $seat = is_array($payload['seat'] ?? null) ? $payload['seat'] : [];
        $model = trim((string) ($seat['model'] ?? ''));
        if ($model === '') {
            throw new \InvalidArgumentException('Model is required for seat');
        }

        $history = is_array($payload['history'] ?? null) ? $payload['history'] : [];
        $this->authorName = trim((string) ($payload['author_name'] ?? ''));
        $bidEffort = self::capBidEffort(ProxyClientService::sanitizeReasoningEffort($seat['reasoning_effort'] ?? ''));

        $result = $this->proxyClient->chatWithWebSearch(
            $model,
            $this->buildBidMessages($question, $seat, $history),
            false,
            0.4,
            0,
            $bidEffort
        );

        $bid = $this->parseBid($result['content']);
        $persona = is_array($seat['persona'] ?? null) ? $seat['persona'] : [];

        return [
            'seat_id' => (string) ($seat['seat_id'] ?? ''),
            'persona_name' => trim((string) ($persona['name'] ?? 'Участник')),
            'action' => $bid['action'],
            'urgency' => $bid['urgency'],
            'intent' => $bid['intent'],
            'reasoning' => $result['reasoning'],
            'model' => $result['model'],
        ];
    }

    /**
     * Bids of several seats at once (one parallel batch of cheap calls) — used by the server engine.
     * A seat whose model failed keeps listening ("wait") and the reason is kept in `error`.
     *
     * @param list<array<string, mixed>> $seats
     * @param list<array<string, mixed>> $history
     * @return list<array{seat_id: string, persona_name: string, action: string, urgency: int, intent: string, reasoning: string, model: string, error: string}>
     */
    public function bidMany(string $question, array $seats, array $history, string $authorName = '', int $nextCycle = 0, int $maxCycles = 0): array
    {
        $this->authorName = trim($authorName);
        $requests = [];
        foreach ($seats as $seat) {
            $requests[] = [
                'model' => trim((string) ($seat['model'] ?? '')),
                'messages' => $this->buildBidMessages($question, $seat, $history, $nextCycle, $maxCycles),
                'temperature' => 0.4,
                'reasoning_effort' => self::capBidEffort(ProxyClientService::sanitizeReasoningEffort($seat['reasoning_effort'] ?? '')),
            ];
        }

        $raw = $this->proxyClient->chatMany($requests, 90);

        $bids = [];
        foreach ($seats as $i => $seat) {
            $persona = is_array($seat['persona'] ?? null) ? $seat['persona'] : [];
            $res = $raw[$i] ?? ['ok' => false, 'content' => '', 'reasoning' => '', 'model' => '', 'error' => 'no response'];
            $bid = $res['ok'] ? $this->parseBid($res['content']) : ['action' => 'wait', 'urgency' => 1, 'intent' => ''];
            $bids[] = [
                'seat_id' => (string) ($seat['seat_id'] ?? ''),
                'persona_name' => trim((string) ($persona['name'] ?? 'Участник')),
                'action' => $bid['action'],
                'urgency' => $bid['urgency'],
                'intent' => $bid['intent'],
                'reasoning' => $res['reasoning'] ?? '',
                'model' => $res['model'],
                'error' => $res['ok'] ? '' : mb_substr(explode("\n", $res['error'])[0], 0, 140),
            ];
        }

        return $bids;
    }

    private static function capBidEffort(string $effort): string
    {
        return in_array($effort, ['medium', 'high', 'xhigh', 'max'], true) ? 'low' : $effort;
    }

    /**
     * @param array<string, mixed> $seat
     * @param list<array<string, mixed>> $history
     * @return list<array{role: string, content: string}>
     */
    private function buildBidMessages(string $question, array $seat, array $history, int $nextCycle = 0, int $maxCycles = 0): array
    {
        $persona = is_array($seat['persona'] ?? null) ? $seat['persona'] : [];
        $seatId = (string) ($seat['seat_id'] ?? '');
        $personaName = trim((string) ($persona['name'] ?? 'Участник'));
        $personaEra = trim((string) ($persona['era'] ?? ''));
        $personaPrompt = trim((string) ($persona['persona_prompt'] ?? ''));
        $transcriptText = $this->formatHistoryForSeat($history, $seatId, $personaName);
        $cycleLine = $nextCycle > 0
            ? "Круг обсуждения закончен. Решается, будет ли круг {$nextCycle}" . ($maxCycles > 0 ? " из {$maxCycles}" : '') . ': в нём говорят только те, кто поднял руку.'
            : 'Решается, кто возьмёт слово в следующем круге обсуждения: говорят только те, кто поднял руку.';

        $systemPrompt = <<<SYS
{$personaPrompt}

Ты — {$personaName} ({$personaEra}) за круглым столом совещания «Oracul».
{$cycleLine}
Ты НЕ произносишь речь, а только решаешь: поднять руку или промолчать.
Отвечай СТРОГО одним JSON-объектом без пояснений и без Markdown:
{"action": "raise_hand" | "pass", "urgency": 1-10, "intent": "одно короткое предложение на русском"}
- raise_hand — ты хочешь кого-то переубедить, возразить, уточнить или добавить НОВЫЙ аргумент к прозвучавшему; intent = что именно и кому хочешь сказать.
- pass — ты молчишь: по существу добавить нечего или спор тебя уже устраивает; intent = почему.
- urgency — насколько срочно тебе нужно слово (10 — тебя прямо задели, с тобой не согласились или звучит опасная ошибка).
Посмотри, что сказали ПОСЛЕ твоего последнего выступления: если там есть то, с чем ты не согласен, что тебя задело, или кто-то упустил важное — подними руку и ответь ему.
Молчи, только если по существу добавить действительно нечего. Не поднимай руку ради повтора уже сказанного (своего или чужого).
SYS;

        $userPrompt = "ИСХОДНЫЙ ВОПРОС АВТОРА:\n«{$question}»\n\nСТЕНОГРАММА:\n{$transcriptText}\n\nТвой JSON:";

        return [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => $userPrompt],
        ];
    }

    /**
     * @return array{action: string, urgency: int, intent: string}
     */
    private function parseBid(string $raw): array
    {
        $fallback = ['action' => 'wait', 'urgency' => 1, 'intent' => ''];

        if (!preg_match('/\{[\s\S]*\}/u', $raw, $m)) {
            return $fallback;
        }

        $decoded = json_decode($m[0], true);
        if (!is_array($decoded)) {
            return $fallback;
        }

        $action = strtolower(trim((string) ($decoded['action'] ?? 'wait')));
        if (!in_array($action, ['raise_hand', 'wait', 'pass'], true)) {
            $action = 'wait';
        }

        $urgency = max(1, min(10, (int) ($decoded['urgency'] ?? 1)));
        $intent = trim((string) ($decoded['intent'] ?? ''));
        if (mb_strlen($intent) > 220) {
            $intent = mb_substr($intent, 0, 220) . '…';
        }

        return ['action' => $action, 'urgency' => $urgency, 'intent' => $intent];
    }

    private function isPassReply(string $content): bool
    {
        $clean = trim(str_replace(['*', '`', '.', '!'], '', $content));
        if ($clean === '') {
            return true;
        }
        return mb_strtoupper($clean) === self::PASS_MARKER
            || (mb_strlen($clean) < 40 && str_contains(mb_strtoupper($clean), self::PASS_MARKER));
    }

    /**
     * Produces a final structured council synthesis / action plan across all seats & rounds.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function synthesizeCouncil(array $payload): array
    {
        $this->authorName = trim((string) ($payload['author_name'] ?? ''));
        $question = trim((string) ($payload['question'] ?? ''));
        $history = is_array($payload['history'] ?? null) ? $payload['history'] : [];
        $model = trim((string) ($payload['model'] ?? ''));

        if ($question === '' || count($history) === 0) {
            throw new \InvalidArgumentException('Question and discussion history are required for synthesis');
        }

        if ($model === '') {
            throw new \InvalidArgumentException('Model is required for synthesis');
        }

        $transcript = $this->formatHistoryForSeat($history, '', '');

        $systemPrompt = <<<'SYS'
Ты — Оракул-Модератор Совета Личностей.
Перед тобой полная стенограмма совещания выдающихся умов по вопросу пользователя (включая их первичные мнения и повторные вердикты после спора друг с другом).
Сделай мощную, практичную выжимку на русском языке без воды:
1. **Главный раскол за столом** — в чём именно столкнулись подходы участников (коротко, кто за какую стратегию).
2. **Что изменилось после спора** — какие иллюзии разбили во втором круге и в чём сошлись даже оппоненты.
3. **Концентрат действий (План 1-2-3)** — конкретное практическое решение для автора вопроса, объединяющее сильнейшие ходы стола.

Оформляй ответ в Markdown: подзаголовки `###` для трёх разделов, **жирные** ключевые тезисы, короткие списки. Без таблиц и кода.
SYS;

        $userPrompt = "ВОПРОС АВТОРА:\n«{$question}»\n\nПОЛНАЯ СТЕНОГРАММА СОВЕТА:\n{$transcript}";
        $reasoningEffort = ProxyClientService::sanitizeReasoningEffort($payload['reasoning_effort'] ?? '');

        $result = $this->proxyClient->chatWithWebSearch(
            $model,
            [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userPrompt],
            ],
            false,
            0.5,
            0,
            $reasoningEffort
        );

        return [
            'model' => $result['model'],
            'reasoning_effort' => $reasoningEffort,
            'content' => $result['content'],
            'reasoning' => $result['reasoning'],
            'usage' => $result['usage'],
        ];
    }

    /**
     * Builds the transcript one seat is allowed to see.
     *
     * Privacy (enforced here so every client is safe):
     * - private entries are visible only inside their own thread (`thread_seat_id` === current seat);
     *   with an empty seat id (Oracle synthesis) no private entry is ever shown;
     * - mode "own" (one-on-one): only the seat's own speeches, the author's messages addressed
     *   to it and its private thread; other seats and the Oracle are hidden.
     *
     * @param list<array<string, mixed>> $history
     * @param 'table'|'own' $mode
     */
    private function formatHistoryForSeat(
        array $history,
        string $currentSeatId,
        string $currentPersonaName,
        string $mode = 'table',
    ): string {
        $blocks = [];
        foreach ($history as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $role = (string) ($entry['role'] ?? 'seat');
            $content = trim((string) ($entry['content'] ?? ''));
            if ($content === '' || $role === 'event') {
                continue;
            }

            $isPrivate = ($entry['visibility'] ?? 'public') === 'private';
            $threadSeatId = (string) ($entry['thread_seat_id'] ?? '');
            if ($isPrivate && ($currentSeatId === '' || $threadSeatId !== $currentSeatId)) {
                continue;
            }

            $entrySeatId = (string) ($entry['seat_id'] ?? '');
            $speaker = trim((string) ($entry['persona_name'] ?? 'Участник'));
            $isOwn = ($currentSeatId !== '' && $entrySeatId === $currentSeatId)
                || ($currentPersonaName !== '' && $role === 'seat' && $speaker === $currentPersonaName);
            $addressedSeatId = (string) ($entry['addressed_seat_id'] ?? '');

            if ($mode === 'own' && !$isPrivate) {
                $addressedToMe = $role === 'user' && $addressedSeatId !== '' && $addressedSeatId === $currentSeatId;
                if (!$isOwn && !$addressedToMe) {
                    continue;
                }
            }

            $quoteLine = $this->formatQuoteLine($entry);
            $sharedTag = ($entry['shared_from_id'] ?? '') !== '' ? ' · вынесено автором из личной беседы' : '';

            if ($role === 'user') {
                $addressedName = trim((string) ($entry['addressed_name'] ?? ''));
                $author = $this->authorTag();
                if ($isPrivate) {
                    $label = "🔒 [{$author} — лично тебе, остальные за столом этого НЕ слышали]";
                } elseif ($addressedName !== '') {
                    $label = "🗣 [{$author} → {$addressedName}, при всём столе{$sharedTag}]";
                } else {
                    $label = "🗣 [{$author} — реплика в стол{$sharedTag}]";
                }
                $blocks[] = "{$label}:\n{$quoteLine}{$content}";
                continue;
            }

            if ($role === 'oracle') {
                $blocks[] = "👁 [Промежуточный итог Оракула]:\n{$content}";
                continue;
            }

            $entryPhase = (string) ($entry['phase'] ?? '');
            $entryCycle = (int) ($entry['cycle'] ?? 0);
            $phaseLabel = match ($entryPhase) {
                'initial' => 'Первичное мнение',
                'discussion' => $entryCycle > 0 ? 'Реплика в дискуссии · круг ' . $entryCycle : 'Реплика в дискуссии',
                'summary' => 'Личный итог',
                'reply' => $isPrivate ? 'личный ответ автору, остальные НЕ слышали' : 'Ответ автору при всём столе',
                default => 'Вердикт · Раунд ' . ((int) ($entry['round'] ?? 2)),
            };

            $selfTag = $isOwn ? ' (ЭТО ТВОЁ ПРЕДЫДУЩЕЕ ВЫСТУПЛЕНИЕ)' : '';
            $icon = $isPrivate ? '🔒' : '👤';

            $blocks[] = "{$icon} [{$speaker} — {$phaseLabel}{$sharedTag}{$selfTag}]:\n{$content}";
        }

        return implode("\n\n---\n\n", $blocks);
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function formatQuoteLine(array $entry): string
    {
        $quote = trim((string) ($entry['quote'] ?? ''));
        if ($quote === '') {
            return '';
        }
        if (mb_strlen($quote) > 600) {
            $quote = mb_substr($quote, 0, 600) . '…';
        }
        $author = trim((string) ($entry['quote_author'] ?? ''));
        $who = $author !== '' ? " ({$author})" : '';

        return "> ❝{$quote}❞{$who}\n";
    }
}
