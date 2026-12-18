<?php

declare(strict_types=1);

namespace App\Engine;

use App\Repository\JobQueue;
use App\Service\Billing\UsageMeter;
use App\Service\Keys\KeyRing;
use App\Support\Env;
use Psr\Log\LoggerInterface;

/**
 * Claims and runs jobs until the queue is empty or the time budget is spent.
 * Runs inside web requests (after the response is sent) and in the minute cron — never as a daemon.
 */
final class JobRunner
{
    /** Telegram id whose pump this process is (browser keys), null = a server worker. */
    private ?int $owner = null;

    public function __construct(
        private readonly JobQueue $jobs,
        private readonly CouncilJobs $councilJobs,
        private readonly TelegramJobs $telegramJobs,
        private readonly TelegramBot $telegramBot,
        private readonly EngineKicker $kicker,
        private readonly LoggerInterface $logger,
        private readonly UsageMeter $meter,
        private readonly KeyRing $keys,
    ) {}

    /**
     * Parallel pump workers per user with own keys (each open page request is one).
     */
    public static function maxUserWorkers(): int
    {
        return max(1, min(6, Env::int('ORACUL_USER_WORKERS', 3)));
    }

    /**
     * Max parallel workers (PHP processes working the queue). Every worker holds one slot file
     * lock, so kicks never eat all PHP-FPM / dev-server workers needed for normal requests.
     */
    public static function maxWorkers(): int
    {
        return max(2, min(16, Env::int('ORACUL_MAX_WORKERS', 6)));
    }

    /**
     * @param float $budgetSeconds stop claiming new jobs after this many seconds
     * @param float $idleWaitSeconds when the queue is momentarily empty, keep polling this long
     *                               (a Telegram delivery waiting for its clip, a bid right after a turn)
     * @param int|null $owner null = server worker; a Telegram id = the pump of that user (his browser keys
     *                        are loaded in KeyRing and only his AI jobs are taken)
     * @return int jobs processed (-1 when all worker slots are busy)
     */
    public function work(float $budgetSeconds, float $idleWaitSeconds = 8.0, ?int $owner = null): int
    {
        @set_time_limit((int) ceil($budgetSeconds) + 300);
        ignore_user_abort(true);

        $this->owner = $owner;
        $slot = $owner === null
            ? $this->acquireSlot('worker_', self::maxWorkers())
            : $this->acquireSlot('user_' . $owner . '_', self::maxUserWorkers());
        if ($slot === null) {
            return -1;
        }

        try {
            return $this->loop($budgetSeconds, $idleWaitSeconds);
        } finally {
            flock($slot, LOCK_UN);
            fclose($slot);
        }
    }

    /**
     * @return resource|null
     */
    private function acquireSlot(string $prefix, int $max)
    {
        $dir = dirname(__DIR__, 2) . '/var/engine';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $start = random_int(0, $max - 1);
        for ($i = 0; $i < $max; $i++) {
            $fh = @fopen($dir . '/' . $prefix . (($start + $i) % $max) . '.lock', 'c');
            if ($fh === false) {
                continue;
            }
            if (flock($fh, LOCK_EX | LOCK_NB)) {
                return $fh;
            }
            fclose($fh);
        }

        return null;
    }

    private function loop(float $budgetSeconds, float $idleWaitSeconds): int
    {
        $maxRunning = self::maxWorkers();
        $deadline = microtime(true) + $budgetSeconds;
        $idleSince = null;
        $lastKick = 0.0;
        $done = 0;

        while (microtime(true) < $deadline) {
            $job = $this->jobs->claim($maxRunning, $this->owner);
            if ($job === null) {
                // Jobs blocked by their lane are picked up by the worker that holds the lane
                $idleSince ??= microtime(true);
                $next = $this->jobs->secondsToNextJob($this->owner);
                $hasSoonJob = $next !== null && $next <= 6.0;
                if (!$hasSoonJob && microtime(true) - $idleSince >= $idleWaitSeconds) {
                    break;
                }
                usleep((int) (1_000_000 * min(1.0, max(0.25, $next ?? 0.5))));
                continue;
            }
            $idleSince = null;

            // More ready work than this worker can take: wake another server worker (at most every 3 s).
            // A user's pump never kicks: his parallel workers are his own page requests.
            if ($this->owner === null && microtime(true) - $lastKick > 3.0 && $this->jobs->readyCount() > 0 && $this->jobs->countRunning() < $maxRunning) {
                $lastKick = microtime(true);
                $this->kicker->kick(1);
            }

            $this->execute($job);
            $done++;
        }

        return $done;
    }

    /**
     * @param array<string, mixed> $job
     */
    public function execute(array $job): void
    {
        $id = (int) $job['id'];

        // Re-claimed after a crash with no attempts left: only the final-failure handler runs
        if ((int) $job['attempts'] > (int) $job['max_attempts']) {
            $this->finalFailure($job, 'процесс прервался');
            $this->jobs->markFailed($id, 'attempts exhausted after a crash');
            return;
        }

        // Billing: the room owner pays for a room job; a Telegram update sets its sender itself
        $roomId = (int) ($job['room_id'] ?? 0);
        if ($roomId > 0) {
            $this->meter->beginRoom($roomId);
        } else {
            $this->meter->begin(0);
        }
        // Keys: the room owner's (server keys, or his browser keys inside his pump)
        try {
            $this->keys->useFor($this->meter->currentTgId());
            $this->dispatch($job);
            $this->jobs->complete($id);
        } catch (RetryLater $e) {
            $this->jobs->reschedule($id, $e->delaySeconds, $e->payload);
        } catch (\Throwable $e) {
            $reason = Messages::shortError($e);
            $this->logger->warning('Oracul job failed', [
                'job' => $id,
                'type' => $job['type'],
                'attempt' => $job['attempts'],
                'error' => $e->getMessage(),
            ]);
            $permanent = $e instanceof \InvalidArgumentException
                || ($e instanceof \App\Service\TelegramException && $e->isPermanent());
            if ($permanent || (int) $job['attempts'] >= (int) $job['max_attempts']) {
                $this->jobs->markFailed($id, $e->getMessage());
                $this->finalFailure($job, $reason);
            } else {
                $this->jobs->fail($job, $e->getMessage());
            }
        } finally {
            // A failed attempt still spent real money (tokens, searches): it is charged too
            $this->meter->flush();
        }
    }

    /**
     * @param array<string, mixed> $job
     */
    private function dispatch(array $job): void
    {
        $type = (string) $job['type'];
        if (in_array($type, CouncilJobs::TYPES, true)) {
            $this->councilJobs->run($job);
        } elseif (in_array($type, TelegramJobs::TYPES, true)) {
            $this->telegramJobs->run($job);
        } elseif ($type === 'tg_update') {
            $this->telegramBot->run($job);
        } else {
            throw new \InvalidArgumentException('Unknown job type ' . $type);
        }
    }

    /**
     * @param array<string, mixed> $job
     */
    private function finalFailure(array $job, string $reason): void
    {
        try {
            $type = (string) $job['type'];
            if (in_array($type, CouncilJobs::TYPES, true)) {
                $this->councilJobs->onFinalFailure($job, $reason);
            } elseif (in_array($type, TelegramJobs::TYPES, true)) {
                $this->telegramJobs->onFinalFailure($job, $reason);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Oracul final-failure handler crashed', ['job' => $job['id'], 'error' => $e->getMessage()]);
        }
    }
}
