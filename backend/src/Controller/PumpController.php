<?php

declare(strict_types=1);

namespace App\Controller;

use App\Engine\JobRunner;
use App\Repository\JobQueue;
use App\Service\Keys\KeyRing;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * POST /api/pump — the open page of a user with own keys (ORACUL_KEYS_MODE=browser) drives his table.
 * The request carries his keys (header X-Oracul-Keys, loaded by AuthListener, kept in memory only),
 * answers at once and then works his AI jobs for up to PUMP_BUDGET seconds after the response
 * (EngineTerminateListener). The page calls it every few seconds while work is pending;
 * when the page is closed the table pauses and continues on the next visit.
 */
final class PumpController
{
    public const PUMP_BUDGET = 75.0;

    public function __construct(
        private readonly JobQueue $jobs,
        private readonly KeyRing $keys,
    ) {}

    #[Route('/api/pump', name: 'api_pump', methods: ['POST'])]
    public function pump(Request $request): JsonResponse
    {
        $tgId = (int) $request->attributes->get('tg_id', 0);
        $pending = $this->jobs->pendingAiJobs($tgId);
        $needsBrowser = KeyRing::requiresBrowser($tgId);
        $hasKeys = $this->keys->hasBrowserKeysFor($tgId);

        if ($needsBrowser && $hasKeys && $pending > 0) {
            $request->attributes->set('oracul_engine_budget', self::PUMP_BUDGET);
            $request->attributes->set('oracul_engine_owner', $tgId);
        }

        $response = new JsonResponse(['success' => true, 'data' => [
            'pending' => $pending,
            'needs_keys' => $needsBrowser && !$hasKeys,
            'workers' => JobRunner::maxUserWorkers(),
        ]]);
        // Lets the browser read the whole answer and hang up while this process keeps working
        $response->headers->set('Connection', 'close');
        $response->headers->set('Content-Length', (string) strlen((string) $response->getContent()));

        return $response;
    }
}
