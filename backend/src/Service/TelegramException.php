<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Telegram Bot API error. Code = Telegram error_code (0 = network error).
 */
final class TelegramException extends \RuntimeException
{
    public function __construct(string $message, int $code, private readonly int $retryAfter = 0)
    {
        parent::__construct($message, $code);
    }

    /** Seconds Telegram asked to wait (flood control), 0 when not given. */
    public function retryAfter(): int
    {
        return $this->retryAfter;
    }

    /** The message / topic no longer exists or the user blocked the bot: retrying is pointless. */
    public function isPermanent(): bool
    {
        return in_array($this->getCode(), [400, 403], true);
    }
}
