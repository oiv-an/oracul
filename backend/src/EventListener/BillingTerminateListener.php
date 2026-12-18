<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Service\Billing\UsageMeter;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Writes what an HTTP request (voice recognition, a clip, a persona card) or a console command
 * spent and deducts it from the balance. Runs before EngineTerminateListener (priority 0),
 * so the request's own costs never mix with the jobs it works afterwards.
 */
#[AsEventListener(event: 'kernel.terminate', method: 'flush', priority: 100)]
#[AsEventListener(event: ConsoleEvents::TERMINATE, method: 'flush', priority: 100)]
final class BillingTerminateListener
{
    public function __construct(
        private readonly UsageMeter $meter,
    ) {}

    public function flush(): void
    {
        $this->meter->flush();
    }
}
