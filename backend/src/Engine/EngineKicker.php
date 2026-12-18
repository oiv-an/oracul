<?php

declare(strict_types=1);

namespace App\Engine;

use App\Support\Env;

/**
 * Starts extra engine workers without any daemon: fire-and-forget HTTP requests to
 * /api/engine/tick. Each such request answers at once and keeps working on the queue after
 * the response (kernel.terminate), so parallel jobs (Stage 1 seats, summaries) run in parallel
 * PHP workers. The minute cron (`oracul:tick`) is the safety net.
 */
final class EngineKicker
{
    private const MAX_KICKS_PER_CALL = 6;

    public static function secret(): string
    {
        if (strlen(Env::get('APP_SECRET')) < 32) throw new \RuntimeException('Set APP_SECRET');
        return hash_hmac('sha256', 'oracul-engine', Env::get('APP_SECRET'));
    }

    public static function url(): string
    {
        return rtrim(Env::get('ORACUL_ENGINE_URL', Env::publicUrl()), '/') . '/api/engine/tick';
    }

    public function kick(int $count = 1): void
    {
        $count = max(0, min(self::MAX_KICKS_PER_CALL, $count));
        if ($count === 0 || Env::get('ORACUL_ENGINE_KICKS', 'on') === 'off') {
            return;
        }

        $mh = curl_multi_init();
        $handles = [];
        for ($i = 0; $i < $count; $i++) {
            $ch = curl_init(self::url());
            if ($ch === false) {
                continue;
            }
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => '{}',
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_NOSIGNAL => true,
                CURLOPT_CONNECTTIMEOUT_MS => 1500,
                CURLOPT_TIMEOUT_MS => 2500,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'X-Oracul-Engine: ' . self::secret(),
                ],
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[] = $ch;
        }

        do {
            $status = curl_multi_exec($mh, $active);
            if ($active) {
                curl_multi_select($mh, 0.3);
            }
        } while ($active && $status === CURLM_OK);

        foreach ($handles as $ch) {
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
    }
}
