<?php

declare(strict_types=1);

namespace App\Repository;

use App\Service\Keys\KeyRing;
use App\Support\Env;
use Doctrine\DBAL\Connection;

/**
 * MySQL job queue that drives the server engine. No daemons or supervisor: a request writes to
 * the DB and works the queue, and the tick loop / cron (oracul:tick) picks up the rest.
 *
 * Lanes:
 * - ''            — fully parallel;
 * - 'mutex:<x>'   — at most one running job of the lane at a time (TTS: upstream rejects parallel clips);
 * - anything else — strict order: a job waits until every earlier job of its lane is finished
 *                   (Telegram delivery per room: text, voice, next text...).
 */
final class JobQueue
{
    private const STALE_RUNNING_SECONDS = 420;

    /**
     * Jobs that call AI providers. With `ORACUL_KEYS_MODE=browser` such jobs of a user who brings
     * own keys run only in his pump (his keys live in his browser); server workers skip them.
     */
    public const AI_TYPES = ['stage1_seat', 'discussion_bid', 'discussion_turn', 'reply_turn', 'summary_seat', 'synthesis', 'tts'];

    /**
     * SQL condition (on `j` = oracul_job, `r` = oracul_room) limiting the jobs a worker may take.
     * $owner null = a server worker (cron, kicks, webhook); an id = the pump of that user.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    private function scope(?int $owner): array
    {
        $types = "'" . implode("','", self::AI_TYPES) . "'";
        if ($owner !== null) {
            return ["j.type IN ($types) AND r.owner_tg_id = ?", [$owner]];
        }
        if (KeyRing::mode() !== 'browser') {
            return ['1 = 1', []];
        }
        $admins = Env::intList('ORACUL_ADMIN_TG_IDS') ?: [0];

        return ["(j.type NOT IN ($types) OR j.room_id IS NULL OR r.owner_tg_id IN (" . implode(',', array_map('intval', $admins)) . '))', []];
    }

    public function __construct(
        private readonly Connection $db,
    ) {}

    /**
     * @param array<string, mixed> $payload
     */
    public function enqueue(
        string $type,
        ?int $roomId,
        array $payload = [],
        string $lane = '',
        int $runId = 0,
        float $delaySeconds = 0.0,
        int $priority = 0,
        int $maxAttempts = 3,
    ): int {
        $now = RoomRepository::now();
        $this->db->insert('oracul_job', [
            'room_id' => $roomId,
            'run_id' => $runId,
            'type' => $type,
            'lane' => $lane,
            'payload' => RoomRepository::json($payload),
            'status' => 'pending',
            'priority' => $priority,
            'attempts' => 0,
            'max_attempts' => max(1, $maxAttempts),
            'run_after' => $delaySeconds > 0 ? RoomRepository::at($delaySeconds) : $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * Takes one ready job (status → running, attempts + 1) or returns null.
     *
     * @param int|null $owner null = server worker; a Telegram id = that user's pump (browser keys)
     * @return array<string, mixed>|null
     */
    public function claim(int $maxRunning, ?int $owner = null): ?array
    {
        // Parallel workers may collide on InnoDB locks; a deadlock is a normal retry, not a crash
        for ($attempt = 1;; $attempt++) {
            try {
                return $this->claimOnce($maxRunning, $owner);
            } catch (\Doctrine\DBAL\Exception\DeadlockException | \Doctrine\DBAL\Exception\LockWaitTimeoutException $e) {
                if ($attempt >= 3) {
                    return null;
                }
                usleep(random_int(20_000, 120_000));
            }
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function claimOnce(int $maxRunning, ?int $owner): ?array
    {
        return $this->db->transactional(function () use ($maxRunning, $owner): ?array {
            // Server workers share the global limit; a user's pump has its own slots
            if ($owner === null) {
                $running = (int) $this->db->fetchOne("SELECT COUNT(*) FROM oracul_job WHERE status = 'running'");
                if ($running >= $maxRunning) {
                    return null;
                }
            }

            $now = RoomRepository::now();
            [$where, $params] = $this->scope($owner);
            // Two steps: prod is MariaDB 10.11, which has no `FOR UPDATE OF <table>`.
            // 1) pick candidate ids with the room scope (no lock), 2) lock only job rows.
            $ids = $this->db->fetchFirstColumn(
                "SELECT j.id FROM oracul_job j
                 LEFT JOIN oracul_room r ON r.id = j.room_id
                 WHERE j.status = 'pending' AND j.run_after <= ? AND $where
                 ORDER BY j.priority DESC, j.id ASC
                 LIMIT 25",
                [$now, ...$params]
            );
            if ($ids === []) {
                return null;
            }
            $ids = array_map('intval', $ids);
            $candidates = $this->db->fetchAllAssociative(
                "SELECT * FROM oracul_job
                 WHERE id IN (" . implode(',', $ids) . ") AND status = 'pending'
                 ORDER BY priority DESC, id ASC
                 FOR UPDATE SKIP LOCKED"
            );

            foreach ($candidates as $job) {
                $lane = (string) $job['lane'];
                if ($lane !== '' && $this->laneBusy($lane, (int) $job['id'])) {
                    continue;
                }

                $this->db->executeStatement(
                    "UPDATE oracul_job SET status = 'running', attempts = attempts + 1, locked_at = ?, updated_at = ? WHERE id = ?",
                    [$now, $now, (int) $job['id']]
                );

                return $this->hydrate($job, 1);
            }

            return null;
        });
    }

    private function laneBusy(string $lane, int $jobId): bool
    {
        if (str_starts_with($lane, 'mutex:')) {
            $busy = $this->db->fetchOne(
                "SELECT 1 FROM oracul_job WHERE lane = ? AND status = 'running' AND id <> ? LIMIT 1",
                [$lane, $jobId]
            );

            return $busy !== false;
        }

        $busy = $this->db->fetchOne(
            "SELECT 1 FROM oracul_job WHERE lane = ? AND id < ? AND status IN ('pending', 'running') LIMIT 1",
            [$lane, $jobId]
        );

        return $busy !== false;
    }

    public function complete(int $jobId): void
    {
        $this->db->executeStatement(
            "UPDATE oracul_job SET status = 'done', locked_at = NULL, updated_at = ? WHERE id = ?",
            [RoomRepository::now(), $jobId]
        );
    }

    /**
     * A failed attempt: retried with a backoff while attempts remain, then marked failed.
     *
     * @param array<string, mixed> $job
     */
    public function fail(array $job, string $error, ?float $retryDelay = null): void
    {
        $attempts = (int) $job['attempts'];
        $final = $attempts >= (int) $job['max_attempts'];
        $delay = $retryDelay ?? [3.0, 8.0, 20.0, 45.0][min(3, max(0, $attempts - 1))];

        $this->db->executeStatement(
            'UPDATE oracul_job SET status = ?, run_after = ?, locked_at = NULL, last_error = ?, updated_at = ? WHERE id = ?',
            [
                $final ? 'failed' : 'pending',
                RoomRepository::at($final ? 0 : $delay),
                mb_substr($error, 0, 2000),
                RoomRepository::now(),
                (int) $job['id'],
            ]
        );
    }

    /**
     * Puts a running job back without spending an attempt (e.g. delivery waits for its voice clip).
     *
     * @param array<string, mixed>|null $payload new payload, null keeps the old one
     */
    public function reschedule(int $jobId, float $delaySeconds, ?array $payload = null): void
    {
        $now = RoomRepository::now();
        if ($payload !== null) {
            $this->db->executeStatement(
                "UPDATE oracul_job SET status = 'pending', attempts = GREATEST(attempts - 1, 0), run_after = ?, locked_at = NULL, payload = ?, updated_at = ? WHERE id = ?",
                [RoomRepository::at($delaySeconds), RoomRepository::json($payload), $now, $jobId]
            );

            return;
        }

        $this->db->executeStatement(
            "UPDATE oracul_job SET status = 'pending', attempts = GREATEST(attempts - 1, 0), run_after = ?, locked_at = NULL, updated_at = ? WHERE id = ?",
            [RoomRepository::at($delaySeconds), $now, $jobId]
        );
    }

    /**
     * Cancels the waiting engine jobs of a room (Stop). Telegram delivery and TTS keep going,
     * so everything already said still reaches the topic.
     */
    public function cancelRoomEngineJobs(int $roomId): void
    {
        $this->db->executeStatement(
            "UPDATE oracul_job SET status = 'cancelled', updated_at = ?
             WHERE room_id = ? AND status = 'pending'
               AND type IN ('stage1_seat', 'discussion_bid', 'discussion_turn', 'summary_seat', 'synthesis')",
            [RoomRepository::now(), $roomId]
        );
    }

    /**
     * Seconds until the nearest pending job scheduled in the future, null when there is none.
     * (Jobs that are already due but blocked by their lane are not counted.)
     */
    public function secondsToNextJob(?int $owner = null): ?float
    {
        [$where, $params] = $this->scope($owner);
        $next = $this->db->fetchOne(
            "SELECT MIN(j.run_after) FROM oracul_job j LEFT JOIN oracul_room r ON r.id = j.room_id
             WHERE j.status = 'pending' AND j.run_after > ? AND $where",
            [RoomRepository::now(), ...$params]
        );
        if (!is_string($next) || $next === '') {
            return null;
        }

        $ms = RoomRepository::toMs($next);

        return max(0.0, ($ms / 1000) - microtime(true));
    }

    public function countRunning(): int
    {
        return (int) $this->db->fetchOne("SELECT COUNT(*) FROM oracul_job WHERE status = 'running'");
    }

    /**
     * Jobs stuck in "running" (the PHP process died) go back to the queue. A job that already
     * used all attempts is claimed once more and the runner calls its final-failure handler,
     * so the room never stays «running» forever.
     */
    public function resetStale(): int
    {
        return $this->db->executeStatement(
            "UPDATE oracul_job
             SET status = 'pending', locked_at = NULL,
                 last_error = CONCAT(COALESCE(last_error, ''), ' [stale reset]'), updated_at = ?
             WHERE status = 'running' AND locked_at < ?",
            [RoomRepository::now(), RoomRepository::at(-self::STALE_RUNNING_SECONDS)]
        );
    }

    /**
     * Jobs that are due now (some may still wait for their lane).
     */
    public function readyCount(?int $owner = null): int
    {
        [$where, $params] = $this->scope($owner);

        return (int) $this->db->fetchOne(
            "SELECT COUNT(*) FROM oracul_job j LEFT JOIN oracul_room r ON r.id = j.room_id
             WHERE j.status = 'pending' AND j.run_after <= ? AND $where",
            [RoomRepository::now(), ...$params]
        );
    }

    /**
     * AI jobs of a user's rooms that are waiting or running (the page keeps pumping while > 0).
     */
    public function pendingAiJobs(int $owner): int
    {
        $types = "'" . implode("','", self::AI_TYPES) . "'";

        return (int) $this->db->fetchOne(
            "SELECT COUNT(*) FROM oracul_job j JOIN oracul_room r ON r.id = j.room_id
             WHERE j.status IN ('pending', 'running') AND j.type IN ($types) AND r.owner_tg_id = ?",
            [$owner]
        );
    }

    public function markFailed(int $jobId, string $error): void
    {
        $this->db->executeStatement(
            "UPDATE oracul_job SET status = 'failed', locked_at = NULL, last_error = ?, updated_at = ? WHERE id = ?",
            [mb_substr($error, 0, 2000), RoomRepository::now(), $jobId]
        );
    }

    public function purgeOld(int $days = 7): int
    {
        return $this->db->executeStatement(
            "DELETE FROM oracul_job WHERE status IN ('done', 'cancelled', 'failed') AND updated_at < ?",
            [RoomRepository::at(-86400 * $days)]
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrate(array $row, int $attemptBump = 0): array
    {
        return [
            'id' => (int) $row['id'],
            'room_id' => $row['room_id'] !== null ? (int) $row['room_id'] : null,
            'run_id' => (int) $row['run_id'],
            'type' => (string) $row['type'],
            'lane' => (string) $row['lane'],
            'payload' => RoomRepository::decode($row['payload']),
            'attempts' => (int) $row['attempts'] + $attemptBump,
            'max_attempts' => (int) $row['max_attempts'],
        ];
    }
}
