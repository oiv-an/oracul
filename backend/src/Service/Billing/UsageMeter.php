<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Repository\RoomRepository;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

/**
 * Meters what the current unit of work spends: tokens of every model answer, speech synthesis,
 * voice recognition and web search. The total is deducted from the user's balance.
 *
 * A unit of work is one job (JobRunner), one HTTP request (AuthListener) or one Telegram update
 * (TelegramBot). It starts with begin() (who pays, which room), the provider / search services push
 * entries while it runs, and flush() writes them to `oracul_usage` and deducts the total from
 * `oracul_user.balance_usd` in one transaction.
 *
 * The first message stored after money was spent becomes the message the cost belongs to
 * (attach(): the seat speech its LLM call produced, the author's voice message its STT, ...).
 * flush() never throws: metering must never break the table.
 */
final class UsageMeter
{
    private int $tgId = 0;
    private ?int $roomId = null;
    private ?int $messageId = null;

    /**
     * @var array<string, array{kind: string, alias: string, model: string, priced_as: string, tokens_in: int, tokens_out: int, units: float, cost: float}>
     */
    private array $entries = [];

    public function __construct(
        private readonly Connection $db,
        private readonly PriceService $prices,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Starts a new unit of work; whatever the previous one left is flushed first.
     */
    public function begin(int $tgId, ?int $roomId = null): void
    {
        $this->flush();
        $this->tgId = $tgId;
        $this->roomId = $roomId !== null && $roomId > 0 ? $roomId : null;
        $this->messageId = null;
    }

    /**
     * A unit of work of a room: the room owner pays.
     */
    public function beginRoom(int $roomId): void
    {
        $owner = 0;
        try {
            $owner = (int) ($this->db->fetchOne('SELECT owner_tg_id FROM oracul_room WHERE id = ?', [$roomId]) ?: 0);
        } catch (\Throwable) {
            $owner = 0;
        }
        $this->begin($owner, $roomId);
    }

    /** Who pays for the current unit of work (0 = nobody known). */
    public function currentTgId(): int
    {
        return $this->tgId;
    }

    /**
     * The first message stored after money was spent takes the cost (later ones do not).
     */
    public function attach(int $messageDbId): void
    {
        if ($this->entries !== [] && $this->messageId === null && $messageDbId > 0) {
            $this->messageId = $messageDbId;
        }
    }

    /**
     * Work done for an existing message (its voice clip): the cost goes to that message.
     */
    public function attachTo(int $messageDbId): void
    {
        $this->messageId = $messageDbId > 0 ? $messageDbId : null;
    }

    /**
     * One chat completion. $alias = the route alias that was called, $model = the real model id
     * the proxy answered with; $usage = the OpenAI-style `usage` object.
     *
     * @param array<string, mixed> $usage
     */
    public function llm(string $alias, string $model, array $usage): void
    {
        $in = (int) ($usage['prompt_tokens'] ?? $usage['input_tokens'] ?? 0);
        $out = (int) ($usage['completion_tokens'] ?? $usage['output_tokens'] ?? 0);
        if ($in <= 0 && $out <= 0) {
            return;
        }
        $price = $this->prices->llm($model, $alias, $in, $out);
        $this->add('llm', $alias, $model !== '' ? $model : $alias, $price['priced_as'], $in, $out, 0.0, $price['cost']);
    }

    public function tts(string $model, int $chars): void
    {
        if ($chars > 0) {
            $this->add('tts', '', $model, $model, 0, 0, (float) $chars, $this->prices->tts($chars));
        }
    }

    public function stt(string $model, float $seconds): void
    {
        if ($seconds > 0) {
            $this->add('stt', '', $model, $model, 0, 0, round($seconds, 3), $this->prices->stt($model, $seconds));
        }
    }

    public function search(string $provider): void
    {
        $this->add('search', '', $provider, $provider, 0, 0, 1.0, $this->prices->search($provider));
    }

    /**
     * Writes the collected entries and deducts their cost from the payer's balance.
     *
     * @return float the cost that was flushed
     */
    public function flush(): float
    {
        if ($this->entries === []) {
            $this->messageId = null;
            return 0.0;
        }
        $entries = $this->entries;
        $messageId = $this->messageId;
        $this->entries = [];
        $this->messageId = null;

        $total = 0.0;
        foreach ($entries as $e) {
            $total += $e['cost'];
        }
        if ($this->tgId === 0) {
            $this->logger->warning('Oracul billing: usage without a payer was dropped', ['cost' => $total, 'room' => $this->roomId]);
            return $total;
        }

        $tgId = $this->tgId;
        $roomId = $this->roomId;
        try {
            $this->db->transactional(function () use ($entries, $tgId, $roomId, $messageId, $total): void {
                $now = RoomRepository::now();
                foreach ($entries as $e) {
                    $this->db->insert('oracul_usage', [
                        'tg_id' => $tgId,
                        'room_id' => $roomId,
                        'message_id' => $messageId,
                        'kind' => $e['kind'],
                        'alias' => mb_substr($e['alias'], 0, 64),
                        'model' => mb_substr($e['model'], 0, 96),
                        'priced_as' => mb_substr($e['priced_as'], 0, 96),
                        'tokens_in' => $e['tokens_in'],
                        'tokens_out' => $e['tokens_out'],
                        'units' => sprintf('%.3F', $e['units']),
                        'cost_usd' => sprintf('%.8F', $e['cost']),
                        'created_at' => $now,
                    ]);
                }
                $this->db->executeStatement(
                    'UPDATE oracul_user SET balance_usd = balance_usd - ? WHERE tg_id = ?',
                    [sprintf('%.8F', $total), $tgId]
                );
            });
            if ($roomId !== null) {
                // Lets the WebApp poll pick up the new costs (no updated_at change: history order stays)
                $this->db->executeStatement('UPDATE oracul_room SET version = version + 1 WHERE id = ?', [$roomId]);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Oracul billing: usage was not stored', ['error' => $e->getMessage(), 'cost' => $total, 'tg_id' => $tgId]);
        }

        return $total;
    }

    private function add(string $kind, string $alias, string $model, string $pricedAs, int $tokensIn, int $tokensOut, float $units, float $cost): void
    {
        $key = $kind . '|' . $alias . '|' . $model;
        if (!isset($this->entries[$key])) {
            $this->entries[$key] = [
                'kind' => $kind,
                'alias' => $alias,
                'model' => $model,
                'priced_as' => $pricedAs,
                'tokens_in' => 0,
                'tokens_out' => 0,
                'units' => 0.0,
                'cost' => 0.0,
            ];
        }
        $this->entries[$key]['tokens_in'] += $tokensIn;
        $this->entries[$key]['tokens_out'] += $tokensOut;
        $this->entries[$key]['units'] += $units;
        $this->entries[$key]['cost'] += $cost;
    }
}
