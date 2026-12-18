<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\AuthService;
use App\Support\Env;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * POST /api/auth/init — login. Not checked by AuthListener (it issues the session).
 * Body: `init_data` (Telegram WebApp), or `login_token` (one-time link from the bot /login),
 * or nothing (local development only, ORACUL_DEV_TG_ID).
 */
#[Route('/api/auth')]
class AuthController
{
    public function __construct(
        private readonly AuthService $authService,
    ) {}

    #[Route('/init', name: 'api_auth_init', methods: ['POST'])]
    public function init(Request $request): JsonResponse
    {
        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            $body = [];
        }

        $initData = trim((string) ($body['init_data'] ?? ''));
        $loginToken = trim((string) ($body['login_token'] ?? ''));

        try {
            if (AuthService::local()) {
                $result = $this->authService->password((string)($body['password'] ?? ''));
            } elseif ($initData !== '') {
                $result = $this->authService->loginWithInitData($initData);
            } elseif ($loginToken !== '') {
                $result = $this->authService->loginWithToken($loginToken);
            } else {
                $result = $this->authService->loginDev();
            }

            return new JsonResponse(['success' => true, 'data' => $result]);
        } catch (\DomainException $e) {
            return new JsonResponse(['success' => false, 'error' => $e->getMessage(), 'auth' => 'forbidden', 'bot'=>Env::get('TELEGRAM_BOT_USERNAME')], 403);
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['success' => false, 'error' => $e->getMessage(), 'auth' => 'required', 'local'=>AuthService::local(), 'bot'=>Env::get('TELEGRAM_BOT_USERNAME')], 401);
        } catch (\Throwable $e) {
            return new JsonResponse(['success' => false, 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * POST /api/auth/browser-link — a one-time `/?login=<token>` link for the current session,
     * so the Telegram WebApp can open the same account in an external browser.
     * Body: the usual session `user_id` + `token` (checked here: /api/auth/* skips AuthListener).
     */
    #[Route('/browser-link', name: 'api_auth_browser_link', methods: ['POST'])]
    public function browserLink(Request $request): JsonResponse
    {
        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            $body = [];
        }

        try {
            $tgId = $this->authService->validate($body);
            $token = $this->authService->createLoginToken($tgId);

            return new JsonResponse(['success' => true, 'data' => [
                'url' => Env::publicUrl() . '/?login=' . $token,
                'expires_in' => AuthService::LOGIN_TOKEN_TTL,
            ]]);
        } catch (\DomainException $e) {
            return new JsonResponse(['success' => false, 'error' => $e->getMessage(), 'auth' => 'forbidden', 'bot'=>Env::get('TELEGRAM_BOT_USERNAME')], 403);
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['success' => false, 'error' => $e->getMessage(), 'auth' => 'required', 'local'=>AuthService::local(), 'bot'=>Env::get('TELEGRAM_BOT_USERNAME')], 401);
        } catch (\Throwable $e) {
            return new JsonResponse(['success' => false, 'error' => $e->getMessage()], 500);
        }
    }
}
