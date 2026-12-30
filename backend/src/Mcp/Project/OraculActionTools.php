<?php

declare(strict_types=1);

namespace App\Mcp\Project;

use App\Engine\Messages;
use App\Engine\RoomService;
use App\Mcp\McpToolset;
use App\Repository\RoomRepository;
use App\Repository\UserRepository;
use App\Service\AuthService;
use App\Service\Billing\BillingService;
use App\Service\Billing\UsageMeter;
use App\Service\Keys\KeyRing;
use App\Service\PersonaService;
use App\Service\ProxyClientService;
use App\Support\Env;

/**
 * Full-control MCP toolset for Oracul: browse models/voices/presets, generate custom guests, launch councils
 * with per-seat model & reasoning_effort, edit seats live while idle, inspect full internal reasoning traces,
 * and generate/retrieve ElevenLabs voiceover clips.
 */
final class OraculActionTools implements McpToolset
{
    private const MARK = '🤖 MCP: ';
    private const MAX_QUESTION_CHARS = 8_000;
    private const MAX_MESSAGE_CHARS = 6_000;

    public function __construct(
        private readonly RoomRepository $rooms,
        private readonly RoomService $roomService,
        private readonly PersonaService $personas,
        private readonly ProxyClientService $proxy,
        private readonly BillingService $billing,
        private readonly UsageMeter $meter,
        private readonly KeyRing $keys,
    ) {}

    public function instructions(): string
    {
        return <<<'TXT'
            PROJECT: Oracul — self-hosted AI Roundtable / Council Simulator.
            2–8 historical thinkers, founders, strategists or custom-researched guests sit around a round table.
            Each seat has its own LLM model (providerId::model from catalog_get), its own reasoning_effort (none | minimal | low | medium | high | xhigh | max; empty = model default), optional live web search, and an ElevenLabs voice.

            COUNCIL LIFECYCLE & TIMING:
            1. Call catalog_get first to list available models (configured in «Провайдеры» or LLM_BASE_URL), spheres, voices, and preset personas (filter with search or category; set include_prompts=true to inspect persona_prompt).
            2. Seats can be chosen from presets (by preset id or name), researched live via persona_generate (or auto_generate=true inside council_create), or defined inline with custom name + persona_prompt.
            3. council_create starts Stage 1 (independent blind views from all seats in parallel) followed automatically by multi-cycle live debate (seats raise hands with urgency 1–10 and intent, or pass). Defaults for MCP rooms: telegram=true (active when ORACUL_AUTH_MODE=telegram), voice_mode="off" (can be set to "all" or "conclusions" at creation or anytime later).
            4. Deliberation runs asynchronously on the server (30 s to 3–4 min depending on models and reasoning_effort). Poll council_read with room + after_message_id (every 10–15 s while status === "running"). council_read returns every speech, internal model reasoning traces (include_reasoning=true by default), hand-raise bids/thoughts, web search queries/sources, private 1-on-1 threads, costs, and voice/Telegram delivery status.
            5. When status === "idle", you can:
               - council_seats_update: change any seat's model, reasoning_effort, voice_id, or persona_prompt, replace a guest, or add/remove seats before the next round;
               - council_action: send a remark to the whole table (action="message"), talk to one seat publicly or privately 1-on-1 (action="reply", mode="public"|"private_full"|"private_own"), share a private answer to the table (action="share"), trigger another debate round (action="continue"), request personal summaries from every seat (action="summaries"), request the Oracle moderator's final synthesis/action plan (action="synthesis", with optional oracle_model & oracle_reasoning_effort), stop a running stage (action="stop"), or change room settings (action="settings", e.g. voice_mode="all");
               - council_voice: enable/generate ElevenLabs voiceover for existing or all speeches (delivering OGG voice messages to Telegram if configured, and optionally returning base64 MP3 audio directly over MCP).
            TXT;
    }

    public function tools(): array
    {
        $readOnly = ['readOnlyHint' => true, 'openWorldHint' => false];
        $mutating = ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false];
        $effortEnum = ['', ...ProxyClientService::REASONING_EFFORTS];

        $seatInputSchema = [
            'type' => 'object',
            'description' => 'One seat configuration. Identify the person by preset (id or name substring) OR pass a custom persona (name + persona_prompt, or name + auto_generate=true).',
            'properties' => [
                'seat_id' => ['type' => 'string', 'description' => 'Optional stable seat id (e.g. seat_1); keep existing seat_id in council_seats_update to modify a seat in place'],
                'preset' => ['type' => 'string', 'description' => 'Preset persona id (e.g. steve_jobs, machiavelli) or part of the name'],
                'name' => ['type' => 'string', 'description' => 'Custom guest name (used when preset is omitted, or to override display name)'],
                'auto_generate' => ['type' => 'boolean', 'description' => 'If true and preset is not found, research this person via web search + LLM and generate a full persona card'],
                'era' => ['type' => 'string', 'description' => 'Optional era / role subtitle (max 300 chars)'],
                'tagline' => ['type' => 'string', 'description' => 'Optional 1-sentence worldview lens'],
                'persona_prompt' => ['type' => 'string', 'description' => 'Custom or overridden Russian system prompt for this character (up to 12000 chars)'],
                'gender' => ['type' => 'string', 'enum' => ['male', 'female']],
                'voice_id' => ['type' => 'string', 'description' => 'Optional ElevenLabs voice id or voice name from catalog_get (e.g. Brian, Alice)'],
                'color' => ['type' => 'string', 'description' => 'Optional hex color (#f59e0b)'],
                'initials' => ['type' => 'string', 'description' => 'Optional 2-letter badge'],
                'model' => ['type' => 'string', 'description' => 'Model id from catalog_get (providerId::model). Diversified across configured models if omitted.'],
                'reasoning_effort' => [
                    'type' => 'string',
                    'enum' => $effortEnum,
                    'description' => 'Reasoning / thinking depth for this seat: none, minimal, low, medium, high, xhigh, max, or "" (model default).',
                ],
            ],
            'additionalProperties' => false,
        ];

        $settingsSchema = [
            'type' => 'object',
            'properties' => [
                'telegram' => ['type' => 'boolean', 'description' => 'Mirror public speeches (and voice clips) to a Telegram topic when Telegram auth mode is enabled'],
                'voice_mode' => ['type' => 'string', 'enum' => ['off', 'all', 'conclusions'], 'description' => 'Voiceover mode: off (default for MCP), all (every public speech voiced), conclusions (summaries & Oracle verdict voiced)'],
                'web_search' => ['type' => 'boolean', 'description' => 'Allow seats to run live web_search tool calls (default true)'],
                'max_cycles' => ['type' => 'integer', 'minimum' => 0, 'maximum' => RoomService::MAX_CYCLES, 'description' => 'Max discussion cycles per round (0 = auto 4, max 6)'],
                'oracle_model' => ['type' => 'string', 'description' => 'Model id from catalog_get for the Oracle moderator final synthesis'],
                'oracle_reasoning_effort' => ['type' => 'string', 'enum' => $effortEnum, 'description' => 'Reasoning effort for the Oracle moderator final synthesis'],
            ],
            'additionalProperties' => false,
        ];

        return [
            [
                'name' => 'catalog_get',
                'description' => 'Get configured LLM models, reasoning_effort levels, question spheres, ElevenLabs voices, and curated persona presets.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'search' => ['type' => 'string', 'description' => 'Optional substring filter for persona presets (matches id, name, era, category, tagline)'],
                        'category' => ['type' => 'string', 'description' => 'Optional exact or substring category filter'],
                        'sphere' => ['type' => 'string', 'description' => 'Optional sphere id to filter presets belonging to that sphere'],
                        'include_prompts' => ['type' => 'boolean', 'default' => false, 'description' => 'Include full persona_prompt text for matching presets'],
                    ],
                    'additionalProperties' => false,
                ],
                'annotations' => $readOnly,
            ],
            [
                'name' => 'persona_generate',
                'description' => 'Research any real, historical, or fictional person and generate a complete Oracul persona card (name, era, gender, voice_id, tagline, persona_prompt) ready to pass into council_create or council_seats_update.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200, 'description' => 'Name and optional context of the person/character to research'],
                        'helper_model' => ['type' => 'string', 'description' => 'Model id from catalog_get used to synthesize the profile (defaults to first configured model)'],
                    ],
                    'required' => ['name'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => true],
            ],
            [
                'name' => 'council_list',
                'description' => 'List recent council rooms with question, seated personas, models, reasoning_effort, status (running/idle), round, speech count, and timestamps.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25],
                        'status' => ['type' => 'string', 'enum' => ['all', 'running', 'idle'], 'default' => 'all'],
                    ],
                    'additionalProperties' => false,
                ],
                'annotations' => $readOnly,
            ],
            [
                'name' => 'council_create',
                'description' => 'Assemble and launch a new council room (2–8 seats). Each seat can specify any preset or custom persona, model, reasoning_effort, and voice. Defaults: telegram=true, voice_mode="off", web_search=true.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'question' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_QUESTION_CHARS, 'description' => 'The question, dilemma, or architecture/product problem put on the table'],
                        'seats' => [
                            'type' => 'array',
                            'minItems' => 2,
                            'maxItems' => RoomService::MAX_SEATS,
                            'items' => $seatInputSchema,
                            'description' => 'Explicit 2–8 seats. Optional if sphere is provided to auto-draw seats.',
                        ],
                        'sphere' => ['type' => 'string', 'description' => 'Optional sphere id (from catalog_get) used to draw random presets when seats is omitted or has fewer than 2 entries'],
                        'seat_count' => ['type' => 'integer', 'minimum' => 2, 'maximum' => RoomService::MAX_SEATS, 'default' => 4, 'description' => 'How many seats to draw when using sphere'],
                        'default_reasoning_effort' => ['type' => 'string', 'enum' => $effortEnum, 'description' => 'Fallback reasoning_effort applied to seats that do not specify their own'],
                        'settings' => $settingsSchema,
                    ],
                    'required' => ['question'],
                    'additionalProperties' => false,
                ],
                'annotations' => $mutating,
            ],
            [
                'name' => 'council_read',
                'description' => 'Read a council room: live state (status, phase_label, per-seat statuses, current hand-raise queue), full seats configuration (with models, reasoning_effort, assigned voices), messages, internal model reasoning traces (reasoning), hand-raise bid thoughts, web search traces, voice/Telegram delivery statuses, and USD costs.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'room' => ['type' => 'string', 'minLength' => 1, 'description' => 'Room uid (e.g. r_...)'],
                        'after_message_id' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Return only messages with db_id > after_message_id (for incremental polling)'],
                        'since_version' => ['type' => 'integer', 'minimum' => 0, 'description' => 'If equal to room.version, returns changed=false without repeating messages'],
                        'include_reasoning' => ['type' => 'boolean', 'default' => true, 'description' => 'Include internal reasoning_content / thinking traces of each seat and bid'],
                        'include_events' => ['type' => 'boolean', 'default' => true, 'description' => 'Include cycle/hand-raise event messages (which carry full bid arrays)'],
                        'include_private' => ['type' => 'boolean', 'default' => true, 'description' => 'Include private 1-on-1 messages between author and individual seats'],
                        'include_prompts' => ['type' => 'boolean', 'default' => false, 'description' => 'Include full persona_prompt on every seat in the room header'],
                    ],
                    'required' => ['room'],
                    'additionalProperties' => false,
                ],
                'annotations' => $readOnly,
            ],
            [
                'name' => 'council_seats_update',
                'description' => 'Modify the table of an existing idle council room before the next round/reply/synthesis: change any seat\'s model, reasoning_effort, voice_id, or persona_prompt, replace a persona, or add/remove seats (2–8 total).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'room' => ['type' => 'string', 'minLength' => 1, 'description' => 'Room uid'],
                        'patches' => [
                            'type' => 'array',
                            'description' => 'Targeted updates to existing seats (matched by seat_id or target_name) without resending the whole table',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'seat_id' => ['type' => 'string', 'description' => 'Existing seat_id from council_read'],
                                    'target_name' => ['type' => 'string', 'description' => 'Substring of existing seat persona name if seat_id is omitted'],
                                    'model' => ['type' => 'string', 'description' => 'New model id'],
                                    'reasoning_effort' => ['type' => 'string', 'enum' => $effortEnum, 'description' => 'New reasoning effort ("" clears custom effort back to model default)'],
                                    'preset' => ['type' => 'string', 'description' => 'Replace seat persona with another preset id/name'],
                                    'name' => ['type' => 'string', 'description' => 'Override persona name (or research new guest if auto_generate=true)'],
                                    'auto_generate' => ['type' => 'boolean'],
                                    'era' => ['type' => 'string'],
                                    'tagline' => ['type' => 'string'],
                                    'persona_prompt' => ['type' => 'string'],
                                    'voice_id' => ['type' => 'string'],
                                    'remove' => ['type' => 'boolean', 'description' => 'Remove this seat from the table'],
                                ],
                                'additionalProperties' => false,
                            ],
                        ],
                        'add_seats' => [
                            'type' => 'array',
                            'description' => 'Additional seats to append to the table (up to 8 total)',
                            'items' => $seatInputSchema,
                        ],
                        'replace_seats' => [
                            'type' => 'array',
                            'minItems' => 2,
                            'maxItems' => RoomService::MAX_SEATS,
                            'description' => 'Full replacement of all seats at the table (alternative to patches/add_seats)',
                            'items' => $seatInputSchema,
                        ],
                    ],
                    'required' => ['room'],
                    'additionalProperties' => false,
                ],
                'annotations' => $mutating,
            ],
            [
                'name' => 'council_action',
                'description' => 'Control an existing council room: post an author message to the whole table (message), address one seat publicly or privately 1-on-1 (reply), share a private message to the public table (share), run another free debate round (continue), ask every seat for a personal summary (summaries), run the Oracle moderator final synthesis (synthesis), pause/stop a running stage (stop), or change room settings such as voice_mode/telegram/max_cycles (settings).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'room' => ['type' => 'string', 'minLength' => 1, 'description' => 'Room uid'],
                        'action' => [
                            'type' => 'string',
                            'enum' => ['message', 'reply', 'share', 'continue', 'summaries', 'synthesis', 'stop', 'settings'],
                        ],
                        'text' => ['type' => 'string', 'maxLength' => self::MAX_MESSAGE_CHARS, 'description' => 'Text for action="message" or action="reply"'],
                        'mark_mcp' => ['type' => 'boolean', 'default' => true, 'description' => 'Prefix author text with "🤖 MCP: "'],
                        'seat' => ['type' => 'string', 'description' => 'Target seat_id or persona name substring for action="reply"'],
                        'mode' => ['type' => 'string', 'enum' => ['public', 'private_full', 'private_own'], 'default' => 'public'],
                        'quote' => ['type' => 'string', 'maxLength' => 1200],
                        'quote_author' => ['type' => 'string', 'maxLength' => 200],
                        'reply_to_id' => ['type' => 'string'],
                        'message_id' => ['type' => 'string', 'description' => 'Private message uid to publish for action="share"'],
                        'oracle_model' => ['type' => 'string', 'description' => 'Optional model override for action="synthesis"'],
                        'oracle_reasoning_effort' => ['type' => 'string', 'enum' => $effortEnum, 'description' => 'Optional reasoning_effort override for action="synthesis"'],
                        'settings' => $settingsSchema,
                    ],
                    'required' => ['room', 'action'],
                    'additionalProperties' => false,
                ],
                'annotations' => $mutating,
            ],
            [
                'name' => 'council_voice',
                'description' => 'Control and retrieve audio voiceover for a council room (requires ElevenLabs key in Providers): optionally switch voice_mode ("off"|"all"|"conclusions"), queue ElevenLabs eleven_v4 voice synthesis + Telegram voice delivery for existing speeches, or fetch a ready speech MP3 (base64 + metadata) for a specific message_id.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'room' => ['type' => 'string', 'minLength' => 1, 'description' => 'Room uid'],
                        'voice_mode' => ['type' => 'string', 'enum' => ['off', 'all', 'conclusions']],
                        'queue_existing' => ['type' => 'boolean', 'default' => true],
                        'scope' => ['type' => 'string', 'enum' => ['all', 'conclusions', 'latest'], 'default' => 'all'],
                        'message_ids' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'deliver_telegram' => ['type' => 'boolean', 'default' => true],
                        'download_message_id' => ['type' => 'string', 'description' => 'Optional single message uid: synthesize synchronously if needed and return MP3 audio as base64'],
                    ],
                    'required' => ['room'],
                    'additionalProperties' => false,
                ],
                'annotations' => $mutating,
            ],
        ];
    }

    public function call(string $name, array $args): mixed
    {
        $this->bindOwner();

        return match ($name) {
            'catalog_get' => $this->catalogGet($args),
            'persona_generate' => $this->personaGenerate($args),
            'council_list' => $this->councilList($args),
            'council_create' => $this->councilCreate($args),
            'council_read' => $this->councilRead($args),
            'council_seats_update' => $this->councilSeatsUpdate($args),
            'council_action' => $this->councilAction($args),
            'council_voice' => $this->councilVoice($args),
            default => throw new \InvalidArgumentException("Unknown tool: {$name}"),
        };
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function catalogGet(array $args): array
    {
        $models = $this->proxy->listChatModels();
        $presets = $this->personas->getPresets();
        $spheres = $this->personas->getSpheres();
        $voices = $this->personas->getVoiceCatalog();

        $search = mb_strtolower(trim((string) ($args['search'] ?? '')));
        $category = mb_strtolower(trim((string) ($args['category'] ?? '')));
        $sphereId = trim((string) ($args['sphere'] ?? ''));
        $includePrompts = (bool) ($args['include_prompts'] ?? false);

        $spherePeople = null;
        if ($sphereId !== '') {
            foreach ($spheres as $s) {
                if ($s['id'] === $sphereId) {
                    $spherePeople = array_flip($s['people']);
                    break;
                }
            }
            if ($spherePeople === null) {
                throw new \InvalidArgumentException("Unknown sphere: {$sphereId}");
            }
        }

        $categories = [];
        $filtered = [];
        foreach ($presets as $p) {
            $categories[$p['category']] = ($categories[$p['category']] ?? 0) + 1;
            if ($spherePeople !== null && !isset($spherePeople[$p['id']])) {
                continue;
            }
            if ($category !== '' && !str_contains(mb_strtolower($p['category']), $category)) {
                continue;
            }
            if ($search !== '') {
                $haystack = mb_strtolower($p['id'] . ' ' . $p['name'] . ' ' . $p['era'] . ' ' . $p['category'] . ' ' . $p['tagline']);
                if (!str_contains($haystack, $search)) {
                    continue;
                }
            }
            $item = [
                'id' => $p['id'],
                'name' => $p['name'],
                'era' => $p['era'],
                'category' => $p['category'],
                'gender' => $p['gender'],
                'voice_id' => $p['voice_id'],
                'tagline' => $p['tagline'],
            ];
            if ($includePrompts) {
                $item['persona_prompt'] = $p['persona_prompt'];
            }
            $filtered[] = $item;
        }

        return [
            'models' => $models,
            'reasoning_efforts' => [
                'levels' => ProxyClientService::REASONING_EFFORTS,
                'default' => '',
                'note' => 'Empty string uses the model/provider default. Supported across OpenAI/Codex (low..max), Claude adaptive thinking, Gemini thinkingConfig, DeepSeek/GLM, and OpenRouter.',
            ],
            'spheres' => $spheres,
            'voices' => $voices,
            'categories' => $categories,
            'presets_total' => count($presets),
            'presets_matched' => count($filtered),
            'presets' => $filtered,
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function personaGenerate(array $args): array
    {
        $name = trim((string) ($args['name'] ?? ''));
        if ($name === '') {
            throw new \InvalidArgumentException('Argument "name" is required');
        }
        $helperModel = trim((string) ($args['helper_model'] ?? ''));
        if ($helperModel === '') {
            $helperModel = $this->defaultHelperModel();
        }

        try {
            $persona = $this->personas->buildCustomPersona($name, $helperModel);
        } finally {
            $this->meter->flush();
        }

        return [
            'persona' => $persona,
            'helper_model' => $helperModel,
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function councilList(array $args): array
    {
        $limit = max(1, min(100, (int) ($args['limit'] ?? 25)));
        $statusFilter = (string) ($args['status'] ?? 'all');

        $sql = 'SELECT r.id, r.uid, r.question, r.seats, r.settings, r.state, r.status, r.current_round, r.tg_thread_id, r.version, r.created_at, r.updated_at,
                       (SELECT COUNT(*) FROM oracul_message m WHERE m.room_id = r.id AND m.role IN (\'seat\', \'oracle\')) AS speeches
                FROM oracul_room r
                WHERE r.owner_tg_id = ?';
        $params = [$this->ownerId()];
        if (in_array($statusFilter, ['running', 'idle'], true)) {
            $sql .= ' AND r.status = ?';
            $params[] = $statusFilter;
        }
        $sql .= ' ORDER BY r.updated_at DESC LIMIT ' . $limit;

        $rows = $this->rooms->connection()->fetchAllAssociative($sql, $params);
        $items = [];
        foreach ($rows as $row) {
            $seats = RoomRepository::decode($row['seats']);
            $settings = RoomRepository::decode($row['settings']);
            $state = RoomRepository::decode($row['state']);
            $seatSummary = [];
            foreach ($seats as $s) {
                if (!is_array($s)) {
                    continue;
                }
                $seatSummary[] = [
                    'seat_id' => (string) ($s['seat_id'] ?? ''),
                    'name' => (string) ($s['persona']['name'] ?? ''),
                    'model' => (string) ($s['model'] ?? ''),
                    'reasoning_effort' => trim((string) ($s['reasoning_effort'] ?? '')),
                ];
            }
            $threadId = $row['tg_thread_id'] !== null ? (int) $row['tg_thread_id'] : null;
            $items[] = [
                'room' => (string) $row['uid'],
                'question' => (string) $row['question'],
                'status' => (string) $row['status'],
                'phase' => (string) ($state['phase'] ?? ''),
                'phase_label' => (string) ($state['phase_label'] ?? ''),
                'current_round' => (int) $row['current_round'],
                'speeches' => (int) $row['speeches'],
                'voice_mode' => (string) ($settings['voice_mode'] ?? 'off'),
                'telegram' => (bool) ($settings['telegram'] ?? false),
                'topic_url' => RoomService::topicUrl($threadId),
                'seats' => $seatSummary,
                'version' => (int) $row['version'],
                'created_at_utc' => (string) $row['created_at'],
                'updated_at_utc' => (string) $row['updated_at'],
            ];
        }

        return [
            'count' => count($items),
            'rooms' => $items,
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function councilCreate(array $args): array
    {
        $question = trim((string) ($args['question'] ?? ''));
        if ($question === '') {
            throw new \InvalidArgumentException('Argument "question" is required');
        }

        $defaultEffort = ProxyClientService::sanitizeReasoningEffort($args['default_reasoning_effort'] ?? '');
        $availableModels = $this->diversifiedModelPool();
        $rawSeats = is_array($args['seats'] ?? null) ? $args['seats'] : [];
        $sphereId = trim((string) ($args['sphere'] ?? ''));
        $seatCount = max(2, min(RoomService::MAX_SEATS, (int) ($args['seat_count'] ?? 4)));

        $builtSeats = [];
        try {
            foreach (array_slice($rawSeats, 0, RoomService::MAX_SEATS) as $idx => $spec) {
                if (!is_array($spec)) {
                    continue;
                }
                $fallbackModel = $availableModels[$idx % count($availableModels)];
                $builtSeats[] = $this->resolveSeatSpec($spec, $idx + 1, $fallbackModel, $defaultEffort);
            }

            if (count($builtSeats) < 2) {
                $sphereToUse = $sphereId !== '' ? $sphereId : 'business';
                $needed = max(2, $rawSeats === [] ? $seatCount : 2) - count($builtSeats);
                $takenIds = array_map(static fn(array $s): string => (string) ($s['persona']['id'] ?? ''), $builtSeats);
                $drawn = $this->drawSpherePresets($sphereToUse, $needed, $takenIds);
                foreach ($drawn as $persona) {
                    $idx = count($builtSeats);
                    $seat = [
                        'seat_id' => 'seat_' . ($idx + 1) . '_' . bin2hex(random_bytes(2)),
                        'persona' => $persona,
                        'model' => $availableModels[$idx % count($availableModels)],
                    ];
                    if ($defaultEffort !== '') {
                        $seat['reasoning_effort'] = $defaultEffort;
                    }
                    $builtSeats[] = $seat;
                }
            }
        } finally {
            $this->meter->flush();
        }

        if (count($builtSeats) < 2) {
            throw new \InvalidArgumentException('At least 2 valid seats are required to start a council');
        }

        $inputSettings = is_array($args['settings'] ?? null) ? $args['settings'] : [];
        $settings = array_merge(
            [
                'telegram' => !AuthService::local(),
                'voice_mode' => 'off',
                'web_search' => true,
            ],
            UserRepository::sanitizeSettings($inputSettings)
        );
        if (isset($settings['oracle_model']) && $settings['oracle_model'] !== '' && !$this->proxy->isAllowedModel((string) $settings['oracle_model'])) {
            throw new \InvalidArgumentException('Oracle model "' . $settings['oracle_model'] . '" is not configured in Providers');
        }

        $room = $this->roomService->createRoom($this->ownerId(), $question, $builtSeats, $settings);

        return $this->presentRoom($room, [
            'include_reasoning' => true,
            'include_events' => true,
            'include_private' => true,
            'include_prompts' => false,
        ]);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function councilRead(array $args): array
    {
        $room = $this->ownedRoom((string) ($args['room'] ?? ''));
        $sinceVersion = (int) ($args['since_version'] ?? 0);
        if ($sinceVersion > 0 && $sinceVersion === (int) $room['version']) {
            return [
                'changed' => false,
                'room' => $room['uid'],
                'status' => $room['status'],
                'phase_label' => (string) ($room['state']['phase_label'] ?? ''),
                'version' => (int) $room['version'],
            ];
        }

        return ['changed' => true] + $this->presentRoom($room, [
            'after_message_id' => (int) ($args['after_message_id'] ?? 0),
            'include_reasoning' => (bool) ($args['include_reasoning'] ?? true),
            'include_events' => (bool) ($args['include_events'] ?? true),
            'include_private' => (bool) ($args['include_private'] ?? true),
            'include_prompts' => (bool) ($args['include_prompts'] ?? false),
        ]);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function councilSeatsUpdate(array $args): array
    {
        $room = $this->ownedRoom((string) ($args['room'] ?? ''));
        if ($room['status'] === 'running') {
            throw new \DomainException('Room is currently running — wait until status becomes "idle" or call council_action with action="stop" first');
        }

        $availableModels = $this->diversifiedModelPool();
        $replaceSeats = is_array($args['replace_seats'] ?? null) ? $args['replace_seats'] : null;
        $patches = is_array($args['patches'] ?? null) ? $args['patches'] : [];
        $addSeats = is_array($args['add_seats'] ?? null) ? $args['add_seats'] : [];

        if ($replaceSeats === null && $patches === [] && $addSeats === []) {
            throw new \InvalidArgumentException('Provide at least one of: patches, add_seats, or replace_seats');
        }

        try {
            if ($replaceSeats !== null) {
                $newSeats = [];
                foreach (array_slice($replaceSeats, 0, RoomService::MAX_SEATS) as $idx => $spec) {
                    if (!is_array($spec)) {
                        continue;
                    }
                    $newSeats[] = $this->resolveSeatSpec($spec, $idx + 1, $availableModels[$idx % count($availableModels)], '');
                }
            } else {
                $newSeats = $room['seats'];
                foreach ($patches as $patch) {
                    if (!is_array($patch)) {
                        continue;
                    }
                    $targetIdx = $this->matchSeatIndex($newSeats, (string) ($patch['seat_id'] ?? ''), (string) ($patch['target_name'] ?? ''));
                    if ($targetIdx === null) {
                        $who = (string) (($patch['seat_id'] ?? '') ?: ($patch['target_name'] ?? '?'));
                        throw new \InvalidArgumentException("Seat not found in room: {$who}");
                    }
                    if (!empty($patch['remove'])) {
                        array_splice($newSeats, $targetIdx, 1);
                        continue;
                    }

                    $current = $newSeats[$targetIdx];
                    if (isset($patch['preset']) || !empty($patch['auto_generate'])) {
                        $rebuilt = $this->resolveSeatSpec(
                            [
                                'seat_id' => $current['seat_id'],
                                'preset' => $patch['preset'] ?? null,
                                'name' => $patch['name'] ?? null,
                                'auto_generate' => $patch['auto_generate'] ?? false,
                                'era' => $patch['era'] ?? null,
                                'tagline' => $patch['tagline'] ?? null,
                                'persona_prompt' => $patch['persona_prompt'] ?? null,
                                'voice_id' => $patch['voice_id'] ?? null,
                                'model' => $patch['model'] ?? $current['model'],
                                'reasoning_effort' => array_key_exists('reasoning_effort', $patch)
                                    ? $patch['reasoning_effort']
                                    : ($current['reasoning_effort'] ?? ''),
                            ],
                            $targetIdx + 1,
                            (string) $current['model'],
                            ''
                        );
                        $newSeats[$targetIdx] = $rebuilt;
                        continue;
                    }

                    if (isset($patch['model']) && trim((string) $patch['model']) !== '') {
                        $current['model'] = trim((string) $patch['model']);
                    }
                    if (array_key_exists('reasoning_effort', $patch)) {
                        $eff = ProxyClientService::sanitizeReasoningEffort($patch['reasoning_effort']);
                        if ($eff !== '') {
                            $current['reasoning_effort'] = $eff;
                        } else {
                            unset($current['reasoning_effort']);
                        }
                    }
                    foreach (['name', 'era', 'tagline', 'persona_prompt'] as $pField) {
                        if (isset($patch[$pField]) && is_string($patch[$pField]) && trim($patch[$pField]) !== '') {
                            $current['persona'][$pField] = trim($patch[$pField]);
                        }
                    }
                    if (isset($patch['voice_id']) && is_string($patch['voice_id']) && trim($patch['voice_id']) !== '') {
                        $current['persona']['voice_id'] = $this->resolveVoiceId(trim($patch['voice_id']), (string) ($current['persona']['gender'] ?? 'male'));
                    }
                    $newSeats[$targetIdx] = $current;
                }

                foreach ($addSeats as $spec) {
                    if (!is_array($spec) || count($newSeats) >= RoomService::MAX_SEATS) {
                        continue;
                    }
                    $idx = count($newSeats);
                    $newSeats[] = $this->resolveSeatSpec($spec, $idx + 1, $availableModels[$idx % count($availableModels)], '');
                }
            }
        } finally {
            $this->meter->flush();
        }

        $this->roomService->updateSeats($room, $newSeats);
        $fresh = $this->ownedRoom((string) $room['uid']);

        return $this->presentRoom($fresh, [
            'include_reasoning' => false,
            'include_events' => false,
            'include_private' => false,
            'include_prompts' => true,
        ]);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function councilAction(array $args): array
    {
        $room = $this->ownedRoom((string) ($args['room'] ?? ''));
        $action = (string) ($args['action'] ?? '');
        $markMcp = (bool) ($args['mark_mcp'] ?? true);

        switch ($action) {
            case 'message':
                $text = trim((string) ($args['text'] ?? ''));
                if ($text === '') {
                    throw new \InvalidArgumentException('Argument "text" is required for action="message"');
                }
                if ($markMcp && !str_starts_with($text, self::MARK)) {
                    $text = self::MARK . $text;
                }
                $this->roomService->postUserMessage(
                    $room,
                    $text,
                    trim((string) ($args['quote'] ?? '')),
                    trim((string) ($args['quote_author'] ?? ''))
                );
                break;

            case 'reply':
                $text = trim((string) ($args['text'] ?? ''));
                $seatQuery = trim((string) ($args['seat'] ?? ''));
                if ($text === '' || $seatQuery === '') {
                    throw new \InvalidArgumentException('Arguments "seat" and "text" are required for action="reply"');
                }
                $idx = $this->matchSeatIndex($room['seats'], $seatQuery, $seatQuery);
                if ($idx === null) {
                    throw new \InvalidArgumentException("Seat not found in room: {$seatQuery}");
                }
                $seatId = (string) $room['seats'][$idx]['seat_id'];
                if ($markMcp && !str_starts_with($text, self::MARK)) {
                    $text = self::MARK . $text;
                }
                $mode = (string) ($args['mode'] ?? 'public');
                $this->roomService->sendToSeat(
                    $room,
                    $seatId,
                    $text,
                    $mode,
                    trim((string) ($args['quote'] ?? '')),
                    trim((string) ($args['quote_author'] ?? '')),
                    trim((string) ($args['reply_to_id'] ?? ''))
                );
                break;

            case 'share':
                $msgUid = trim((string) ($args['message_id'] ?? ''));
                if ($msgUid === '') {
                    throw new \InvalidArgumentException('Argument "message_id" is required for action="share"');
                }
                $this->roomService->shareToTable($room, $msgUid);
                break;

            case 'continue':
                $this->roomService->continueDiscussion($room);
                break;

            case 'summaries':
                $this->roomService->startSummaries($room);
                break;

            case 'synthesis':
                $this->roomService->startSynthesis(
                    $room,
                    trim((string) ($args['oracle_model'] ?? '')),
                    trim((string) ($args['oracle_reasoning_effort'] ?? ''))
                );
                break;

            case 'stop':
                $this->roomService->stop($room);
                break;

            case 'settings':
                $patch = is_array($args['settings'] ?? null) ? $args['settings'] : [];
                if ($patch === []) {
                    throw new \InvalidArgumentException('Argument "settings" object is required for action="settings"');
                }
                $this->roomService->updateSettings($room, $patch, false);
                break;

            default:
                throw new \InvalidArgumentException("Unsupported council action: {$action}");
        }

        $fresh = $this->ownedRoom((string) $room['uid']);

        return [
            'action_executed' => $action,
        ] + $this->presentRoom($fresh, [
            'include_reasoning' => true,
            'include_events' => true,
            'include_private' => true,
            'include_prompts' => false,
        ]);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function councilVoice(array $args): array
    {
        $room = $this->ownedRoom((string) ($args['room'] ?? ''));

        if (isset($args['voice_mode']) && in_array($args['voice_mode'], ['off', 'all', 'conclusions'], true)) {
            $this->roomService->updateSettings($room, ['voice_mode' => $args['voice_mode']], false);
            $room = $this->ownedRoom((string) $room['uid']);
        }

        $downloadUid = trim((string) ($args['download_message_id'] ?? ''));
        $queueReport = null;

        if ($downloadUid === '' && (bool) ($args['queue_existing'] ?? true)) {
            $msgIds = is_array($args['message_ids'] ?? null) ? array_map('strval', $args['message_ids']) : [];
            $scope = in_array($args['scope'] ?? '', ['all', 'conclusions', 'latest'], true) ? (string) $args['scope'] : 'all';
            $deliverTg = (bool) ($args['deliver_telegram'] ?? true);
            $queueReport = $this->roomService->voiceMessages($room, $msgIds, $scope, $deliverTg);
            $room = $this->ownedRoom((string) $room['uid']);
        }

        $audioPayload = null;
        if ($downloadUid !== '') {
            $row = $this->rooms->findMessage((int) $room['id'], $downloadUid);
            if ($row === null) {
                throw new \InvalidArgumentException("Message not found in room: {$downloadUid}");
            }
            $msg = $row['payload'];
            if (!in_array($msg['role'] ?? '', ['seat', 'oracle'], true) || trim((string) ($msg['content'] ?? '')) === '') {
                throw new \InvalidArgumentException("Message {$downloadUid} is not a voiceable seat/oracle speech");
            }
            $voiceId = (string) ($msg['voice_id'] ?? '') ?: Messages::DEFAULT_VOICE;
            $this->meter->attachTo((int) $row['db_id']);
            try {
                $mp3Bytes = $this->proxy->synthesizeSpeech((string) $msg['content'], $voiceId, false);
            } finally {
                $this->meter->flush();
            }
            if ($row['voice_status'] !== 'ready') {
                $this->rooms->updateMessage((int) $row['db_id'], ['voice_status' => 'ready'], true);
            }
            if (!AuthService::local() && (bool) ($args['deliver_telegram'] ?? false) && (bool) ($room['settings']['telegram'] ?? false) && $row['tg_voice_message_id'] === null) {
                $this->roomService->voiceMessages($room, [$downloadUid], 'all', true);
            }
            $audioPayload = [
                'message_id' => $downloadUid,
                'persona_name' => (string) ($msg['persona_name'] ?? ''),
                'voice_id' => $voiceId,
                'mime_type' => 'audio/mpeg',
                'bytes' => strlen($mp3Bytes),
                'approx_duration_seconds' => max(1, (int) round(strlen($mp3Bytes) / 16000)),
                'audio_base64' => base64_encode($mp3Bytes),
            ];
            $room = $this->ownedRoom((string) $room['uid']);
        }

        $voiceSummary = [];
        foreach ($this->rooms->listMessages((int) $room['id']) as $r) {
            $m = $r['payload'];
            if (!in_array($m['role'] ?? '', ['seat', 'oracle'], true)) {
                continue;
            }
            $voiceSummary[] = [
                'message_id' => (string) $r['uid'],
                'db_id' => (int) $r['db_id'],
                'speaker' => (string) ($m['persona_name'] ?? ''),
                'phase' => (string) ($m['phase'] ?? ''),
                'round' => (int) ($m['round'] ?? 1),
                'voice_id' => (string) ($m['voice_id'] ?? ''),
                'voice_status' => (string) $r['voice_status'],
                'tg_status' => (string) $r['tg_status'],
                'tg_voice_sent' => $r['tg_voice_message_id'] !== null,
            ];
        }

        return array_filter([
            'room' => $room['uid'],
            'voice_mode' => (string) ($room['settings']['voice_mode'] ?? 'off'),
            'telegram' => (bool) ($room['settings']['telegram'] ?? false),
            'topic_url' => RoomService::topicUrl($room['tg_thread_id']),
            'queued' => $queueReport,
            'speeches_voice_state' => $voiceSummary,
            'downloaded_audio' => $audioPayload,
        ], static fn(mixed $v): bool => $v !== null);
    }

    /**
     * Resolves the account id controlled by MCP:
     * - local auth mode (default self-hosted): user id 1;
     * - Telegram auth mode: ORACUL_MCP_OWNER_ID, or the first ORACUL_ADMIN_TG_IDS, or first numeric ORACUL_ALLOWED_TG_IDS.
     */
    private function ownerId(): int
    {
        if (AuthService::local()) {
            return 1;
        }
        $explicit = Env::int('ORACUL_MCP_OWNER_ID');
        if ($explicit > 0) {
            return $explicit;
        }
        $admins = Env::intList('ORACUL_ADMIN_TG_IDS');
        if ($admins !== []) {
            return $admins[0];
        }
        $allowed = Env::intList('ORACUL_ALLOWED_TG_IDS');
        if ($allowed !== []) {
            return $allowed[0];
        }

        return 1;
    }

    private function bindOwner(): void
    {
        $owner = $this->ownerId();
        $this->meter->begin($owner);
        $this->keys->useFor($owner);
    }

    /**
     * @return array<string, mixed>
     */
    private function ownedRoom(string $uid): array
    {
        $uid = trim($uid);
        if ($uid === '') {
            throw new \InvalidArgumentException('Argument "room" is required');
        }
        $room = $this->rooms->findByUid($uid);
        if ($room === null || (int) $room['owner_tg_id'] !== $this->ownerId()) {
            throw new \InvalidArgumentException("Council room not found: {$uid}");
        }

        return $room;
    }

    private function defaultHelperModel(): string
    {
        $pool = $this->diversifiedModelPool();

        return $pool[0];
    }

    /**
     * @return list<string>
     */
    private function diversifiedModelPool(): array
    {
        $catalog = $this->proxy->listChatModels();
        $ids = [];
        foreach ($catalog as $m) {
            $id = (string) ($m['id'] ?? '');
            if ($id !== '' && $this->proxy->isAllowedModel($id)) {
                $ids[] = $id;
            }
        }
        if ($ids === []) {
            throw new \DomainException('No LLM models configured yet. Open Oracul in your browser → «Провайдеры» and save at least one API key and model list (or configure LLM_BASE_URL + LLM_API_KEY in backend/.env).');
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    private function resolveSeatSpec(array $spec, int $position, string $fallbackModel, string $defaultEffort): array
    {
        $presetQuery = trim((string) ($spec['preset'] ?? ''));
        $customName = trim((string) ($spec['name'] ?? ''));
        $autoGenerate = (bool) ($spec['auto_generate'] ?? false);
        $customPrompt = trim((string) ($spec['persona_prompt'] ?? ''));

        $persona = null;
        if ($presetQuery !== '') {
            $persona = $this->findPreset($presetQuery);
            if ($persona === null && $autoGenerate) {
                $persona = $this->personas->buildCustomPersona($customName !== '' ? $customName : $presetQuery, $this->defaultHelperModel());
            } elseif ($persona === null) {
                throw new \InvalidArgumentException("Preset persona not found: \"{$presetQuery}\" (pass auto_generate=true or custom name + persona_prompt)");
            }
        } elseif ($customName !== '' && $autoGenerate && $customPrompt === '') {
            $persona = $this->personas->buildCustomPersona($customName, $this->defaultHelperModel());
        } elseif ($customName !== '') {
            $matched = $customPrompt === '' ? $this->findPreset($customName) : null;
            if ($matched !== null) {
                $persona = $matched;
            } else {
                $gender = ($spec['gender'] ?? 'male') === 'female' ? 'female' : 'male';
                $persona = [
                    'id' => 'custom_' . substr(md5($customName . microtime(true)), 0, 10),
                    'name' => mb_substr($customName, 0, 120),
                    'era' => mb_substr(trim((string) ($spec['era'] ?? 'Приглашённый участник')), 0, 300),
                    'category' => 'Свои гости',
                    'initials' => $this->buildInitials((string) ($spec['initials'] ?? ''), $customName),
                    'color' => preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($spec['color'] ?? '')) ? (string) $spec['color'] : '#8b5cf6',
                    'gender' => $gender,
                    'voice_id' => $this->resolveVoiceId((string) ($spec['voice_id'] ?? ''), $gender, $customName),
                    'tagline' => mb_substr(trim((string) ($spec['tagline'] ?? '')), 0, 400),
                    'persona_prompt' => $customPrompt !== ''
                        ? mb_substr($customPrompt, 0, 12000)
                        : "Ты — {$customName}. Рассуждай и спорь за круглым столом от первого лица, опираясь на свой реальный опыт, мировоззрение, стиль речи и принципы принятия решений.",
                ];
            }
        } else {
            throw new \InvalidArgumentException("Seat #{$position} must specify either \"preset\" or \"name\"");
        }

        if ($customName !== '') {
            $persona['name'] = mb_substr($customName, 0, 120);
        }
        foreach (['era' => 300, 'tagline' => 400, 'persona_prompt' => 12000] as $field => $maxLen) {
            if (isset($spec[$field]) && is_string($spec[$field]) && trim($spec[$field]) !== '') {
                $persona[$field] = mb_substr(trim($spec[$field]), 0, $maxLen);
            }
        }
        if (isset($spec['gender']) && in_array($spec['gender'], ['male', 'female'], true)) {
            $persona['gender'] = $spec['gender'];
        }
        if (isset($spec['color']) && is_string($spec['color']) && preg_match('/^#[0-9a-fA-F]{6}$/', $spec['color'])) {
            $persona['color'] = $spec['color'];
        }
        if (isset($spec['initials']) && is_string($spec['initials']) && trim($spec['initials']) !== '') {
            $persona['initials'] = mb_strtoupper(mb_substr(trim($spec['initials']), 0, 3));
        }
        if (isset($spec['voice_id']) && is_string($spec['voice_id']) && trim($spec['voice_id']) !== '') {
            $persona['voice_id'] = $this->resolveVoiceId(trim($spec['voice_id']), (string) ($persona['gender'] ?? 'male'), (string) $persona['name']);
        }

        $model = trim((string) ($spec['model'] ?? ''));
        if ($model === '') {
            $model = $fallbackModel;
        } elseif (!$this->proxy->isAllowedModel($model)) {
            throw new \InvalidArgumentException("Model \"{$model}\" is not available in configured Providers (call catalog_get to list valid ids)");
        }

        $effort = array_key_exists('reasoning_effort', $spec)
            ? ProxyClientService::sanitizeReasoningEffort($spec['reasoning_effort'])
            : $defaultEffort;

        $seatId = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($spec['seat_id'] ?? '')) ?: ('seat_' . $position . '_' . bin2hex(random_bytes(2)));
        $seat = [
            'seat_id' => substr($seatId, 0, 40),
            'persona' => $persona,
            'model' => $model,
        ];
        if ($effort !== '') {
            $seat['reasoning_effort'] = $effort;
        }

        return $seat;
    }

    /**
     * @return array<string, string>|null
     */
    private function findPreset(string $query): ?array
    {
        $needle = mb_strtolower(trim($query));
        if ($needle === '') {
            return null;
        }
        $presets = $this->personas->getPresets();
        foreach ($presets as $p) {
            if (mb_strtolower($p['id']) === $needle || mb_strtolower($p['name']) === $needle) {
                return $p;
            }
        }
        $needleSlug = str_replace([' ', '-'], '_', $needle);
        foreach ($presets as $p) {
            if (mb_strtolower($p['id']) === $needleSlug) {
                return $p;
            }
        }
        foreach ($presets as $p) {
            if (str_contains(mb_strtolower($p['name']), $needle) || str_contains(mb_strtolower($p['id']), $needleSlug)) {
                return $p;
            }
        }

        return null;
    }

    /**
     * @param list<string> $excludeIds
     * @return list<array<string, string>>
     */
    private function drawSpherePresets(string $sphereId, int $count, array $excludeIds): array
    {
        $presetsById = [];
        foreach ($this->personas->getPresets() as $p) {
            $presetsById[$p['id']] = $p;
        }

        $excluded = array_flip(array_filter($excludeIds));
        $poolIds = [];
        foreach ($this->personas->getSpheres() as $s) {
            if ($s['id'] === $sphereId) {
                $poolIds = $s['people'];
                break;
            }
        }
        if ($poolIds === []) {
            $poolIds = array_keys($presetsById);
        }

        $candidates = [];
        foreach ($poolIds as $id) {
            if (!isset($excluded[$id]) && isset($presetsById[$id])) {
                $candidates[] = $presetsById[$id];
            }
        }
        if (count($candidates) < $count) {
            foreach ($presetsById as $id => $p) {
                if (!isset($excluded[$id]) && !in_array($p, $candidates, true)) {
                    $candidates[] = $p;
                }
            }
        }
        shuffle($candidates);

        return array_slice($candidates, 0, max(0, $count));
    }

    /**
     * @param list<array<string, mixed>> $seats
     */
    private function matchSeatIndex(array $seats, string $seatId, string $nameQuery): ?int
    {
        $seatId = trim($seatId);
        if ($seatId !== '') {
            foreach ($seats as $idx => $s) {
                if (($s['seat_id'] ?? '') === $seatId) {
                    return $idx;
                }
            }
        }

        $needle = mb_strtolower(trim($nameQuery));
        if ($needle !== '') {
            foreach ($seats as $idx => $s) {
                $pName = mb_strtolower((string) ($s['persona']['name'] ?? ''));
                $pId = mb_strtolower((string) ($s['persona']['id'] ?? ''));
                if ($pName === $needle || $pId === $needle || ($s['seat_id'] ?? '') === $nameQuery) {
                    return $idx;
                }
            }
            foreach ($seats as $idx => $s) {
                $pName = mb_strtolower((string) ($s['persona']['name'] ?? ''));
                $pId = mb_strtolower((string) ($s['persona']['id'] ?? ''));
                if (str_contains($pName, $needle) || str_contains($pId, $needle)) {
                    return $idx;
                }
            }
        }

        return null;
    }

    private function resolveVoiceId(string $voiceQuery, string $gender, string $seed = 'guest'): string
    {
        $q = trim($voiceQuery);
        $catalog = $this->personas->getVoiceCatalog();
        if ($q !== '') {
            foreach ($catalog as $v) {
                if ($v['id'] === $q || strcasecmp($v['name'], $q) === 0) {
                    return $v['id'];
                }
            }
            if (preg_match('/^[a-zA-Z0-9]{15,30}$/', $q)) {
                return $q;
            }
        }

        $wantGender = $gender === 'female' ? 'female' : 'male';
        $pool = array_values(array_filter($catalog, static fn(array $v): bool => $v['gender'] === $wantGender));
        if ($pool === []) {
            return Messages::DEFAULT_VOICE;
        }

        return $pool[abs(crc32($seed)) % count($pool)]['id'];
    }

    private function buildInitials(string $explicit, string $name): string
    {
        $explicit = trim($explicit);
        if ($explicit !== '') {
            return mb_strtoupper(mb_substr($explicit, 0, 3));
        }
        $parts = preg_split('/\s+/u', trim($name)) ?: [];
        $letters = '';
        foreach (array_slice($parts, 0, 2) as $part) {
            $letters .= mb_substr($part, 0, 1);
        }

        return $letters !== '' ? mb_strtoupper($letters) : 'AI';
    }

    /**
     * @param array<string, mixed> $room
     * @param array<string, mixed> $opts
     * @return array<string, mixed>
     */
    private function presentRoom(array $room, array $opts): array
    {
        $afterDbId = max(0, (int) ($opts['after_message_id'] ?? 0));
        $includeReasoning = (bool) ($opts['include_reasoning'] ?? true);
        $includeEvents = (bool) ($opts['include_events'] ?? true);
        $includePrivate = (bool) ($opts['include_private'] ?? true);
        $includePrompts = (bool) ($opts['include_prompts'] ?? false);

        $voiceNames = [];
        foreach ($this->personas->getVoiceCatalog() as $v) {
            $voiceNames[$v['id']] = $v['name'] . ' (' . $v['gender'] . ', ' . $v['note'] . ')';
        }
        $seatVoices = is_array($room['state']['voices'] ?? null) ? $room['state']['voices'] : [];
        $seatStatuses = is_array($room['state']['seat_status'] ?? null) ? $room['state']['seat_status'] : [];

        $seatsOut = [];
        foreach ($room['seats'] as $s) {
            $sid = (string) ($s['seat_id'] ?? '');
            $p = is_array($s['persona'] ?? null) ? $s['persona'] : [];
            $vid = (string) ($seatVoices[$sid] ?? $p['voice_id'] ?? '');
            $seatItem = [
                'seat_id' => $sid,
                'persona_id' => (string) ($p['id'] ?? ''),
                'name' => (string) ($p['name'] ?? ''),
                'era' => (string) ($p['era'] ?? ''),
                'gender' => (string) ($p['gender'] ?? 'male'),
                'tagline' => (string) ($p['tagline'] ?? ''),
                'model' => (string) ($s['model'] ?? ''),
                'reasoning_effort' => (string) ($s['reasoning_effort'] ?? ''),
                'voice_id' => $vid,
                'voice_label' => $voiceNames[$vid] ?? $vid,
                'status' => (string) ($seatStatuses[$sid] ?? 'idle'),
            ];
            if ($includePrompts) {
                $seatItem['persona_prompt'] = (string) ($p['persona_prompt'] ?? '');
            }
            $seatsOut[] = $seatItem;
        }

        $costs = $this->billing->roomCosts((int) $room['id']);
        $rows = $this->rooms->listMessages((int) $room['id']);
        $messagesOut = [];
        $lastDbId = 0;

        foreach ($rows as $row) {
            $dbId = (int) $row['db_id'];
            if ($dbId > $lastDbId) {
                $lastDbId = $dbId;
            }
            if ($dbId <= $afterDbId) {
                continue;
            }

            $m = $row['payload'];
            $role = (string) ($m['role'] ?? $row['role']);
            $visibility = (string) ($m['visibility'] ?? $row['visibility']);

            if (!$includeEvents && $role === 'event') {
                continue;
            }
            if (!$includePrivate && $visibility === 'private') {
                continue;
            }

            $item = [
                'db_id' => $dbId,
                'id' => (string) $row['uid'],
                'role' => $role,
                'visibility' => $visibility,
                'phase' => (string) ($m['phase'] ?? ''),
                'round' => (int) ($m['round'] ?? 1),
            ];
            if (isset($m['cycle'])) {
                $item['cycle'] = (int) $m['cycle'];
            }
            if (!empty($m['seat_id'])) {
                $item['seat_id'] = (string) $m['seat_id'];
            }
            if (!empty($m['persona_name'])) {
                $item['speaker'] = (string) $m['persona_name'];
            }
            if (!empty($m['model'])) {
                $item['model'] = (string) $m['model'];
            }
            if (!empty($m['reasoning_effort'])) {
                $item['reasoning_effort'] = (string) $m['reasoning_effort'];
            }
            if (!empty($m['addressed_seat_id'])) {
                $item['addressed_seat_id'] = (string) $m['addressed_seat_id'];
                $item['addressed_name'] = (string) ($m['addressed_name'] ?? '');
            }
            if (!empty($m['thread_seat_id'])) {
                $item['thread_seat_id'] = (string) $m['thread_seat_id'];
                $item['context_mode'] = (string) ($m['context_mode'] ?? 'full');
            }
            if (!empty($m['quote'])) {
                $item['quote'] = (string) $m['quote'];
                $item['quote_author'] = (string) ($m['quote_author'] ?? '');
            }
            if (!empty($m['reply_to_id'])) {
                $item['reply_to_id'] = (string) $m['reply_to_id'];
            }
            if (!empty($m['shared_from_id'])) {
                $item['shared_from_id'] = (string) $m['shared_from_id'];
            }

            $item['content'] = (string) ($m['content'] ?? '');

            if ($includeReasoning && !empty($m['reasoning'])) {
                $item['reasoning'] = (string) $m['reasoning'];
            } elseif (!$includeReasoning && !empty($m['reasoning'])) {
                $item['has_reasoning'] = true;
            }
            if (!empty($m['reasoning_tokens'])) {
                $item['reasoning_tokens'] = (int) $m['reasoning_tokens'];
            }
            if (!empty($m['searches']) && is_array($m['searches'])) {
                $item['searches'] = $m['searches'];
            }
            if (!empty($m['bids']) && is_array($m['bids'])) {
                $bids = $m['bids'];
                if (!$includeReasoning) {
                    $bids = array_map(static function (array $b): array {
                        unset($b['reasoning']);
                        return $b;
                    }, $bids);
                }
                $item['bids'] = $bids;
            }
            if (in_array($role, ['seat', 'oracle'], true)) {
                $item['voice_id'] = (string) ($m['voice_id'] ?? '');
                $item['voice_status'] = (string) $row['voice_status'];
                $item['tg_status'] = (string) $row['tg_status'];
                $item['tg_voice_sent'] = $row['tg_voice_message_id'] !== null;
            }
            if (isset($costs['messages'][$dbId])) {
                $c = $costs['messages'][$dbId];
                $c['usd'] = round((float) ($c['usd'] ?? 0), 6);
                $item['cost'] = $c;
            }
            $item['created_at_ms'] = (int) ($m['created_at'] ?? 0);

            $messagesOut[] = $item;
        }

        $totalCost = $costs['total'];
        $totalCost['usd'] = round((float) ($totalCost['usd'] ?? 0), 6);

        return [
            'room' => (string) $room['uid'],
            'question' => (string) $room['question'],
            'status' => (string) $room['status'],
            'current_round' => (int) $room['current_round'],
            'version' => (int) $room['version'],
            'phase' => (string) ($room['state']['phase'] ?? ''),
            'phase_label' => (string) ($room['state']['phase_label'] ?? ''),
            'cycle' => (int) ($room['state']['cycle'] ?? 0),
            'queue' => array_values(is_array($room['state']['queue'] ?? null) ? $room['state']['queue'] : []),
            'pending_replies' => (object) (is_array($room['state']['pending_replies'] ?? null) ? $room['state']['pending_replies'] : []),
            'settings' => $room['settings'],
            'topic_url' => RoomService::topicUrl($room['tg_thread_id']),
            'seats' => $seatsOut,
            'last_message_db_id' => $lastDbId,
            'messages_returned' => count($messagesOut),
            'messages' => $messagesOut,
            'cost_total' => $totalCost,
        ];
    }
}
