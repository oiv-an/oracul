<?php

declare(strict_types=1);

namespace App\Controller;

use App\Engine\EngineKicker;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * POST /api/engine/tick — internal self-kick (header X-Oracul-Engine). Answers at once;
 * EngineTerminateListener then works the job queue after the response is sent.
 */
final class EngineController
{
    /** Seconds a kicked worker keeps claiming jobs. */
    public const TICK_BUDGET = 200.0;

    #[Route('/api/engine/tick', name: 'api_engine_tick', methods: ['POST'])]
    public function tick(Request $request): JsonResponse
    {
        $secret = (string) $request->headers->get('X-Oracul-Engine', '');
        if (!hash_equals(EngineKicker::secret(), $secret)) {
            return new JsonResponse(['success' => false, 'error' => 'forbidden'], 403);
        }

        $request->attributes->set('oracul_engine_budget', self::TICK_BUDGET);

        $response = new JsonResponse(['success' => true, 'data' => ['accepted' => true]]);
        // Lets the kicker read the whole answer and hang up while this process keeps working
        $response->headers->set('Connection', 'close');
        $response->headers->set('Content-Length', (string) strlen((string) $response->getContent()));

        return $response;
    }
}
