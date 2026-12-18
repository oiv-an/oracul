<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\JobQueue;
use App\Repository\RoomRepository;
use App\Support\Env;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * POST /api/telegram/webhook — updates from the configured bot (setWebhook with secret_token).
 * Answers 200 at once; the update is queued as a `tg_update` job and handled after the response
 * by the same request (EngineTerminateListener), so Telegram never retries a slow update.
 */
final class TelegramWebhookController
{
    public function __construct(
        private readonly JobQueue $jobs,
        private readonly Connection $db,
    ) {}

    public static function secretToken(): string
    {
        return substr(hash_hmac('sha256', 'oracul-telegram-webhook', Env::get('TELEGRAM_BOT_TOKEN', 'none')), 0, 48);
    }

    #[Route('/api/telegram/webhook', name: 'api_telegram_webhook', methods: ['POST'])]
    public function webhook(Request $request): JsonResponse
    {
        $secret = (string) $request->headers->get('X-Telegram-Bot-Api-Secret-Token', '');
        if (\App\Service\AuthService::local() || !Env::get('TELEGRAM_BOT_TOKEN') || !hash_equals(self::secretToken(), $secret)) {
            return new JsonResponse(['ok' => false], 403);
        }

        $update = json_decode($request->getContent(), true);
        if (!is_array($update) || !isset($update['update_id'])) {
            return new JsonResponse(['ok' => true]);
        }

        // Telegram re-sends an update it considers undelivered: handle each one once
        $inserted = $this->db->executeStatement(
            'INSERT IGNORE INTO oracul_tg_update (update_id, created_at) VALUES (?, ?)',
            [(int) $update['update_id'], RoomRepository::now()]
        );
        if ($inserted === 0) {
            return new JsonResponse(['ok' => true]);
        }

        $chatId = (int) ($update['message']['chat']['id'] ?? $update['callback_query']['from']['id'] ?? 0);
        // Updates of one chat are handled strictly in order (a voice note, then a text...)
        $this->jobs->enqueue('tg_update', null, ['update' => $update], 'tgin:' . $chatId, 0, 0, 30, 2);

        $request->attributes->set('oracul_engine_budget', 200.0);

        return new JsonResponse(['ok' => true]);
    }
}
