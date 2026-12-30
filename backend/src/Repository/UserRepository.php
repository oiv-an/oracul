<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * Telegram users of Oracul and their personal defaults (voice mode, Telegram delivery, ...).
 */
final class UserRepository
{
    /** Defaults for a new user; new rooms copy them. */
    public const DEFAULT_SETTINGS = [
        // off | all | conclusions — server voiceover (Telegram voice messages + ready clips in the WebApp)
        'voice_mode' => 'all',
        'web_search' => true,
        // legacy (turn limit of the old bid loop), kept so old clients do not break
        'max_turns' => 0,
        // discussion cycles after the author's message: 0 = auto (4), at most 6
        'max_cycles' => 0,
        // deliver every public speech into the room's Telegram topic
        'telegram' => true,
    ];

    public function __construct(
        private readonly Connection $db,
    ) {}

    /**
     * Creates or refreshes a user from Telegram data.
     *
     * @param array<string, mixed> $tgUser Telegram User object (id, username, first_name)
     * @return array<string, mixed>
     */
    public function upsert(array $tgUser, bool $allowed): array
    {
        $tgId = (int) ($tgUser['id'] ?? 0);
        if ($tgId === 0) {
            throw new \InvalidArgumentException('Telegram user id is required');
        }

        $now = RoomRepository::now();
        $this->db->executeStatement(
            'INSERT INTO oracul_user (tg_id, username, first_name, allowed, settings, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               username = COALESCE(VALUES(username), username),
               first_name = COALESCE(VALUES(first_name), first_name),
               allowed = VALUES(allowed),
               updated_at = VALUES(updated_at)',
            [
                $tgId,
                self::nullable($tgUser['username'] ?? null, 64),
                self::nullable($tgUser['first_name'] ?? null, 128),
                $allowed ? 1 : 0,
                RoomRepository::json(self::DEFAULT_SETTINGS),
                $now,
                $now,
            ]
        );

        return $this->find($tgId) ?? throw new \RuntimeException('User was not stored');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $tgId): ?array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM oracul_user WHERE tg_id = ?', [$tgId]);
        if ($row === false) {
            return null;
        }

        return [
            'tg_id' => (int) $row['tg_id'],
            'username' => $row['username'] !== null ? (string) $row['username'] : null,
            'first_name' => $row['first_name'] !== null ? (string) $row['first_name'] : null,
            'allowed' => (bool) $row['allowed'],
            'settings' => array_merge(self::DEFAULT_SETTINGS, RoomRepository::decode($row['settings'])),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getSettings(int $tgId): array
    {
        return $this->find($tgId)['settings'] ?? self::DEFAULT_SETTINGS;
    }

    /**
     * @param array<string, mixed> $patch only known keys are kept
     * @return array<string, mixed> the merged settings
     */
    public function updateSettings(int $tgId, array $patch): array
    {
        $settings = array_merge($this->getSettings($tgId), self::sanitizeSettings($patch));
        $this->db->executeStatement(
            'UPDATE oracul_user SET settings = ?, updated_at = ? WHERE tg_id = ?',
            [RoomRepository::json($settings), RoomRepository::now(), $tgId]
        );

        return $settings;
    }

    /**
     * Keeps only known setting keys with valid values.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function sanitizeSettings(array $input): array
    {
        $out = [];
        if (isset($input['voice_mode']) && in_array($input['voice_mode'], ['off', 'all', 'conclusions'], true)) {
            $out['voice_mode'] = $input['voice_mode'];
        }
        if (array_key_exists('web_search', $input)) {
            $out['web_search'] = (bool) $input['web_search'];
        }
        if (array_key_exists('max_turns', $input)) {
            $out['max_turns'] = max(0, min(40, (int) $input['max_turns']));
        }
        if (array_key_exists('max_cycles', $input)) {
            $out['max_cycles'] = max(0, min(6, (int) $input['max_cycles']));
        }
        if (array_key_exists('telegram', $input)) {
            $out['telegram'] = (bool) $input['telegram'];
        }
        if (isset($input['oracle_model']) && is_string($input['oracle_model'])) {
            $out['oracle_model'] = mb_substr(trim($input['oracle_model']), 0, 128);
        }
        if (array_key_exists('oracle_reasoning_effort', $input)) {
            $out['oracle_reasoning_effort'] = \App\Service\ProxyClientService::sanitizeReasoningEffort($input['oracle_reasoning_effort']);
        }

        return $out;
    }

    private static function nullable(mixed $value, int $max): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return mb_substr(trim($value), 0, $max);
    }
}
