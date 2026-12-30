<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * SPA catch-all: отдаёт собранный React (public/frontend/index.html)
 * на корень `/` и на ЛЮБОЙ не-API / не-frontend путь.
 *
 * ⚠️ КРИТИЧНО ДЛЯ МАРШРУТИЗАЦИИ:
 * Без этого контроллера Symfony вернёт 404 при заходе на `/` или при F5
 * на клиентском роуте (например `/dashboard`). React-роутинг работает
 * только если backend на любой GET (кроме /api и /frontend) отдаёт index.html.
 *
 * Порядок:
 * - nginx сам раздаёт статику из /frontend/ (assets, js, css) — сюда не доходит.
 * - всё остальное (/, /dashboard, /settings/...) → этот контроллер → index.html.
 * - /api/* обрабатывают свои контроллеры (исключено в requirements).
 */
final class FrontendController
{
    #[Route('/', name: 'frontend_index', methods: ['GET'])]
    #[Route('/{path}', name: 'frontend_catch_all', requirements: ['path' => '^(?!api(?:/|$)|frontend(?:/|$)|mcp(?:/|$)).+'], methods: ['GET'])]
    public function index(): Response
    {
        $indexPath = dirname(__DIR__, 2) . '/public/frontend/index.html';

        if (!is_file($indexPath)) {
            return new Response('Frontend build not found', 404);
        }

        $html = file_get_contents($indexPath);
        if (!\App\Service\AuthService::local()) {
            $html = str_replace('<head>', '<head><script src="https://telegram.org/js/telegram-web-app.js"></script>', $html);
        }
        return new Response(
            $html,
            200,
            ['Content-Type' => 'text/html; charset=UTF-8']
        );
    }
}
