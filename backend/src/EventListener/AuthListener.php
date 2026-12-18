<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Service\AuthService;
use App\Service\Billing\UsageMeter;
use App\Service\Keys\KeyRing;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Validates the signed Telegram session for /api/* routes.
 * Supports application/json bodies and multipart/form-data (voice uploads).
 * Sets request attributes `tg_id` (int) and `user_id` ("tg_<id>").
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 10)]
class AuthListener
{
    /** Paths with their own authentication (login itself, Telegram webhook, engine kicks). */
    private const SKIP_PREFIXES = [
        '/api/auth/',
        '/api/telegram/',
        '/api/engine/',
    ];

    public function __construct(
        private readonly AuthService $authService,
        private readonly UsageMeter $meter,
        private readonly KeyRing $keys,
    ) {}

    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if ($request->getMethod() === 'OPTIONS') {
            return;
        }

        $path = $request->getPathInfo();
        if (!str_starts_with($path, '/api/')) {
            return;
        }
        foreach (self::SKIP_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return;
            }
        }

        $contentType = (string) $request->headers->get('Content-Type', '');
        if (str_starts_with($contentType, 'multipart/form-data')) {
            $body = [
                'user_id' => $request->request->get('user_id', ''),
                'token' => $request->request->get('token', ''),
            ];
        } elseif ($request->getMethod() === 'GET') {
            $body = [
                'user_id' => $request->query->get('user_id', ''),
                'token' => $request->query->get('token', ''),
            ];
        } else {
            $raw = $request->getContent();
            $body = $raw !== '' ? json_decode($raw, true) : [];
        }

        if (!is_array($body)) {
            $event->setResponse(new JsonResponse(['success' => false, 'error' => 'Invalid request payload'], 400));
            return;
        }

        try {
            $tgId = $this->authService->validate($body);
        } catch (\InvalidArgumentException $e) {
            $event->setResponse(new JsonResponse(['success' => false, 'error' => $e->getMessage(), 'auth' => 'required'], 401));
            return;
        } catch (\DomainException $e) {
            $event->setResponse(new JsonResponse(['success' => false, 'error' => $e->getMessage(), 'auth' => 'forbidden'], 403));
            return;
        }

        $request->attributes->set('tg_id', $tgId);
        $request->attributes->set('user_id', 'tg_' . $tgId);

        // Billing: whatever this request spends (voice recognition, a clip, a persona card) is the user's
        $this->meter->begin($tgId);

        // Keys: server keys, or the user's own keys from his browser (memory of this process only)
        $this->keys->loadFromHeader($tgId, (string) $request->headers->get(KeyRing::HEADER, ''));
        $this->keys->useFor($tgId);
    }
}
