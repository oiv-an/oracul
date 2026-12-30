<?php

declare(strict_types=1);

namespace App\Controller;

use App\Engine\RoomService;
use App\Repository\JobQueue;
use App\Repository\RoomRepository;
use App\Repository\UserRepository;
use App\Service\Billing\BillingService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * WebApp API for server-side rooms (all POST, JSON body + session user_id / token).
 * The WebApp is a thin client: it creates rooms, sends actions and polls `/api/rooms/get`.
 */
#[Route('/api/rooms')]
final class RoomController
{
    public function __construct(
        private readonly RoomRepository $rooms,
        private readonly RoomService $roomService,
        private readonly UserRepository $users,
        private readonly JobQueue $jobs,
        private readonly BillingService $billing,
    ) {}

    #[Route('/list', name: 'api_rooms_list', methods: ['POST'])]
    public function list(Request $request): JsonResponse
    {
        $tgId = $this->tgId($request);

        return $this->ok([
            'rooms' => $this->rooms->listByOwner($tgId),
            'settings' => $this->users->getSettings($tgId),
            'account' => $this->billing->account($tgId),
        ]);
    }

    #[Route('/create', name: 'api_rooms_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request): JsonResponse {
            $body = $this->body($request);
            $room = $this->roomService->createRoom(
                $this->tgId($request),
                (string) ($body['question'] ?? ''),
                is_array($body['seats'] ?? null) ? $body['seats'] : [],
                is_array($body['settings'] ?? null) ? $body['settings'] : []
            );

            return $this->ok($this->present($room, true));
        });
    }

    /**
     * Polling: with `since_version` equal to the current version only {changed:false} comes back.
     */
    #[Route('/get', name: 'api_rooms_get', methods: ['POST'])]
    public function get(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request): JsonResponse {
            $body = $this->body($request);
            $room = $this->ownedRoom($request, $body);
            $since = (int) ($body['since_version'] ?? 0);
            if ($since > 0 && $since === $room['version']) {
                return $this->ok(['changed' => false, 'version' => $room['version']]);
            }

            return $this->ok(['changed' => true] + $this->present($room, true));
        });
    }

    #[Route('/action', name: 'api_rooms_action', methods: ['POST'])]
    public function action(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request): JsonResponse {
            $body = $this->body($request);
            $room = $this->ownedRoom($request, $body);
            $action = (string) ($body['action'] ?? '');

            switch ($action) {
                case 'message':
                    $this->roomService->postUserMessage($room, (string) ($body['text'] ?? ''), (string) ($body['quote'] ?? ''), (string) ($body['quote_author'] ?? ''));
                    break;
                case 'reply':
                    $this->roomService->sendToSeat(
                        $room,
                        (string) ($body['seat_id'] ?? ''),
                        (string) ($body['text'] ?? ''),
                        (string) ($body['mode'] ?? 'public'),
                        (string) ($body['quote'] ?? ''),
                        (string) ($body['quote_author'] ?? ''),
                        (string) ($body['reply_to_id'] ?? '')
                    );
                    break;
                case 'continue':
                    $this->roomService->continueDiscussion($room);
                    break;
                case 'summaries':
                    $this->roomService->startSummaries($room);
                    break;
                case 'synthesis':
                    $this->roomService->startSynthesis(
                        $room,
                        (string) ($body['oracle_model'] ?? ''),
                        (string) ($body['oracle_reasoning_effort'] ?? '')
                    );
                    break;
                case 'stop':
                    $this->roomService->stop($room);
                    break;
                case 'share':
                    $this->roomService->shareToTable($room, (string) ($body['message_id'] ?? ''));
                    break;
                case 'settings':
                    $this->roomService->updateSettings($room, is_array($body['settings'] ?? null) ? $body['settings'] : []);
                    break;
                case 'seats':
                    $this->roomService->updateSeats($room, is_array($body['seats'] ?? null) ? $body['seats'] : []);
                    break;
                case 'voice':
                    $this->roomService->voiceMessages(
                        $room,
                        is_array($body['message_ids'] ?? null) ? array_map('strval', $body['message_ids']) : [],
                        in_array($body['scope'] ?? '', ['all', 'conclusions', 'latest'], true) ? (string) $body['scope'] : 'all',
                        (bool) ($body['telegram'] ?? true)
                    );
                    break;
                case 'delete':
                    if ($room['status'] === 'running') {
                        $this->roomService->stop($room);
                    }
                    $this->rooms->deleteRoom($room['id']);

                    return $this->ok(['deleted' => true]);
                default:
                    throw new \InvalidArgumentException('Unknown action');
            }

            $fresh = $this->rooms->findById($room['id']);

            return $this->ok($this->present($fresh ?? $room, true));
        });
    }

    /**
     * Imports discussions from the old browser-only version (localStorage), once per session id.
     */
    #[Route('/import', name: 'api_rooms_import', methods: ['POST'])]
    public function import(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request): JsonResponse {
            $body = $this->body($request);
            $tgId = $this->tgId($request);
            $imported = 0;
            $skipped = 0;
            foreach (array_slice(is_array($body['sessions'] ?? null) ? $body['sessions'] : [], 0, 100) as $session) {
                if (is_array($session) && $this->roomService->importSession($tgId, $session)) {
                    $imported++;
                } else {
                    $skipped++;
                }
            }

            return $this->ok(['imported' => $imported, 'skipped' => $skipped]);
        });
    }

    #[Route('/settings', name: 'api_rooms_settings', methods: ['POST'])]
    public function settings(Request $request): JsonResponse
    {
        $body = $this->body($request);

        return $this->ok(['settings' => $this->users->updateSettings($this->tgId($request), is_array($body['settings'] ?? null) ? $body['settings'] : [])]);
    }

    /**
     * @param array<string, mixed> $room
     * @return array<string, mixed>
     */
    private function present(array $room, bool $withMessages): array
    {
        $data = [
            'uid' => $room['uid'],
            'question' => $room['question'],
            'seats' => $room['seats'],
            'settings' => $room['settings'],
            'state' => $room['state'],
            'status' => $room['status'],
            'current_round' => $room['current_round'],
            'version' => $room['version'],
            'topic_url' => RoomService::topicUrl($room['tg_thread_id']),
            'created_at' => $room['created_at'],
            'updated_at' => $room['updated_at'],
        ];
        if ($withMessages) {
            $messages = [];
            $voice = [];
            // Billing: what every message cost (its model call + its voice clip / recognition)
            $costs = $this->billing->roomCosts((int) $room['id']);
            $byUid = [];
            foreach ($this->rooms->listMessages($room['id']) as $row) {
                $messages[] = $row['payload'];
                if ($row['voice_status'] !== 'none') {
                    $voice[$row['uid']] = $row['voice_status'];
                }
                if (isset($costs['messages'][$row['db_id']])) {
                    $byUid[$row['uid']] = self::roundCost($costs['messages'][$row['db_id']]);
                }
            }
            $data['messages'] = $messages;
            $data['voice_status'] = (object) $voice;
            $data['costs'] = (object) $byUid;
            $data['cost_total'] = self::roundCost($costs['total']);
            $data['account'] = $this->billing->account((int) $room['owner_tg_id']);
        }

        return $data;
    }

    /**
     * @param array<string, float|int> $cost
     * @return array<string, float|int>
     */
    private static function roundCost(array $cost): array
    {
        $cost['usd'] = round((float) ($cost['usd'] ?? 0), 6);
        $cost['stt_seconds'] = round((float) ($cost['stt_seconds'] ?? 0), 1);

        return $cost;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function ownedRoom(Request $request, array $body): array
    {
        $room = $this->rooms->findByUid((string) ($body['room'] ?? ''));
        if ($room === null || $room['owner_tg_id'] !== $this->tgId($request)) {
            throw new \OutOfBoundsException('Совет не найден');
        }

        return $room;
    }

    private function tgId(Request $request): int
    {
        return (int) $request->attributes->get('tg_id', 0);
    }

    /**
     * @return array<string, mixed>
     */
    private function body(Request $request): array
    {
        $body = json_decode($request->getContent(), true);

        return is_array($body) ? $body : [];
    }

    /**
     * @param array<string, mixed>|object $data
     */
    private function ok(array|object $data): JsonResponse
    {
        return new JsonResponse(['success' => true, 'data' => $data]);
    }

    /**
     * @param callable(): JsonResponse $fn
     */
    private function guard(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (\OutOfBoundsException $e) {
            return new JsonResponse(['success' => false, 'error' => $e->getMessage()], 404);
        } catch (\InvalidArgumentException | \DomainException $e) {
            return new JsonResponse(['success' => false, 'error' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            return new JsonResponse(['success' => false, 'error' => $e->getMessage()], 500);
        }
    }
}
