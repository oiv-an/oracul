<?php

declare(strict_types=1);
namespace App\Service\Keys;

use App\Support\Env;

/**
 * Provider keys the current unit of work may use.
 *
 * - `ORACUL_KEYS_MODE=server` (default, self-hosted): each user's providers come from the
 *   encrypted vault (ProviderVault, «Провайдеры» panel). The optional env provider `env`
 *   (LLM_BASE_URL + LLM_API_KEY) is added for the local owner and for admins
 *   (ORACUL_ADMIN_TG_IDS); ORACUL_MODEL_FILTER (regex) limits which of its models may be called.
 * - `ORACUL_KEYS_MODE=browser` (public instance): admins use the server setup; every other user
 *   brings own keys. They live ONLY in the user's browser (localStorage) and come with each API
 *   request in the `X-Oracul-Keys` header (base64 JSON). They stay in the memory of that PHP
 *   process — never written to the DB, files or logs — and serve only the jobs of the same user,
 *   which run inside that user's own requests (`/api/pump`).
 *
 * Model refs are `providerId::model`; a plain model id is accepted only when exactly one provider
 * is configured. Endpoints must be one of the built-in HTTPS provider URLs or listed in
 * ORACUL_PROVIDER_URLS, so the server can never be pointed at itself or a private network.
 *
 * Settings JSON (header and vault):
 *   {"providers":[{"id":"or","name":"OpenRouter","base":"https://openrouter.ai/api/v1","key":"…","models":[]}],
 *    "tts":{"key":"…"}, "stt":{"base":"https://api.groq.com/openai/v1","key":"…","model":"whisper-large-v3-turbo"},
 *    "exa":"…", "parallel":"…"}
 */
final class KeyRing
{
    public const HEADER = 'X-Oracul-Keys';
    public const NO_KEYS = 'Добавьте свои ключи в разделе «Провайдеры»';
    private array $active = [];
    private array $browser = [];
    private int $owner = 0;
    private int $sender = 0;

    public function __construct(private ?ProviderVault $vault = null) {}

    public static function mode(): string
    {
        return Env::get('ORACUL_KEYS_MODE') === 'browser' ? 'browser' : 'server';
    }
    public static function isAdmin(int $id): bool
    {
        return in_array($id, Env::intList('ORACUL_ADMIN_TG_IDS'), true);
    }
    /** True when this user's AI work must use keys from their browser (browser mode, non-admin). */
    public static function requiresBrowser(int $id): bool
    {
        return self::mode() === 'browser' && !self::isAdmin($id);
    }
    public function usesServerKeys(): bool { return !self::requiresBrowser($this->owner); }
    public function hasBrowserKeysFor(int $id): bool { return $id === $this->sender && !empty($this->browser['providers']); }

    /**
     * Takes the keys a request brought in the X-Oracul-Keys header (base64 JSON). Only for users
     * who must use browser keys; invalid or oversized values leave them without keys. The legacy
     * single-provider `llm` object is accepted as provider `legacy`.
     */
    public function loadFromHeader(int $id, string $value): void
    {
        $this->sender = $id;
        $this->browser = [];
        if (!self::requiresBrowser($id) || strlen($value) > 16000) return;
        $data = json_decode((string)base64_decode($value, true), true, 16);
        if (!is_array($data)) return;
        if (isset($data['llm']) && is_array($data['llm'])) $data['providers'] = [['id'=>'legacy','name'=>'Legacy'] + $data['llm']];
        try { $this->browser = self::normalize($data); } catch (\InvalidArgumentException|\TypeError) {}
    }

    /**
     * Selects the keys for work done on behalf of this user (room owner, request user, Telegram
     * sender): the browser keys of the same request, or the user's vault settings plus the
     * optional env provider `env` (local owner and admins only).
     */
    public function useFor(int $id): void
    {
        $this->owner = $id;
        $this->active = [];
        if ($id < 1) return;
        if (self::requiresBrowser($id)) {
            if ($id === $this->sender) $this->active = $this->browser;
            return;
        }
        $this->active = $this->vault?->read($id) ?? [];
        if (Env::get('LLM_API_KEY') && Env::get('LLM_BASE_URL') && (\App\Service\AuthService::local() || self::isAdmin($id))) {
            $this->active['providers'][] = ['id'=>'env','name'=>'Server','base'=>rtrim(Env::get('LLM_BASE_URL'),'/'),'key'=>Env::get('LLM_API_KEY'),'models'=>[]];
        }
    }

    /**
     * Public HTTPS endpoints only: the built-in provider URLs or ORACUL_PROVIDER_URLS, so the
     * server can never be pointed at itself or a private network.
     */
    private static function endpoint(string $base): string
    {
        $base = rtrim(trim($base), '/');
        $allowed = ['https://openrouter.ai/api/v1','https://api.openai.com/v1','https://api.anthropic.com/v1','https://generativelanguage.googleapis.com/v1beta/openai','https://api.groq.com/openai/v1','https://api.x.ai/v1','https://api.deepseek.com/v1'];
        $extra = array_map('trim', explode(',', Env::get('ORACUL_PROVIDER_URLS')));
        if (!preg_match('~^https://[a-z0-9.-]+(?::[0-9]+)?(?:/[a-zA-Z0-9._/-]+)?$~D', $base) || !in_array($base, [...$allowed,...$extra], true)) {
            throw new \InvalidArgumentException('Адрес не разрешён. Добавьте HTTPS URL в ORACUL_PROVIDER_URLS.');
        }
        return $base;
    }

    /** A key (printable ASCII, 8-512 chars); an empty value keeps the stored one. */
    private static function secret(string $value, string $old = ''): string
    {
        if ($value === '' && $old !== '') return $old;
        if (!preg_match('/^[!-~]{8,512}$/D', $value)) throw new \InvalidArgumentException('Введите ключ для выбранного адреса');
        return $value;
    }

    /**
     * Validates provider settings from the UI or the header. A stored key is reused only while
     * the provider id and URL stay the same, so a changed URL needs the key entered again.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $old
     * @return array<string, mixed>
     */
    public static function normalize(array $input, array $old = []): array
    {
        $out = ['providers'=>[]];
        $prev = array_column($old['providers'] ?? [], null, 'id');
        $rows = $input['providers'] ?? [];
        if (!is_array($rows) || count($rows)>10) throw new \InvalidArgumentException('До 10 провайдеров');
        foreach ($rows as $row) {
            $id = $row['id'] ?? '';
            if (!preg_match('/^[a-zA-Z0-9_-]{1,36}$/D', $id) || $id==='env' || in_array($id,array_column($out['providers'],'id'),true)) throw new \InvalidArgumentException('Invalid provider ID');
            $name = mb_substr(trim($row['name'] ?? ''),0,48) ?: $id;
            $base = self::endpoint($row['base'] ?? '');
            $key = self::secret($row['key'] ?? '', ($prev[$id]['base'] ?? '') === $base ? $prev[$id]['key'] : '');
            $models = array_values(array_unique(array_slice($row['models'] ?? [],0,60)));
            foreach ($models as $model) if (!self::valid($model)) throw new \InvalidArgumentException('Invalid model ID');
            $out['providers'][] = compact('id','name','base','key','models');
        }
        foreach (['exa','parallel'] as $k) if (isset($input[$k])) $out[$k] = self::secret($input[$k],$old[$k] ?? '');
        if (isset($input['tts'])) $out['tts'] = ['key'=>self::secret($input['tts']['key'] ?? '',$old['tts']['key'] ?? '')];
        if (isset($input['stt'])) {
            $base = self::endpoint($input['stt']['base'] ?? '');
            $model = $input['stt']['model'] ?? '';
            if (!self::valid($model)) throw new \InvalidArgumentException('Invalid speech model');
            $key = self::secret($input['stt']['key'] ?? '', ($old['stt']['base'] ?? '') === $base ? $old['stt']['key'] : '');
            $out['stt'] = compact('base','key','model');
        }
        return $out;
    }

    /** A sane model id (OpenRouter `vendor/model`, `gpt-5`, ...); `::` is reserved for refs. */
    public static function valid(string $id): bool
    {
        return !str_contains($id,'::') && preg_match('#^[\w.:/@+-]{1,120}$#D',$id) === 1;
    }
    public function providers(): array { return $this->active['providers'] ?? []; }
    /**
     * Resolves a model ref `providerId::model` to its provider. A plain model id works only when
     * exactly one provider is configured. The provider's model list (when set) and, for the env
     * provider, ORACUL_MODEL_FILTER must allow the model.
     *
     * @return array{id: string, name: string, base: string, key: string, models: list<string>, model: string}
     * @throws MissingKeysException when no configured provider can serve the ref
     */
    public function route(string $ref): array
    {
        [$id,$model] = str_contains($ref,'::') ? explode('::',$ref,2) : [null,$ref];
        foreach ($this->providers() as $row) {
            if ($id === null && count($this->providers()) !== 1) break;
            if ($id !== null && $row['id'] !== $id) continue;
            if (!self::valid($model) || ($row['models'] && !in_array($model,$row['models'],true))) break;
            if ($row['id']==='env' && ($filter=Env::get('ORACUL_MODEL_FILTER')) !== '' && @preg_match('~'.$filter.'~D',$model)!==1) break;
            return $row + ['model'=>$model];
        }
        throw new MissingKeysException(self::NO_KEYS);
    }
    /** ElevenLabs TTS (host + key) when a TTS key is configured. */
    public function tts(): ?array { return isset($this->active['tts']) ? ['host'=>'https://api.elevenlabs.io']+$this->active['tts'] : null; }
    /** OpenAI-compatible speech-to-text endpoint (/audio/transcriptions), if configured. */
    public function stt(): array { return isset($this->active['stt']) ? [$this->active['stt']] : []; }
    public function exa(): string { return $this->active['exa'] ?? ''; }
    public function parallel(): string { return $this->active['parallel'] ?? ''; }
}
