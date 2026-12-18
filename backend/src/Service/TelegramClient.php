<?php

declare(strict_types=1);

namespace App\Service;

use App\Support\Env;
use Psr\Log\LoggerInterface;

/**
 * Minimal Telegram Bot API client for the configured bot.
 *
 * Long speeches go out as Rich Messages (`sendRichMessage`, Markdown, up to 32 768 chars, Bot API 10.1);
 * if Telegram rejects the rich markup the text is resent as plain `sendMessage` chunks.
 */
final class TelegramClient
{
    private const API = 'https://api.telegram.org';

    private readonly string $token;

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
        $this->token = Env::get('TELEGRAM_BOT_TOKEN');
    }

    public function isConfigured(): bool
    {
        return $this->token !== '';
    }

    /**
     * @param array<string, mixed> $params
     * @return mixed the `result` field
     */
    public function call(string $method, array $params = [], int $timeout = 30): mixed
    {
        if ($this->token === '') {
            throw new \RuntimeException('TELEGRAM_BOT_TOKEN is not configured');
        }

        $hasFile = false;
        foreach ($params as $key => $value) {
            if ($value instanceof \CURLFile) {
                $hasFile = true;
            } elseif (is_array($value)) {
                $params[$key] = json_encode($value, JSON_UNESCAPED_UNICODE);
            } elseif (is_bool($value)) {
                $params[$key] = $value ? 'true' : 'false';
            }
        }

        $ch = curl_init(self::API . '/bot' . $this->token . '/' . $method);
        if ($ch === false) {
            throw new \RuntimeException('Failed to initialize cURL for Telegram');
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $hasFile ? $params : http_build_query($params),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if (!is_string($raw) || $raw === '') {
            throw new TelegramException('Telegram network error: ' . ($err ?: 'empty response'), 0);
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new TelegramException('Invalid JSON from Telegram (HTTP ' . $status . ')', $status);
        }

        if (($decoded['ok'] ?? false) !== true) {
            $code = (int) ($decoded['error_code'] ?? $status);
            $description = (string) ($decoded['description'] ?? 'unknown error');
            $retryAfter = (int) ($decoded['parameters']['retry_after'] ?? 0);
            $this->logger->warning('Telegram API error', ['method' => $method, 'code' => $code, 'description' => $description]);
            throw new TelegramException($method . ': ' . $description, $code, $retryAfter);
        }

        return $decoded['result'] ?? null;
    }

    /**
     * Sends a long Markdown text into a chat / topic. Returns the message id of the first part.
     *
     * @param array<string, mixed>|null $replyMarkup
     */
    public function sendText(int $chatId, ?int $threadId, string $markdown, ?array $replyMarkup = null, ?int $replyTo = null): int
    {
        $params = ['chat_id' => $chatId];
        if ($threadId !== null) {
            $params['message_thread_id'] = $threadId;
        }
        if ($replyMarkup !== null) {
            $params['reply_markup'] = $replyMarkup;
        }
        if ($replyTo !== null) {
            $params['reply_parameters'] = ['message_id' => $replyTo, 'allow_sending_without_reply' => true];
        }

        $text = mb_substr($markdown, 0, 32000);

        try {
            $result = $this->call('sendRichMessage', $params + [
                'rich_message' => ['markdown' => $text, 'skip_entity_detection' => false],
            ]);

            return (int) ($result['message_id'] ?? 0);
        } catch (TelegramException $e) {
            // Flood control / network problems are retried by the caller; markup problems fall back to plain text
            if ($e->getCode() === 429 || $e->getCode() === 0 || $e->getCode() >= 500) {
                throw $e;
            }
            $this->logger->warning('sendRichMessage rejected, falling back to plain text', ['error' => $e->getMessage()]);
        }

        $plain = self::markdownToPlain($text);
        $firstId = 0;
        foreach (self::splitText($plain, 3900) as $i => $chunk) {
            $chunkParams = $params;
            if ($i > 0) {
                unset($chunkParams['reply_parameters']);
            }
            // Buttons go under the last chunk only
            unset($chunkParams['reply_markup']);
            $chunkParams['text'] = $chunk;
            $result = $this->call('sendMessage', $chunkParams);
            if ($firstId === 0) {
                $firstId = (int) ($result['message_id'] ?? 0);
            }
        }
        if ($replyMarkup !== null) {
            $this->call('sendMessage', ['chat_id' => $chatId, 'text' => '⬇️'] + ($threadId !== null ? ['message_thread_id' => $threadId] : []) + ['reply_markup' => $replyMarkup]);
        }

        return $firstId;
    }

    /**
     * Short service text (plain sendMessage).
     *
     * @param array<string, mixed>|null $replyMarkup
     */
    public function sendPlain(int $chatId, ?int $threadId, string $text, ?array $replyMarkup = null): int
    {
        $params = ['chat_id' => $chatId, 'text' => mb_substr($text, 0, 4000)];
        if ($threadId !== null) {
            $params['message_thread_id'] = $threadId;
        }
        if ($replyMarkup !== null) {
            $params['reply_markup'] = $replyMarkup;
        }
        $result = $this->call('sendMessage', $params);

        return (int) ($result['message_id'] ?? 0);
    }

    /**
     * A voiced speech: a header line and the text folded into an expandable quote, so the topic
     * shows a short card followed by the voice message instead of a wall of text.
     * Text that does not fit into one message is split into chunks.
     * Falls back to the regular rich text when Telegram rejects the HTML.
     *
     * @param array<string, mixed>|null $replyMarkup
     */
    public function sendCollapsed(
        int $chatId,
        ?int $threadId,
        string $headerHtml,
        string $bodyMarkdown,
        string $fallbackMarkdown,
        ?array $replyMarkup = null,
        ?int $replyTo = null,
    ): int {
        $chunks = self::splitText(trim($bodyMarkdown), self::COLLAPSED_CHUNK);
        if ($chunks === []) {
            $chunks = [''];
        }
        $last = count($chunks) - 1;
        $firstId = 0;

        try {
            foreach ($chunks as $i => $chunk) {
                $html = ($i === 0 ? $headerHtml : $headerHtml . ' <i>(продолжение)</i>')
                    . "\n<blockquote expandable>" . self::markdownToTelegramHtml($chunk) . '</blockquote>';
                $params = ['chat_id' => $chatId, 'text' => $html, 'parse_mode' => 'HTML'];
                if ($threadId !== null) {
                    $params['message_thread_id'] = $threadId;
                }
                if ($i === 0 && $replyTo !== null) {
                    $params['reply_parameters'] = ['message_id' => $replyTo, 'allow_sending_without_reply' => true];
                }
                if ($i === $last && $replyMarkup !== null) {
                    $params['reply_markup'] = $replyMarkup;
                }
                $result = $this->call('sendMessage', $params);
                if ($firstId === 0) {
                    $firstId = (int) ($result['message_id'] ?? 0);
                }
            }

            return $firstId;
        } catch (TelegramException $e) {
            if ($firstId !== 0 || $e->getCode() === 429 || $e->getCode() === 0 || $e->getCode() >= 500) {
                // Part of it is already in the chat, or a temporary failure: let the caller decide
                if ($firstId !== 0) {
                    return $firstId;
                }
                throw $e;
            }
            $this->logger->warning('Collapsed speech rejected, falling back to rich text', ['error' => $e->getMessage()]);
        }

        return $this->sendText($chatId, $threadId, $fallbackMarkdown, $replyMarkup, $replyTo);
    }

    /** Source characters per collapsed message (the 4 096 limit counts text without tags). */
    private const COLLAPSED_CHUNK = 3700;

    public static function escapeHtml(string $text): string
    {
        return htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Model Markdown → the HTML subset classic Telegram messages accept inside a blockquote
     * (b, i, s, code, pre, a; no nested quotes, no lists or headings).
     */
    public static function markdownToTelegramHtml(string $markdown): string
    {
        $codeBlocks = [];
        $text = preg_replace_callback('/```[^\n]*\n(.*?)```/s', static function (array $m) use (&$codeBlocks): string {
            $codeBlocks[] = '<pre>' . self::escapeHtml(rtrim($m[1])) . '</pre>';

            return "\x00" . (count($codeBlocks) - 1) . "\x00";
        }, $markdown) ?? $markdown;

        $text = self::escapeHtml($text);
        $rules = [
            '/^#{1,6}[ \t]*(.+?)[ \t]*#*[ \t]*$/m' => '<b>$1</b>',
            '/^[ \t]*(?:-{3,}|\*{3,}|_{3,})[ \t]*$/m' => '──────────',
            '/^([ \t]*)[-*+][ \t]+\[x\][ \t]+/mi' => '$1✅ ',
            '/^([ \t]*)[-*+][ \t]+\[ \][ \t]+/m' => '$1▫️ ',
            '/^([ \t]*)[-*+][ \t]+/m' => '$1• ',
            '/^[ \t]*&gt;[ \t]?/m' => '│ ',
            '/`([^`\n]+)`/' => '<code>$1</code>',
            '/\*\*(?!\s)(.+?)(?<!\s)\*\*/s' => '<b>$1</b>',
            '/__(?!\s)(.+?)(?<!\s)__/s' => '<b>$1</b>',
            '/(?<![\w*])\*(?![\s*])([^*\n]+?)(?<!\s)\*(?![\w*])/u' => '<i>$1</i>',
            '/(?<![\w_])_(?![\s_])([^_\n]+?)(?<!\s)_(?![\w_])/u' => '<i>$1</i>',
            '/~~(?!\s)(.+?)(?<!\s)~~/s' => '<s>$1</s>',
            '/\[([^\]\n]+)\]\((https?:\/\/[^\s)]+)\)/' => '<a href="$2">$1</a>',
        ];
        foreach ($rules as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }

        $text = preg_replace_callback('/\x00(\d+)\x00/', static fn(array $m): string => $codeBlocks[(int) $m[1]] ?? '', $text) ?? $text;

        return trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? $text);
    }

    /**
     * Sends a voice message (OGG/Opus, MP3 or M4A file).
     */
    public function sendVoice(int $chatId, ?int $threadId, string $filePath, string $caption = '', int $duration = 0, ?int $replyTo = null): int
    {
        $mime = str_ends_with($filePath, '.ogg') ? 'audio/ogg' : 'audio/mpeg';
        $params = [
            'chat_id' => $chatId,
            'voice' => new \CURLFile($filePath, $mime, basename($filePath)),
        ];
        if ($threadId !== null) {
            $params['message_thread_id'] = $threadId;
        }
        if ($caption !== '') {
            $params['caption'] = mb_substr($caption, 0, 1000);
        }
        if ($duration > 0) {
            $params['duration'] = $duration;
        }
        if ($replyTo !== null) {
            $params['reply_parameters'] = json_encode(['message_id' => $replyTo, 'allow_sending_without_reply' => true]);
        }

        $result = $this->call('sendVoice', $params, 120);

        return (int) ($result['message_id'] ?? 0);
    }

    public function createTopic(int $chatId, string $name): int
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
        if (mb_strlen($name) > 120) {
            $name = mb_substr($name, 0, 117) . '…';
        }
        $result = $this->call('createForumTopic', [
            'chat_id' => $chatId,
            'name' => $name !== '' ? $name : 'Совет',
            'icon_color' => 7322096,
        ]);

        return (int) ($result['message_thread_id'] ?? 0);
    }

    public function answerCallback(string $callbackId, string $text = ''): void
    {
        try {
            $this->call('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => mb_substr($text, 0, 190)]);
        } catch (\Throwable) {
            // A late answer is harmless
        }
    }

    public function sendChatAction(int $chatId, ?int $threadId, string $action = 'typing'): void
    {
        try {
            $params = ['chat_id' => $chatId, 'action' => $action];
            if ($threadId !== null) {
                $params['message_thread_id'] = $threadId;
            }
            $this->call('sendChatAction', $params, 8);
        } catch (\Throwable) {
            // Cosmetic only
        }
    }

    /**
     * Downloads a file sent by the user (voice message) into a local temp file.
     */
    public function downloadFile(string $fileId, string $targetPath): void
    {
        $file = $this->call('getFile', ['file_id' => $fileId]);
        $path = is_array($file) ? (string) ($file['file_path'] ?? '') : '';
        if ($path === '') {
            throw new \RuntimeException('Telegram getFile returned no path');
        }

        $ch = curl_init(self::API . '/file/bot' . $this->token . '/' . $path);
        if ($ch === false) {
            throw new \RuntimeException('Failed to initialize cURL for file download');
        }
        $fp = fopen($targetPath, 'wb');
        if ($fp === false) {
            throw new \RuntimeException('Cannot write ' . $targetPath);
        }
        curl_setopt_array($ch, [
            CURLOPT_FILE => $fp,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => true,
        ]);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        fclose($fp);

        if ($ok === false || $status !== 200 || filesize($targetPath) === 0) {
            throw new \RuntimeException('Telegram file download failed (HTTP ' . $status . ')');
        }
    }

    /**
     * Rough Markdown → plain text for the sendMessage fallback.
     */
    public static function markdownToPlain(string $markdown): string
    {
        $text = preg_replace('/^#{1,6}\s*/m', '', $markdown) ?? $markdown;
        $text = str_replace(['**', '__'], '', $text);
        $text = preg_replace('/(?<![\w*])\*(?!\s)([^*\n]+)\*(?!\w)/u', '$1', $text) ?? $text;
        $text = preg_replace('/`([^`]+)`/', '$1', $text) ?? $text;

        return trim($text);
    }

    /**
     * @return list<string>
     */
    public static function splitText(string $text, int $limit): array
    {
        $chunks = [];
        while (mb_strlen($text) > $limit) {
            $slice = mb_substr($text, 0, $limit);
            $cut = max((int) mb_strrpos($slice, "\n\n"), (int) mb_strrpos($slice, "\n"));
            if ($cut < $limit * 0.5) {
                $cut = (int) mb_strrpos($slice, ' ');
            }
            if ($cut < $limit * 0.3) {
                $cut = $limit;
            }
            $chunks[] = rtrim(mb_substr($text, 0, $cut));
            $text = ltrim(mb_substr($text, $cut));
        }
        if (trim($text) !== '') {
            $chunks[] = $text;
        }

        return $chunks;
    }
}
