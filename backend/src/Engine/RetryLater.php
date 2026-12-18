<?php

declare(strict_types=1);

namespace App\Engine;

/**
 * Thrown by a job handler that cannot run yet (e.g. Telegram delivery waits for its voice clip,
 * Telegram flood control). The job goes back to the queue without spending an attempt.
 * An optional new payload is stored with it (e.g. when the wait started).
 */
final class RetryLater extends \RuntimeException
{
    /**
     * @param array<string, mixed>|null $payload
     */
    public function __construct(
        public readonly float $delaySeconds,
        string $reason = '',
        public readonly ?array $payload = null,
    ) {
        parent::__construct($reason !== '' ? $reason : 'retry later');
    }
}
