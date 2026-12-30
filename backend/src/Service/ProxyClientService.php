<?php

declare(strict_types=1);

namespace App\Service;

use App\Service\Billing\UsageMeter;
use App\Service\Keys\KeyRing;
use App\Service\Keys\MissingKeysException;
use Psr\Log\LoggerInterface;

/**
 * Talks to the configured providers. Every chat call goes to the provider of its model ref
 * (`providerId::model`, see KeyRing::route):
 * - GET /models (filtered to text/chat models)
 * - POST /chat/completions with a multi-step web_search tool calling loop (Exa / Parallel keys)
 * - POST /v1/text-to-speech/{voice_id} (ElevenLabs eleven_v4 TTS, optional)
 * - POST /audio/transcriptions on the configured OpenAI-compatible speech endpoint (optional)
 */
final class ProxyClientService
{
    public const REASONING_EFFORTS = ['none', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max'];

    private const EXCLUDED_MODEL_PATTERNS = [
        'embed',
        'tts',
        'whisper',
        'transcribe',
        'scribe',
        'eleven_',
        'image',
        'flux',
        'midjourney',
        'recraft',
        'moderation',
        'rerank',
    ];

    public static function sanitizeReasoningEffort(mixed $effort): string
    {
        if (!is_string($effort)) {
            return '';
        }
        $clean = strtolower(trim($effort));

        return in_array($clean, self::REASONING_EFFORTS, true) ? $clean : '';
    }

    private readonly KeyRing $keys;

    public function __construct(
        private readonly WebSearchService $webSearch,
        private readonly LoggerInterface $logger,
        private readonly ?UsageMeter $meter = null,
        ?KeyRing $keys = null,
    ) {
        // Standalone use (probes) without the container: server keys from env
        $this->keys = $keys ?? new KeyRing();
    }

    /**
     * Chat models of all configured providers as refs `providerId::model`, labelled
     * «Provider · model». Uses the model list a provider was given, or its GET /models without
     * non-chat models. A provider that does not answer is skipped.
     *
     * @return list<array{id: string, label: string, provider: string, recommended: bool}>
     */
    public function listChatModels(): array
    {
        $all = [];
        foreach ($this->keys->providers() as $row) {
            $ids = $row['models'];
            if (!$ids) {
                $ch = curl_init($row['base'] . '/models');
                curl_setopt_array($ch, [CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $row['key']], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 7]);
                $json = json_decode((string)curl_exec($ch), true);
                if (curl_getinfo($ch, CURLINFO_HTTP_CODE) !== 200 || !is_array($json['data'] ?? null)) continue;
                $ids = array_column($json['data'], 'id');
            }
            foreach ($ids as $id) {
                if (!is_string($id) || !KeyRing::valid($id)) continue;
                if (!$row['models']) foreach (self::EXCLUDED_MODEL_PATTERNS as $skip) {
                    if (str_contains(strtolower($id), $skip)) continue 2;
                }
                $ref = $row['id'] . '::' . $id;
                if ($this->isAllowedModel($ref)) $all[$ref] = ['id' => $ref, 'label' => $row['name'] . ' · ' . $id, 'provider' => $row['name'], 'recommended' => false];
            }
        }
        return array_values($all);
    }

    /**
     * Runs a chat completion with optional live internet search tool loop.
     * Automatically falls back to plain completion if a specific upstream model rejects `tools`.
     *
     * @param list<array<string, mixed>> $messages
     * @return array{
     *   content: string,
     *   reasoning: string,
     *   model: string,
     *   searches: list<array{query: string, provider: string, sources: list<array{title: string, url: string}>}>,
     *   usage: array<string, mixed>
     * }
     */
    public function chatWithWebSearch(
        string $model,
        array $messages,
        bool $enableWebSearch = true,
        float $temperature = 0.75,
        int $maxToolSteps = 3,
        string $reasoningEffort = '',
    ): array {
        $enableWebSearch = $enableWebSearch && ($this->keys->exa() !== '' || $this->keys->parallel() !== '');
        $reasoningEffort = self::sanitizeReasoningEffort($reasoningEffort);

        if (!$this->isAllowedModel($model)) {
            throw new \InvalidArgumentException($this->modelRejectedMessage($model));
        }

        $searches = [];
        $reasoningSteps = [];
        $workingMessages = $messages;
        $tools = $enableWebSearch ? [$this->buildWebSearchToolSchema()] : [];
        $toolsAllowed = $enableWebSearch && !$this->isNativeSearchOnlyModel($model);

        // Usage of every request of the tool loop (each step re-sends the whole conversation)
        $totalUsage = ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0, 'reasoning_tokens' => 0];

        for ($step = 0; $step <= $maxToolSteps; $step++) {
            $useToolsThisStep = $toolsAllowed && ($step < $maxToolSteps);

            $response = $this->sendChatRequest(
                $model,
                $workingMessages,
                $useToolsThisStep ? $tools : [],
                $temperature,
                false,
                $reasoningEffort
            );

            // If a model does not support tool calling, retry immediately without tools
            if ($response['ok'] === false && $useToolsThisStep && $this->looksLikeToolsUnsupportedError($response['error'])) {
                $toolsAllowed = false;
                $response = $this->sendChatRequest($model, $workingMessages, [], $temperature, false, $reasoningEffort);
            }

            if ($response['ok'] === false) {
                throw new \RuntimeException($response['error']);
            }

            $data = $response['data'];
            if (is_array($data['usage'] ?? null)) {
                $totalUsage = self::addUsage($totalUsage, $data['usage']);
                $this->meter?->llm($model, (string) ($data['model'] ?? $model), $data['usage']);
            }

            $choice = $data['choices'][0]['message'] ?? null;
            if (!is_array($choice)) {
                throw new \RuntimeException('Empty completion response from model ' . $model);
            }

            $stepReasoning = $this->extractReasoningText($choice);
            if ($stepReasoning !== '') {
                $reasoningSteps[] = $stepReasoning;
            }

            $toolCalls = is_array($choice['tool_calls'] ?? null) ? $choice['tool_calls'] : [];

            if (!$useToolsThisStep || count($toolCalls) === 0) {
                [$text, $inlineThink] = $this->splitThinkTags($this->extractMessageText($choice));
                if ($inlineThink !== '') {
                    $reasoningSteps[] = $inlineThink;
                }
                return [
                    'content' => trim($text),
                    'reasoning' => trim(implode("\n\n---\n\n", array_filter($reasoningSteps))),
                    'model' => (string) ($data['model'] ?? $model),
                    'searches' => $searches,
                    'usage' => $totalUsage,
                ];
            }

            // Append assistant message with tool_calls
            $assistantMsg = [
                'role' => 'assistant',
                'content' => $choice['content'] ?? null,
                'tool_calls' => $toolCalls,
            ];
            $workingMessages[] = $assistantMsg;

            foreach ($toolCalls as $call) {
                if (!is_array($call)) {
                    continue;
                }
                $callId = (string) ($call['id'] ?? ('call_' . bin2hex(random_bytes(4))));
                $fnName = (string) ($call['function']['name'] ?? '');
                $rawArgs = (string) ($call['function']['arguments'] ?? '{}');
                $args = json_decode($rawArgs, true);
                if (!is_array($args)) {
                    $args = [];
                }

                if ($fnName === 'web_search') {
                    $query = trim((string) ($args['query'] ?? ''));
                    $searchRes = $this->webSearch->search($query, 5);
                    $formatted = $this->webSearch->formatForPrompt($searchRes);

                    $compactSources = [];
                    foreach ($searchRes['results'] as $item) {
                        if ($item['url'] !== '') {
                            $compactSources[] = [
                                'title' => $item['title'],
                                'url' => $item['url'],
                            ];
                        }
                    }

                    if ($query !== '') {
                        $searches[] = [
                            'query' => $query,
                            'provider' => $searchRes['provider'],
                            'sources' => $compactSources,
                        ];
                    }

                    $workingMessages[] = [
                        'role' => 'tool',
                        'tool_call_id' => $callId,
                        'content' => $formatted,
                    ];
                } else {
                    $workingMessages[] = [
                        'role' => 'tool',
                        'tool_call_id' => $callId,
                        'content' => 'Unsupported tool: ' . $fnName,
                    ];
                }
            }
        }

        throw new \RuntimeException('Exceeded maximum search steps for model ' . $model);
    }

    /**
     * Several plain chat completions (no tools) in parallel via curl_multi.
     * Used for the cheap bids of the live discussion: every seat decides at the same time.
     * A failed request never throws: its result has ok=false and the error text.
     *
     * @param list<array{model: string, messages: list<array<string, mixed>>, temperature: float, reasoning_effort?: string}> $requests
     * @return list<array{ok: bool, content: string, reasoning: string, model: string, error: string}>
     */
    public function chatMany(array $requests, int $timeoutSeconds = 90): array
    {
        $results = [];
        $handles = [];
        $mh = curl_multi_init();

        foreach ($requests as $i => $req) {
            $model = (string) $req['model'];
            try {
                $llm = $this->keys->route($model);
            } catch (MissingKeysException) {
                $results[$i] = [
                    'ok' => false,
                    'content' => '',
                    'reasoning' => '',
                    'model' => $model,
                    'error' => $this->modelRejectedMessage($model),
                ];
                continue;
            }

            $effort = self::sanitizeReasoningEffort($req['reasoning_effort'] ?? '');
            $body = ['model' => $llm['model'], 'messages' => $req['messages'], 'stream' => false];
            if ($effort !== '') {
                $body['reasoning_effort'] = $effort;
            }
            if ($effort === '' && !$this->isReasoningFixedTempModel($llm['model'])) {
                $body['temperature'] = (float) $req['temperature'];
            }

            $ch = curl_init($llm['base'] . '/chat/completions');
            if ($ch === false) {
                $results[$i] = ['ok' => false, 'content' => '', 'reasoning' => '', 'model' => $model, 'error' => 'Failed to initialize cURL'];
                continue;
            }
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $timeoutSeconds,
                CURLOPT_CONNECTTIMEOUT => 12,
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . $llm['key'],
                    'Content-Type: application/json',
                    'Accept: application/json',
                ],
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$i] = $ch;
        }

        do {
            $status = curl_multi_exec($mh, $active);
            if ($active) {
                curl_multi_select($mh, 1.0);
            }
        } while ($active && $status === CURLM_OK);

        foreach ($handles as $i => $ch) {
            $model = (string) $requests[$i]['model'];
            $effort = self::sanitizeReasoningEffort($requests[$i]['reasoning_effort'] ?? '');
            $raw = curl_multi_getcontent($ch);
            $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);

            $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            if (!is_array($decoded)) {
                $results[$i] = ['ok' => false, 'content' => '', 'reasoning' => '', 'model' => $model, 'error' => 'Proxy network error: ' . ($err ?: 'HTTP ' . $http)];
                continue;
            }
            if ($http < 200 || $http >= 300 || isset($decoded['error'])) {
                $errMsg = is_array($decoded['error'] ?? null)
                    ? (string) ($decoded['error']['message'] ?? 'HTTP ' . $http)
                    : (is_string($decoded['error'] ?? null) ? $decoded['error'] : 'HTTP ' . $http);

                if ($this->looksLikeTemperatureUnsupportedError($errMsg) || ($effort !== '' && $this->looksLikeReasoningUnsupportedError($errMsg))) {
                    $retryEffort = $this->looksLikeReasoningUnsupportedError($errMsg) ? '' : $effort;
                    $retry = $this->sendChatRequest($model, $requests[$i]['messages'], [], (float) $requests[$i]['temperature'], true, $retryEffort);
                    if ($retry['ok']) {
                        if (is_array($retry['data']['usage'] ?? null)) {
                            $this->meter?->llm($model, (string) ($retry['data']['model'] ?? $model), $retry['data']['usage']);
                        }
                        $choice = $retry['data']['choices'][0]['message'] ?? [];
                        $choiceArr = is_array($choice) ? $choice : [];
                        [$cleanTxt, $inlineThink] = $this->splitThinkTags($this->extractMessageText($choiceArr));
                        $rTxt = trim($this->extractReasoningText($choiceArr) . ($inlineThink !== '' ? "\n" . $inlineThink : ''));
                        $results[$i] = [
                            'ok' => true,
                            'content' => trim($cleanTxt),
                            'reasoning' => $rTxt,
                            'model' => (string) ($retry['data']['model'] ?? $model),
                            'error' => '',
                        ];
                        continue;
                    }
                    $errMsg = $retry['error'];
                }
                $results[$i] = ['ok' => false, 'content' => '', 'reasoning' => '', 'model' => $model, 'error' => 'Provider HTTP ' . $http];
                continue;
            }

            if (is_array($decoded['usage'] ?? null)) {
                $this->meter?->llm($model, (string) ($decoded['model'] ?? $model), $decoded['usage']);
            }
            $choice = $decoded['choices'][0]['message'] ?? null;
            $choiceArr = is_array($choice) ? $choice : [];
            [$cleanTxt, $inlineThink] = $this->splitThinkTags($this->extractMessageText($choiceArr));
            $rTxt = trim($this->extractReasoningText($choiceArr) . ($inlineThink !== '' ? "\n" . $inlineThink : ''));
            $results[$i] = [
                'ok' => is_array($choice),
                'content' => is_array($choice) ? trim($cleanTxt) : '',
                'reasoning' => is_array($choice) ? $rTxt : '',
                'model' => (string) ($decoded['model'] ?? $model),
                'error' => is_array($choice) ? '' : 'Empty completion response',
            ];
        }
        curl_multi_close($mh);

        ksort($results);

        return array_values($results);
    }

    /**
     * Disk path of the cached clip for a text + voice (the file may not exist yet).
     */
    public function ttsCachePath(string $text, string $voiceId): string
    {
        [$cleanText, $safeVoiceId] = $this->prepareTts($text, $voiceId);

        return $this->ttsCacheDir() . '/' . sha1('eleven_v4|' . $safeVoiceId . '|' . $cleanText) . '.mp3';
    }

    private function ttsCacheDir(): string
    {
        return dirname(__DIR__, 2) . '/var/tts-cache';
    }

    /**
     * @return array{0: string, 1: string} clean text, safe voice id
     */
    private function prepareTts(string $text, string $voiceId): array
    {
        $cleanText = $this->stripMarkdownForTts($text);
        if ($cleanText === '') {
            throw new \InvalidArgumentException('Empty text for speech synthesis');
        }

        // Keep clip within VoidAI 4,096-character billing/clip boundary
        if (mb_strlen($cleanText) > 3900) {
            $cleanText = mb_substr($cleanText, 0, 3900) . '…';
        }

        $safeVoiceId = preg_replace('/[^a-zA-Z0-9_-]/', '', $voiceId) ?: 'JBFqnCBsd6RMkjVDRZzb';

        return [$cleanText, $safeVoiceId];
    }

    private function readCachedClip(string $cacheFile): ?string
    {
        clearstatcache(true, $cacheFile);
        if (is_file($cacheFile) && filesize($cacheFile) > 0) {
            $cached = file_get_contents($cacheFile);
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
        }

        return null;
    }

    /**
     * Synthesizes speech MP3 bytes using ElevenLabs eleven_v4.
     * Every clip is cached on disk (backend/var/tts-cache) by voice + text, so replays and
     * players restored after a page reload cost nothing.
     * With $cacheOnly = true a cache miss throws \OutOfBoundsException instead of paying for a new clip.
     *
     * Generation is serialized by a file lock: upstream rejects parallel long clips (HTTP 429),
     * and the web client and the server engine must never generate the same clip twice.
     */
    public function synthesizeSpeech(string $text, string $voiceId, bool $cacheOnly = false): string
    {
        [$cleanText, $safeVoiceId] = $this->prepareTts($text, $voiceId);

        $cacheDir = $this->ttsCacheDir();
        $cacheFile = $cacheDir . '/' . sha1('eleven_v4|' . $safeVoiceId . '|' . $cleanText) . '.mp3';
        $cached = $this->readCachedClip($cacheFile);
        if ($cached !== null) {
            return $cached;
        }

        if ($cacheOnly) {
            throw new \OutOfBoundsException('Audio is not cached yet');
        }

        if ($this->keys->tts() === null) {
            throw new MissingKeysException('🔇 Озвучка выключена: нет ключа ElevenLabs. Добавьте его в «Провайдеры».');
        }

        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0775, true);
        }

        $lock = @fopen($cacheDir . '/.generate.lock', 'c');
        if ($lock === false) {
            return $this->generateClip($cleanText, $safeVoiceId, $cacheFile);
        }

        try {
            // Wait for the other generation (up to ~170 s), then re-check the cache
            $deadline = microtime(true) + 170;
            while (!flock($lock, LOCK_EX | LOCK_NB)) {
                if (microtime(true) > $deadline) {
                    throw new \RuntimeException('TTS synthesis failed (HTTP 429): another clip is still generating');
                }
                usleep(400_000);
            }

            $cached = $this->readCachedClip($cacheFile);
            if ($cached !== null) {
                return $cached;
            }

            return $this->generateClip($cleanText, $safeVoiceId, $cacheFile);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function generateClip(string $cleanText, string $safeVoiceId, string $cacheFile): string
    {
        $tts = $this->keys->tts();
        if ($tts === null) {
            throw new MissingKeysException('🔇 Озвучка выключена: нет ключа ElevenLabs. Добавьте его в «Провайдеры».');
        }

        $url = sprintf(
            '%s/v1/text-to-speech/%s?output_format=mp3_44100_128',
            $tts['host'],
            $safeVoiceId
        );

        $payload = json_encode([
            'model_id' => 'eleven_v4',
            'language_code' => 'ru',
            'text' => $cleanText,
            'voice_settings' => [
                'stability' => 0.45,
                'similarity_boost' => 0.78,
            ],
        ], JSON_UNESCAPED_UNICODE);

        if ($payload === false) {
            throw new \RuntimeException('Failed to encode TTS payload');
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new \RuntimeException('Failed to initialize cURL for TTS');
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 180,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => [
                'xi-api-key: ' . $tts['key'],
                'Content-Type: application/json',
            ],
        ]);

        $audioBytes = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);

        if (!is_string($audioBytes) || $audioBytes === '' || $status < 200 || $status >= 300) {
            $this->logger->error('TTS synthesis failed', ['status' => $status]);
            throw new \RuntimeException('TTS synthesis failed (HTTP ' . $status . ')');
        }

        // Paid per character of the text sent (cache hits never reach this point)
        $this->meter?->tts('eleven_v4', mb_strlen($cleanText));

        $cacheDir = dirname($cacheFile);
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0775, true);
        }
        // Write atomically so a parallel reader never sees a half-written clip
        $tmp = $cacheFile . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $audioBytes) !== false) {
            @rename($tmp, $cacheFile);
        }

        return $audioBytes;
    }

    /**
     * Transcribes an uploaded voice file to text via the configured OpenAI-compatible speech
     * endpoint (e.g. Groq Whisper). Without one, voice input is off (MissingKeysException).
     *
     * @param float $durationSeconds audio length when the caller knows it (Telegram sends it); 0 = measure
     */
    public function transcribeAudio(string $filePath, string $mimeType, string $originalName, float $durationSeconds = 0.0): string
    {
        if (!is_file($filePath)) {
            throw new \InvalidArgumentException('Audio file does not exist');
        }

        $endpoints = $this->keys->stt();
        if ($endpoints === []) {
            throw new MissingKeysException('🎙 Распознавание голоса выключено: нет ключа (Groq или другой Whisper-совместимый). Добавьте его в «Провайдеры» или напишите текстом.');
        }
        $stt = $endpoints[0];
        $model = $stt['model'];
        $text = $this->callTranscriptionEndpoint(
            $stt['base'] . '/audio/transcriptions',
            $stt['key'],
            $model,
            $filePath,
            $mimeType,
            $originalName
        );

        $this->meter?->stt($model, $durationSeconds > 0 ? $durationSeconds : self::audioSeconds($filePath));

        return $text;
    }

    /**
     * Audio length for STT billing: ffprobe when available, else an estimate from the file size
     * (voice notes are Opus at ~32 kbit/s ≈ 4 KB per second).
     */
    public static function audioSeconds(string $filePath): float
    {
        foreach (['/usr/bin/ffprobe', '/usr/local/bin/ffprobe', '/opt/homebrew/bin/ffprobe'] as $ffprobe) {
            if (!is_executable($ffprobe) || !function_exists('shell_exec')) {
                continue;
            }
            $out = @shell_exec(escapeshellarg($ffprobe) . ' -v error -show_entries format=duration -of default=nw=1:nk=1 ' . escapeshellarg($filePath) . ' 2>/dev/null');
            if (is_string($out) && is_numeric(trim($out)) && (float) trim($out) > 0) {
                return (float) trim($out);
            }
            break;
        }
        $size = @filesize($filePath);

        return $size !== false && $size > 0 ? max(1.0, $size / 4000) : 0.0;
    }

    /**
     * @param array<string, int> $total
     * @param array<string, mixed> $usage
     * @return array<string, int>
     */
    private static function addUsage(array $total, array $usage): array
    {
        $in = (int) ($usage['prompt_tokens'] ?? $usage['input_tokens'] ?? 0);
        $out = (int) ($usage['completion_tokens'] ?? $usage['output_tokens'] ?? 0);
        $reasoning = (int) ($usage['completion_tokens_details']['reasoning_tokens'] ?? $usage['reasoning_tokens'] ?? 0);
        $total['prompt_tokens'] += $in;
        $total['completion_tokens'] += $out;
        $total['total_tokens'] += $in + $out;
        $total['reasoning_tokens'] = ($total['reasoning_tokens'] ?? 0) + $reasoning;

        return $total;
    }

    private function callTranscriptionEndpoint(
        string $endpoint,
        string $apiKey,
        string $model,
        string $filePath,
        string $mimeType,
        string $originalName,
    ): string {
        $ch = curl_init($endpoint);
        if ($ch === false) {
            throw new \RuntimeException('Failed to initialize cURL for STT');
        }

        $cfile = new \CURLFile($filePath, $mimeType ?: 'audio/webm', $originalName ?: 'voice.webm');

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => [
                'model' => $model,
                'response_format' => 'json',
                'file' => $cfile,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $apiKey,
            ],
        ]);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        unset($ch);

        if (!is_string($raw) || $status < 200 || $status >= 300) {
            $this->logger->error('STT transcription failed', [
                'endpoint' => (string) parse_url($endpoint, PHP_URL_HOST),
                'status' => $status,
                'error' => $err,
            ]);
            throw new \RuntimeException('Voice transcription failed (HTTP ' . $status . ')');
        }

        $decoded = json_decode($raw, true);
        if (is_array($decoded) && isset($decoded['text'])) {
            return trim((string) $decoded['text']);
        }

        return trim($raw);
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @param list<array<string, mixed>> $tools
     * @return array{ok: bool, data: array<string, mixed>, error: string}
     */
    private function sendChatRequest(
        string $model,
        array $messages,
        array $tools,
        float $temperature,
        bool $omitTemperature = false,
        string $reasoningEffort = '',
    ): array {
        $llm = $this->keys->route($model);
        $reasoningEffort = self::sanitizeReasoningEffort($reasoningEffort);
        $body = [
            'model' => $llm['model'],
            'messages' => $messages,
            'stream' => false,
        ];

        if ($reasoningEffort !== '') {
            $body['reasoning_effort'] = $reasoningEffort;
        }

        if (!$omitTemperature && $reasoningEffort === '' && !$this->isReasoningFixedTempModel($llm['model'])) {
            $body['temperature'] = $temperature;
        }

        if (count($tools) > 0) {
            $body['tools'] = $tools;
            $body['tool_choice'] = 'auto';
        }

        $payload = json_encode($body, JSON_UNESCAPED_UNICODE);
        if ($payload === false) {
            return ['ok' => false, 'data' => [], 'error' => 'Failed to encode chat payload'];
        }

        $ch = curl_init($llm['base'] . '/chat/completions');
        if ($ch === false) {
            return ['ok' => false, 'data' => [], 'error' => 'Failed to initialize cURL'];
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 240,
            CURLOPT_CONNECTTIMEOUT => 12,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $llm['key'],
                'Content-Type: application/json',
                'Accept: application/json',
            ],
        ]);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        unset($ch);

        if (!is_string($raw) || $raw === '') {
            return [
                'ok' => false,
                'data' => [],
                'error' => 'Proxy network error: ' . ($curlErr ?: 'empty response'),
            ];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [
                'ok' => false,
                'data' => [],
                'error' => 'Invalid JSON from proxy (HTTP ' . $status . ')',
            ];
        }

        if ($status < 200 || $status >= 300 || isset($decoded['error'])) {
            $errMsg = 'HTTP ' . $status;
            if (is_array($decoded['error'] ?? null)) {
                $errMsg = (string) ($decoded['error']['message'] ?? $errMsg);
            } elseif (is_string($decoded['error'] ?? null)) {
                $errMsg = $decoded['error'];
            }

            if ($reasoningEffort !== '' && $this->looksLikeReasoningUnsupportedError($errMsg)) {
                $this->logger->warning('Model rejected reasoning_effort, retrying without it', [
                    'model' => $model,
                    'effort' => $reasoningEffort,
                ]);
                return $this->sendChatRequest($model, $messages, $tools, $temperature, $omitTemperature, '');
            }

            // Some upstream models reject a custom temperature: retry once without it
            if (isset($body['temperature']) && $this->looksLikeTemperatureUnsupportedError($errMsg)) {
                $this->logger->warning('Model rejected temperature, retrying without it', [
                    'model' => $model,
                    'error' => 'Provider HTTP ' . $status,
                ]);
                return $this->sendChatRequest($model, $messages, $tools, $temperature, true, $reasoningEffort);
            }

            return [
                'ok' => false,
                'data' => [],
                'error' => ($tools && $this->looksLikeToolsUnsupportedError($errMsg) ? 'Tools unsupported: ' : '') . 'Provider HTTP ' . $status,
            ];
        }

        return [
            'ok' => true,
            'data' => $decoded,
            'error' => '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildWebSearchToolSchema(): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => 'web_search',
                'description' => 'Search the live internet for current facts, statistics, news, prices, laws, companies, people, or technical details needed to give an accurate answer.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => [
                            'type' => 'string',
                            'description' => 'Concise, specific web search query (3-10 words).',
                        ],
                    ],
                    'required' => ['query'],
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $choiceMessage
     */
    private function extractMessageText(array $choiceMessage): string
    {
        $content = $choiceMessage['content'] ?? '';
        if (is_string($content)) {
            return $content;
        }

        if (is_array($content)) {
            $parts = [];
            foreach ($content as $part) {
                if (is_array($part) && isset($part['text']) && is_string($part['text']) && ($part['type'] ?? 'text') !== 'thinking') {
                    $parts[] = $part['text'];
                }
            }
            return implode("\n", $parts);
        }

        return '';
    }

    /**
     * Extracts provider-returned internal reasoning / thinking summary from a Chat Completions message.
     *
     * @param array<string, mixed> $choiceMessage
     */
    private function extractReasoningText(array $choiceMessage): string
    {
        $chunks = [];
        foreach (['reasoning_content', 'reasoning', 'thought'] as $field) {
            $val = $choiceMessage[$field] ?? null;
            if (is_string($val) && trim($val) !== '') {
                $chunks[] = trim($val);
            } elseif (is_array($val)) {
                foreach ($val as $item) {
                    if (is_string($item) && trim($item) !== '') {
                        $chunks[] = trim($item);
                    } elseif (is_array($item)) {
                        $t = $item['thinking'] ?? $item['text'] ?? $item['summary'] ?? null;
                        if (is_string($t) && trim($t) !== '') {
                            $chunks[] = trim($t);
                        }
                    }
                }
            }
        }
        if (is_array($choiceMessage['content'] ?? null)) {
            foreach ($choiceMessage['content'] as $part) {
                if (is_array($part) && in_array($part['type'] ?? '', ['thinking', 'reasoning'], true)) {
                    $t = $part['thinking'] ?? $part['text'] ?? null;
                    if (is_string($t) && trim($t) !== '') {
                        $chunks[] = trim($t);
                    }
                }
            }
        }

        return implode("\n\n", array_values(array_unique($chunks)));
    }

    /**
     * Separates inline `<think>...</think>` blocks emitted by open-weights / DeepSeek models.
     *
     * @return array{0: string, 1: string} [cleanText, extractedThinking]
     */
    private function splitThinkTags(string $text): array
    {
        if (!str_contains($text, '<think>')) {
            return [$text, ''];
        }
        $thinks = [];
        $clean = preg_replace_callback('/<think>([\s\S]*?)<\/think>/iu', static function (array $m) use (&$thinks): string {
            $inner = trim($m[1]);
            if ($inner !== '') {
                $thinks[] = $inner;
            }
            return '';
        }, $text);

        return [trim((string) ($clean ?? $text)), implode("\n\n", $thinks)];
    }

    private function stripMarkdownForTts(string $markdown): string
    {
        $text = preg_replace('/```[\s\S]*?```/', ' ', $markdown) ?? $markdown;
        $text = preg_replace('/`([^`]+)`/', '$1', $text) ?? $text;
        $text = preg_replace('/\[([^\]]+)\]\([^)]+\)/', '$1', $text) ?? $text;
        $text = preg_replace('/^[#>*\-+]+\s*/m', '', $text) ?? $text;
        $text = str_replace(['**', '__', '*'], '', $text);
        $text = preg_replace('/\s{2,}/', ' ', $text) ?? $text;
        return trim($text);
    }

    private function looksLikeTemperatureUnsupportedError(string $error): bool
    {
        return str_contains(strtolower($error), 'temperature');
    }

    private function looksLikeReasoningUnsupportedError(string $error): bool
    {
        $lower = strtolower($error);
        return str_contains($lower, 'reasoning_effort')
            || str_contains($lower, 'reasoning effort')
            || str_contains($lower, 'thinking');
    }

    private function looksLikeToolsUnsupportedError(string $error): bool
    {
        $lower = strtolower($error);
        return str_contains($lower, 'tool')
            || str_contains($lower, 'function')
            || str_contains($lower, 'unsupported parameter')
            || str_contains($lower, 'not support');
    }

    /** A model ref may be called when one of the configured providers can serve it. */
    public function isAllowedModel(string $model): bool
    {
        try {
            $this->keys->route($model);
            return true;
        } catch (MissingKeysException) {
            return false;
        }
    }

    private function modelRejectedMessage(string $model): string
    {
        return 'Модель недоступна. Проверьте настройки провайдера.';
    }

    private function isNativeSearchOnlyModel(string $model): bool
    {
        $lower = strtolower($model);
        return str_contains($lower, 'sonar');
    }

    private function isReasoningFixedTempModel(string $model): bool
    {
        $lower = strtolower($model);
        return str_starts_with($lower, 'o1')
            || str_starts_with($lower, 'o3')
            || str_starts_with($lower, 'o4');
    }
}
