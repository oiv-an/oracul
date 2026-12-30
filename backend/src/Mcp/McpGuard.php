<?php

declare(strict_types=1);

namespace App\Mcp;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Brute-force guard for /mcp: three wrong keys from one IP close /mcp for that IP for 24 hours, even with the right key.
 * One more wrong key after that, during the block or after it, bans the IP permanently.
 * A right key from an address that is not blocked clears its history. Only the MCP endpoint is affected.
 */
final class McpGuard
{
    private const MAX_FAILURES = 3;
    private const PERIOD_S = 86400;

    private readonly string $file;

    public function __construct(
        #[Autowire('%env(default::DATA_DIR)%')] ?string $dataDir = null,
        #[Autowire('%kernel.project_dir%')] string $projectDir = '',
    ) {
        $base = is_string($dataDir) && trim($dataDir) !== '' ? trim($dataDir) : rtrim($projectDir, '/') . '/var/data';
        $this->file = rtrim($base, '/') . '/mcp/blocks.json';
    }

    public function isBlocked(string $ip): bool
    {
        return self::active($this->read()[self::key($ip)] ?? []);
    }

    public function isBanned(string $ip): bool
    {
        return !empty($this->read()[self::key($ip)]['banned']);
    }

    public function fail(string $ip): bool
    {
        return $this->update(static function (array $all) use ($ip): array {
            $key = self::key($ip);
            $entry = $all[$key] ?? ['failures' => 0];
            $entry['failures']++;
            $entry['last_at'] = time();
            if (isset($entry['blocked_at'])) {
                $entry['banned'] = true;
            } elseif ($entry['failures'] >= self::MAX_FAILURES) {
                $entry['blocked_at'] = time();
            }
            $all[$key] = $entry;

            return [$all, self::active($entry)];
        });
    }

    public function success(string $ip): void
    {
        $key = self::key($ip);
        if (isset($this->read()[$key])) {
            $this->update(static function (array $all) use ($key): array {
                unset($all[$key]);

                return [$all, false];
            });
        }
    }

    /** @param array<string, mixed> $entry */
    private static function active(array $entry): bool
    {
        return !empty($entry['banned']) || (isset($entry['blocked_at']) && time() - $entry['blocked_at'] < self::PERIOD_S);
    }

    /** @return array<string, array<string, mixed>> */
    private function read(): array
    {
        if (!is_file($this->file)) {
            return [];
        }
        $h = fopen($this->file, 'r');
        if ($h === false) {
            throw new \RuntimeException('MCP block list is not readable');
        }
        flock($h, LOCK_SH);
        $all = json_decode((string) stream_get_contents($h), true);
        fclose($h);

        return is_array($all) ? $all : [];
    }

    /** @param callable(array<string, mixed>): array{0: array<string, mixed>, 1: bool} $change */
    private function update(callable $change): bool
    {
        $dir = dirname($this->file);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('MCP block list directory is not writable');
        }
        $h = fopen($this->file, 'c+');
        if ($h === false || !flock($h, LOCK_EX)) {
            throw new \RuntimeException('MCP block list is not writable');
        }
        $all = json_decode((string) stream_get_contents($h), true);
        $all = array_filter(is_array($all) ? $all : [], static fn(array $e) => isset($e['blocked_at']) || time() - $e['last_at'] < self::PERIOD_S);
        [$all, $result] = $change($all);
        rewind($h);
        ftruncate($h, 0);
        fwrite($h, (string) json_encode($all, JSON_PRETTY_PRINT | JSON_FORCE_OBJECT));
        fclose($h);

        return $result;
    }

    private static function key(string $ip): string
    {
        $bin = @inet_pton($ip);

        return $bin !== false && strlen($bin) === 16 ? inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64' : $ip;
    }
}
