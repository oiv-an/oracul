<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Support\Env;
use Psr\Log\LoggerInterface;

/**
 * Prices of everything the table spends money on (used by UsageMeter and the spending reports).
 *
 * - LLM: OpenRouter public price list (GET https://openrouter.ai/api/v1/models, no key), cached for
 *   24 h in var/billing; the last good copy is kept when OpenRouter is down, and a built-in table
 *   covers the very first run. The model id returned by the provider (`claude-opus-5-5`) is mapped
 *   to an OpenRouter id (`anthropic/claude-opus-5.5`); unknown ids fall back to the newest
 *   OpenRouter model of the same family.
 * - TTS / STT / web search: fixed rates from env (defaults = public list prices).
 * - Everything is multiplied by ORACUL_PRICE_MARKUP (default 1.0).
 */
final class PriceService
{
    private const SOURCE_URL = 'https://openrouter.ai/api/v1/models';
    private const TTL = 86400;
    private const RETRY_AFTER_FAILURE = 3600;

    /** USD per token [prompt, completion] — used until the first successful download. */
    private const BUILTIN = [
        'anthropic/claude-haiku-5.5' => [0.0000001, 0.0000005],
        'anthropic/claude-sonnet-5.5' => [0.000002, 0.00001],
        'anthropic/claude-opus-5.5' => [0.000004, 0.00002],
        'anthropic/claude-fable-5.2' => [0.000008, 0.00004],
        'google/gemini-4-carbon' => [0.000004, 0.00002],
        'openai/gpt-6.2-astra' => [0.000008, 0.00004],
        'openai/gpt-6.2-sol' => [0.000002, 0.00001],
        'openai/gpt-6.1-terra' => [0.000001, 0.000005],
        'openai/gpt-6-luna' => [0.0000001, 0.0000005],
    ];

    /** Manual overrides: proxy model id or route alias (lower case) → OpenRouter id. */
    private const OVERRIDES = [
        '1-fable' => 'anthropic/claude-fable-5.2',
    ];

    /** Unknown model and nothing similar in the list: priced like a mid-range model. */
    private const FALLBACK_PRICE = [0.000002, 0.00001];

    /** @var array<string, array{0: float, 1: float, 2: int}>|null OpenRouter id → [prompt, completion, created] */
    private ?array $catalog = null;

    /** @var array<string, string> cache of resolve() */
    private array $resolved = [];

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    public function markup(): float
    {
        return max(0.0, Env::float('ORACUL_PRICE_MARKUP', 1.0));
    }

    /**
     * @return array{cost: float, priced_as: string}
     */
    public function llm(string $model, string $alias, int $tokensIn, int $tokensOut): array
    {
        $id = $this->resolve($model, $alias);
        $catalog = $this->catalog();
        [$in, $out] = $id !== '' && isset($catalog[$id]) ? [$catalog[$id][0], $catalog[$id][1]] : self::FALLBACK_PRICE;

        return [
            'cost' => ($tokensIn * $in + $tokensOut * $out) * $this->markup(),
            'priced_as' => $id !== '' ? $id : 'fallback',
        ];
    }

    public function tts(int $chars): float
    {
        return $chars / 1000 * Env::float('ORACUL_RATE_TTS_PER_1K_CHARS', 0.08) * $this->markup();
    }

    public function stt(string $model, float $seconds): float
    {
        $perHour = str_contains(strtolower($model), 'gigaam')
            ? Env::float('ORACUL_RATE_STT_GIGAAM_PER_HOUR', 0.0)
            : Env::float('ORACUL_RATE_STT_PER_HOUR', 0.20);

        return $seconds / 3600 * $perHour * $this->markup();
    }

    public function search(string $provider): float
    {
        $rate = match ($provider) {
            'exa' => Env::float('ORACUL_RATE_SEARCH_EXA', 0.007),
            'parallel' => Env::float('ORACUL_RATE_SEARCH_PARALLEL', 0.001),
            default => 0.0,
        };

        return $rate * $this->markup();
    }

    /**
     * OpenRouter id for a model id returned by the proxy (or '' when nothing matches).
     */
    public function resolve(string $model, string $alias = ''): string
    {
        $key = strtolower(trim($model)) . '|' . strtolower(trim($alias));
        if (isset($this->resolved[$key])) {
            return $this->resolved[$key];
        }

        return $this->resolved[$key] = $this->doResolve(strtolower(trim($model)), strtolower(trim($alias)));
    }

    private function doResolve(string $model, string $alias): string
    {
        $catalog = $this->catalog();
        foreach ([$model, $alias] as $name) {
            if ($name !== '' && isset(self::OVERRIDES[$name]) && isset($catalog[self::OVERRIDES[$name]])) {
                return self::OVERRIDES[$name];
            }
        }

        // Exact: claude-opus-5-5 → anthropic/claude-opus-5.5; gpt-6.2-astra → openai/gpt-6.2-astra
        $base = (string) preg_replace('#^.*/#', '', $model);
        $base = (string) preg_replace('/-\d{8}$/', '', $base);
        $dotted = (string) preg_replace('/(?<=\d)-(?=\d)/', '.', $base);
        $family = self::family($base) ?: self::family($alias);
        $candidates = [];
        if (str_contains($model, '/')) {
            $candidates[] = $model;
        }
        if ($family !== '' && $base !== '') {
            $candidates[] = $family . '/' . $dotted;
            $candidates[] = $family . '/' . $base;
        }
        foreach ($candidates as $id) {
            if (isset($catalog[$id])) {
                return $id;
            }
        }

        // The newest model of the same line: words of the alias (gpt-astra) or of the model id (claude-opus)
        foreach ([(string) preg_replace('/^\d+-/', '', $alias), $base] as $name) {
            $words = array_values(array_filter(
                preg_split('/[-_.\s]+/', $name) ?: [],
                static fn(string $w): bool => $w !== '' && !ctype_digit($w) && !preg_match('/^\d/', $w)
            ));
            if ($words === []) {
                continue;
            }
            // Prefer the plain model (gpt-6.1-terra over gpt-6.1-terra-pro), then the newest one
            $best = '';
            $bestExtra = PHP_INT_MAX;
            $bestCreated = -1;
            foreach ($catalog as $id => $row) {
                if ($family !== '' && !str_starts_with($id, $family . '/')) {
                    continue;
                }
                $all = true;
                foreach ($words as $w) {
                    if (!str_contains($id, $w)) {
                        $all = false;
                        break;
                    }
                }
                if (!$all) {
                    continue;
                }
                $idWords = preg_split('/[-_.\s]+/', (string) preg_replace('#^.*/#', '', $id)) ?: [];
                $extra = 0;
                foreach ($idWords as $w) {
                    if ($w !== '' && !preg_match('/^\d/', $w) && !in_array($w, $words, true) && !in_array($w, ['gpt', 'claude', 'gemini'], true)) {
                        $extra++;
                    }
                }
                if ($extra < $bestExtra || ($extra === $bestExtra && $row[2] > $bestCreated)) {
                    $best = $id;
                    $bestExtra = $extra;
                    $bestCreated = $row[2];
                }
            }
            if ($best !== '') {
                return $best;
            }
        }

        $this->logger->warning('Oracul billing: no price for model, using the fallback price', ['model' => $model, 'alias' => $alias]);

        return '';
    }

    private static function family(string $name): string
    {
        $n = strtolower($name);
        return match (true) {
            $n === '' => '',
            (bool) preg_match('/claude|fable|opus|sonnet|haiku/', $n) => 'anthropic',
            (bool) preg_match('/gpt|astra|terra|luna|(^|-)sol($|-)|^o\d/', $n) => 'openai',
            (bool) preg_match('/gemini|gemma|carbon/', $n) => 'google',
            str_contains($n, 'deepseek') => 'deepseek',
            default => '',
        };
    }

    /**
     * @return array<string, array{0: float, 1: float, 2: int}>
     */
    private function catalog(): array
    {
        if ($this->catalog !== null) {
            return $this->catalog;
        }

        $file = dirname(__DIR__, 3) . '/var/billing/openrouter-models.json';
        $cached = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        $models = is_array($cached['models'] ?? null) ? $cached['models'] : [];
        $checkedAt = (int) ($cached['checked_at'] ?? 0);

        if ($models === [] || time() - $checkedAt > self::TTL) {
            $fresh = $this->download();
            if ($fresh !== null) {
                $models = $fresh;
                $checkedAt = time();
            } else {
                // Keep the last good copy; try again in an hour
                $checkedAt = time() - self::TTL + self::RETRY_AFTER_FAILURE;
            }
            if (!is_dir(dirname($file))) {
                @mkdir(dirname($file), 0775, true);
            }
            $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($tmp, json_encode(['checked_at' => $checkedAt, 'models' => $models])) !== false) {
                @rename($tmp, $file);
            }
        }

        $catalog = [];
        foreach ($models as $id => $row) {
            if (is_string($id) && is_array($row) && count($row) >= 2) {
                $catalog[$id] = [(float) $row[0], (float) $row[1], (int) ($row[2] ?? 0)];
            }
        }
        foreach (self::BUILTIN as $id => [$in, $out]) {
            $catalog[$id] ??= [$in, $out, 0];
        }

        return $this->catalog = $catalog;
    }

    /**
     * @return array<string, array{0: float, 1: float, 2: int}>|null
     */
    private function download(): ?array
    {
        $ch = curl_init(self::SOURCE_URL);
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);

        $decoded = is_string($raw) && $status >= 200 && $status < 300 ? json_decode($raw, true) : null;
        if (!is_array($decoded['data'] ?? null)) {
            $this->logger->warning('Oracul billing: OpenRouter price list is unavailable', ['status' => $status]);
            return null;
        }

        $models = [];
        foreach ($decoded['data'] as $row) {
            $id = strtolower(trim((string) ($row['id'] ?? '')));
            // Skip variants (`:batch`, `:free`, `:online`): the base id carries the list price
            if ($id === '' || str_contains($id, ':') || !is_array($row['pricing'] ?? null)) {
                continue;
            }
            $in = (float) ($row['pricing']['prompt'] ?? 0);
            $out = (float) ($row['pricing']['completion'] ?? 0);
            if ($in < 0 || $out < 0) {
                // OpenRouter marks routers with variable prices as -1
                continue;
            }
            $models[$id] = [$in, $out, (int) ($row['created'] ?? 0)];
        }

        return $models !== [] ? $models : null;
    }
}
