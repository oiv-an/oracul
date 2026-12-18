<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Engine\JobRunner;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Works the job queue AFTER the response has been sent (PHP-FPM: fastcgi_finish_request runs
 * before kernel.terminate), for requests that asked for it via the `oracul_engine_budget` attribute.
 * No daemon: the request that caused the work does it.
 */
#[AsEventListener(event: KernelEvents::TERMINATE)]
final class EngineTerminateListener
{
    public function __construct(
        private readonly JobRunner $runner,
    ) {}

    public function __invoke(TerminateEvent $event): void
    {
        $attributes = $event->getRequest()->attributes;
        $budget = $attributes->get('oracul_engine_budget');
        if (!is_float($budget) && !is_int($budget)) {
            return;
        }

        // A user's pump (/api/pump) works only his AI jobs with the keys his browser sent
        $owner = $attributes->get('oracul_engine_owner');

        ignore_user_abort(true);
        $this->runner->work((float) $budget, 8.0, is_int($owner) && $owner > 0 ? $owner : null);
    }
}
