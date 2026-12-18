<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Reads configuration from the environment (backend/.env is loaded by Symfony Dotenv).
 */
final class Env
{
    public static function get(string $name, string $default = ''): string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
        if ($value === false || $value === null || is_array($value)) {
            return $default;
        }
        $value = trim((string) $value);

        return $value === '' ? $default : $value;
    }

    public static function int(string $name, int $default = 0): int
    {
        $value = self::get($name);

        return preg_match('/^-?\d+$/', $value) ? (int) $value : $default;
    }

    public static function float(string $name, float $default = 0.0): float
    {
        $value = str_replace(',', '.', self::get($name));

        return is_numeric($value) ? (float) $value : $default;
    }

    public static function isDev(): bool
    {
        return self::get('APP_ENV', 'prod') === 'dev';
    }

    /**
     * Comma / space separated list of integers (e.g. ORACUL_ALLOWED_TG_IDS).
     *
     * @return list<int>
     */
    public static function intList(string $name): array
    {
        $parts = preg_split('/[\s,;]+/', self::get($name)) ?: [];
        $result = [];
        foreach ($parts as $part) {
            if (preg_match('/^-?\d+$/', $part)) {
                $result[] = (int) $part;
            }
        }

        return array_values(array_unique($result));
    }

    /**
     * Public base URL of the app without a trailing slash (links in Telegram, self-kicks).
     */
    public static function publicUrl(): string
    {
        return rtrim(self::get('ORACUL_PUBLIC_URL', 'http://127.0.0.1:8000'), '/');
    }
}
