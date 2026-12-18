<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Billing\BillingService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Balance and spending of the signed-in user (session checked by AuthListener).
 */
#[Route('/api/billing')]
final class BillingController
{
    public function __construct(
        private readonly BillingService $billing,
    ) {}

    /**
     * «💰 Расходы»: balance + today / month / all time by kind and model + the costliest rooms of the month.
     */
    #[Route('/summary', name: 'api_billing_summary', methods: ['POST'])]
    public function summary(Request $request): JsonResponse
    {
        try {
            return new JsonResponse(['success' => true, 'data' => $this->billing->summary((int) $request->attributes->get('tg_id', 0))]);
        } catch (\Throwable $e) {
            return new JsonResponse(['success' => false, 'error' => $e->getMessage()], 500);
        }
    }
}
