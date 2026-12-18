<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * Rooms (one council discussion each) and their messages.
 *
 * All timestamps are written by PHP in UTC (never NOW() in SQL), so comparisons are
 * independent of the MySQL session time zone.
 * Every change of a room or of one of its messages bumps `oracul_room.version`, which lets
 * the WebApp poll cheaply («nothing changed since version N»).
 */
final class RoomRepository
{
    public function __construct(
        private readonly Connection $db,
    ) {}

    public static function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.v');
    }

    public static function at(float $secondsFromNow): string
    {
        $ts = microtime(true) + $secondsFromNow;
        $dt = \DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $ts));
        if ($dt === false) {
            return self::now();
        }

        return $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }

    public function connection(): Connection
    {
        return $this->db;
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function transactional(callable $fn): mixed
    {
        return $this->db->transactional(static fn() => $fn());
    }

    // ------------------------------------------------------------------ rooms

    /**
     * @param list<array<string, mixed>> $seats
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    public function createRoom(int $ownerTgId, string $question, array $seats, array $settings, array $state, string $status = 'idle', int $round = 1, ?string $uid = null): array
    {
        $now = self::now();
        $uid ??= 'r_' . bin2hex(random_bytes(8));
        $this->db->insert('oracul_room', [
            'uid' => $uid,
            'owner_tg_id' => $ownerTgId,
            'question' => $question,
            'seats' => self::json($seats),
            'settings' => self::json($settings),
            'state' => self::json($state),
            'status' => $status,
            'current_round' => $round,
            'run_id' => 0,
            'version' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $room = $this->findById((int) $this->db->lastInsertId());
        if ($room === null) {
            throw new \RuntimeException('Room was not created');
        }

        return $room;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM oracul_room WHERE id = ?', [$id]);

        return $row === false ? null : $this->hydrateRoom($row);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByUid(string $uid): ?array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM oracul_room WHERE uid = ?', [$uid]);

        return $row === false ? null : $this->hydrateRoom($row);
    }

    /**
     * Row lock for a state change; must be called inside a transaction.
     *
     * @return array<string, mixed>|null
     */
    public function lockById(int $id): ?array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM oracul_room WHERE id = ? FOR UPDATE', [$id]);

        return $row === false ? null : $this->hydrateRoom($row);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByThread(int $ownerTgId, int $threadId): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT * FROM oracul_room WHERE owner_tg_id = ? AND tg_thread_id = ? ORDER BY id DESC LIMIT 1',
            [$ownerTgId, $threadId]
        );

        return $row === false ? null : $this->hydrateRoom($row);
    }

    /**
     * Short room list for the history panel (no messages).
     *
     * @return list<array<string, mixed>>
     */
    public function listByOwner(int $ownerTgId, int $limit = 200): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT r.id, r.uid, r.question, r.seats, r.status, r.current_round, r.tg_thread_id, r.version, r.created_at, r.updated_at,
                    (SELECT COUNT(*) FROM oracul_message m WHERE m.room_id = r.id AND m.role IN (\'seat\', \'oracle\')) AS speeches
             FROM oracul_room r
             WHERE r.owner_tg_id = ?
             ORDER BY r.updated_at DESC
             LIMIT ' . max(1, min(500, $limit)),
            [$ownerTgId]
        );

        $result = [];
        foreach ($rows as $row) {
            $seats = self::decode($row['seats']);
            $names = [];
            foreach ($seats as $seat) {
                if (is_array($seat) && is_array($seat['persona'] ?? null)) {
                    $names[] = (string) ($seat['persona']['name'] ?? '');
                }
            }
            $result[] = [
                'uid' => (string) $row['uid'],
                'question' => (string) $row['question'],
                'seat_names' => array_values(array_filter($names)),
                'status' => (string) $row['status'],
                'current_round' => (int) $row['current_round'],
                'has_topic' => $row['tg_thread_id'] !== null,
                'speeches' => (int) $row['speeches'],
                'version' => (int) $row['version'],
                'created_at' => self::toMs((string) $row['created_at']),
                'updated_at' => self::toMs((string) $row['updated_at']),
            ];
        }

        return $result;
    }

    /**
     * Writes the mutable part of a room and bumps its version.
     *
     * @param array<string, mixed> $room
     */
    public function saveRoom(array $room): void
    {
        $this->db->executeStatement(
            'UPDATE oracul_room
             SET question = ?, seats = ?, settings = ?, state = ?, status = ?, current_round = ?, run_id = ?, tg_thread_id = ?,
                 version = version + 1, updated_at = ?
             WHERE id = ?',
            [
                (string) $room['question'],
                self::json($room['seats'] ?? []),
                self::json($room['settings'] ?? []),
                self::json($room['state'] ?? []),
                (string) $room['status'],
                (int) $room['current_round'],
                (int) $room['run_id'],
                $room['tg_thread_id'] ?? null,
                self::now(),
                (int) $room['id'],
            ]
        );
    }

    public function touch(int $roomId): void
    {
        $this->db->executeStatement(
            'UPDATE oracul_room SET version = version + 1, updated_at = ? WHERE id = ?',
            [self::now(), $roomId]
        );
    }

    /**
     * Keeps the original dates of an imported discussion.
     */
    public function setTimestamps(int $roomId, int $createdMs, int $updatedMs): void
    {
        $fmt = static fn(int $ms): string => gmdate('Y-m-d H:i:s', intdiv($ms, 1000)) . sprintf('.%03d', $ms % 1000);
        $this->db->executeStatement(
            'UPDATE oracul_room SET created_at = ?, updated_at = ? WHERE id = ?',
            [$fmt($createdMs), $fmt($updatedMs), $roomId]
        );
    }

    public function deleteRoom(int $roomId): void
    {
        $this->db->executeStatement('DELETE FROM oracul_message WHERE room_id = ?', [$roomId]);
        $this->db->executeStatement('DELETE FROM oracul_job WHERE room_id = ? AND status IN (\'pending\', \'failed\', \'done\', \'cancelled\')', [$roomId]);
        $this->db->executeStatement('DELETE FROM oracul_room WHERE id = ?', [$roomId]);
    }

    // --------------------------------------------------------------- messages

    /**
     * Appends one CouncilMessage (its `id` becomes the message uid) and bumps the room version.
     *
     * @param array<string, mixed> $msg
     * @param array<string, mixed> $columns extra columns (voice_status, tg_status, ...)
     * @return array<string, mixed> the stored message row (hydrated)
     */
    public function appendMessage(int $roomId, array $msg, array $columns = []): array
    {
        $uid = (string) ($msg['id'] ?? '');
        if ($uid === '') {
            $uid = 'msg_' . (int) (microtime(true) * 1000) . '_' . bin2hex(random_bytes(3));
            $msg['id'] = $uid;
        }
        if (!isset($msg['created_at'])) {
            $msg['created_at'] = (int) (microtime(true) * 1000);
        }

        $this->db->insert('oracul_message', array_merge([
            'room_id' => $roomId,
            'uid' => $uid,
            'role' => (string) ($msg['role'] ?? 'seat'),
            'visibility' => ($msg['visibility'] ?? 'public') === 'private' ? 'private' : 'public',
            'payload' => self::json($msg),
            'voice_status' => 'none',
            'tg_status' => 'none',
            'created_at' => self::now(),
        ], $columns));

        $id = (int) $this->db->lastInsertId();
        $this->touch($roomId);

        $row = $this->findMessageById($id);
        if ($row === null) {
            throw new \RuntimeException('Message was not stored');
        }

        return $row;
    }

    /**
     * @return list<array<string, mixed>> hydrated rows in creation order
     */
    public function listMessages(int $roomId): array
    {
        $rows = $this->db->fetchAllAssociative('SELECT * FROM oracul_message WHERE room_id = ? ORDER BY id ASC', [$roomId]);

        return array_map(fn(array $row): array => $this->hydrateMessage($row), $rows);
    }

    /**
     * Payloads only (the CouncilMessage objects), creation order.
     *
     * @return list<array<string, mixed>>
     */
    public function listPayloads(int $roomId): array
    {
        return array_map(static fn(array $row): array => $row['payload'], $this->listMessages($roomId));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findMessageById(int $id): ?array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM oracul_message WHERE id = ?', [$id]);

        return $row === false ? null : $this->hydrateMessage($row);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findMessage(int $roomId, string $uid): ?array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM oracul_message WHERE room_id = ? AND uid = ?', [$roomId, $uid]);

        return $row === false ? null : $this->hydrateMessage($row);
    }

    /**
     * Message of a room that a Telegram message (text or voice) belongs to.
     *
     * @return array<string, mixed>|null
     */
    public function findMessageByTgId(int $roomId, int $tgMessageId): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT * FROM oracul_message WHERE room_id = ? AND (tg_message_id = ? OR tg_voice_message_id = ?) LIMIT 1',
            [$roomId, $tgMessageId, $tgMessageId]
        );

        return $row === false ? null : $this->hydrateMessage($row);
    }

    /**
     * @param array<string, mixed> $fields column => value (payload arrays are JSON-encoded)
     */
    public function updateMessage(int $messageId, array $fields, bool $touchRoom = true): void
    {
        if ($fields === []) {
            return;
        }
        if (isset($fields['payload']) && is_array($fields['payload'])) {
            $fields['payload'] = self::json($fields['payload']);
        }
        $this->db->update('oracul_message', $fields, ['id' => $messageId]);

        if ($touchRoom) {
            $roomId = $this->db->fetchOne('SELECT room_id FROM oracul_message WHERE id = ?', [$messageId]);
            if ($roomId !== false) {
                $this->touch((int) $roomId);
            }
        }
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrateRoom(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'uid' => (string) $row['uid'],
            'owner_tg_id' => (int) $row['owner_tg_id'],
            'question' => (string) $row['question'],
            'seats' => self::decode($row['seats']),
            'settings' => self::decode($row['settings']),
            'state' => self::decode($row['state']),
            'status' => (string) $row['status'],
            'current_round' => (int) $row['current_round'],
            'run_id' => (int) $row['run_id'],
            'tg_thread_id' => $row['tg_thread_id'] !== null ? (int) $row['tg_thread_id'] : null,
            'version' => (int) $row['version'],
            'created_at' => self::toMs((string) $row['created_at']),
            'updated_at' => self::toMs((string) $row['updated_at']),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrateMessage(array $row): array
    {
        return [
            'db_id' => (int) $row['id'],
            'room_id' => (int) $row['room_id'],
            'uid' => (string) $row['uid'],
            'role' => (string) $row['role'],
            'visibility' => (string) $row['visibility'],
            'payload' => self::decode($row['payload']),
            'voice_status' => (string) $row['voice_status'],
            'tg_status' => (string) $row['tg_status'],
            'tg_message_id' => $row['tg_message_id'] !== null ? (int) $row['tg_message_id'] : null,
            'tg_voice_message_id' => $row['tg_voice_message_id'] !== null ? (int) $row['tg_voice_message_id'] : null,
        ];
    }

    /**
     * @return array<mixed>
     */
    public static function decode(mixed $json): array
    {
        if (!is_string($json) || $json === '') {
            return [];
        }
        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : [];
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public static function toMs(string $datetime): int
    {
        try {
            $dt = new \DateTimeImmutable($datetime, new \DateTimeZone('UTC'));

            return (int) $dt->format('Uv');
        } catch (\Exception) {
            return 0;
        }
    }
}
