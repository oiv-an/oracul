<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Repository\RoomRepository;
use App\Support\Env;
use Doctrine\DBAL\Connection;

/**
 * Per-user balance (USD) and spending reports.
 *
 * - every user has `oracul_user.balance_usd`; UsageMeter deducts what the table spends;
 * - the balance is only a marker by default: work continues at a zero or negative balance;
 *   with `ORACUL_BILLING_ENFORCE=1` new paid actions are refused when the balance is <= 0,
 *   except for admins (ORACUL_ADMIN_TG_IDS): they are metered too, but never blocked;
 * - top-ups are stored in `oracul_usage` as kind `topup` with a negative cost (audit trail);
 *   reports always exclude them.
 */
final class BillingService
{
    public const EMPTY_BALANCE = '💳 Баланс исчерпан — пополните его, чтобы стол продолжил работу.';

    public function __construct(
        private readonly Connection $db,
    ) {}

    public function isAdmin(int $tgId): bool
    {
        return $tgId !== 0 && in_array($tgId, Env::intList('ORACUL_ADMIN_TG_IDS'), true);
    }

    public function balance(int $tgId): float
    {
        try {
            $value = $this->db->fetchOne('SELECT balance_usd FROM oracul_user WHERE tg_id = ?', [$tgId]);
        } catch (\Throwable) {
            return 0.0;
        }

        return $value === false || $value === null ? 0.0 : (float) $value;
    }

    /** Blocking on an empty balance is on only when ORACUL_BILLING_ENFORCE=1. */
    public static function enforced(): bool
    {
        return in_array(strtolower(Env::get('ORACUL_BILLING_ENFORCE', '0')), ['1', 'true', 'on', 'yes'], true);
    }

    public function canSpend(int $tgId): bool
    {
        return !self::enforced() || $this->isAdmin($tgId) || $this->balance($tgId) > 0;
    }

    /**
     * @throws \DomainException when the user cannot start a paid action
     */
    public function assertCanSpend(int $tgId): void
    {
        if (!$this->canSpend($tgId)) {
            throw new \DomainException(self::EMPTY_BALANCE . ' Сейчас на балансе ' . self::money($this->balance($tgId)) . '.');
        }
    }

    /**
     * @return array{balance_usd: float, is_admin: bool, enforced: bool, keys_mode: string, own_keys: bool}
     */
    public function account(int $tgId): array
    {
        return [
            'balance_usd' => round($this->balance($tgId), 6),
            'is_admin' => $this->isAdmin($tgId),
            'enforced' => self::enforced(),
            // The UI asks for the user's own keys when this is true
            'local' => \App\Service\AuthService::local(),
            'keys_mode' => \App\Service\Keys\KeyRing::mode(),
            'own_keys' => \App\Service\Keys\KeyRing::requiresBrowser($tgId),
        ];
    }

    /**
     * Adds money (or takes it away with a negative amount). Returns the new balance.
     */
    public function topUp(int $tgId, float $amount, string $note = ''): float
    {
        if ($amount == 0.0) {
            return $this->balance($tgId);
        }
        $exists = $this->db->fetchOne('SELECT COUNT(*) FROM oracul_user WHERE tg_id = ?', [$tgId]);
        if ((int) $exists === 0) {
            throw new \InvalidArgumentException('Пользователь ' . $tgId . ' ещё не заходил в Оракул');
        }

        $this->db->transactional(function () use ($tgId, $amount, $note): void {
            $this->db->executeStatement(
                'UPDATE oracul_user SET balance_usd = balance_usd + ? WHERE tg_id = ?',
                [sprintf('%.8F', $amount), $tgId]
            );
            $this->db->insert('oracul_usage', [
                'tg_id' => $tgId,
                'kind' => 'topup',
                'model' => mb_substr($note !== '' ? $note : 'manual', 0, 96),
                'cost_usd' => sprintf('%.8F', -$amount),
                'created_at' => RoomRepository::now(),
            ]);
        });

        return $this->balance($tgId);
    }

    /**
     * Spending of one room: per message (by `oracul_message.id`) and the room total.
     *
     * @return array{messages: array<int, array<string, float|int>>, total: array<string, float|int>}
     */
    public function roomCosts(int $roomId): array
    {
        $empty = ['usd' => 0.0, 'tokens_in' => 0, 'tokens_out' => 0, 'tts_chars' => 0, 'stt_seconds' => 0.0, 'searches' => 0];
        $result = ['messages' => [], 'total' => $empty];
        try {
            $rows = $this->db->fetchAllAssociative(
                "SELECT message_id, kind, SUM(cost_usd) AS usd, SUM(tokens_in) AS tin, SUM(tokens_out) AS tout, SUM(units) AS units
                 FROM oracul_usage WHERE room_id = ? AND kind <> 'topup' GROUP BY message_id, kind",
                [$roomId]
            );
        } catch (\Throwable) {
            return $result;
        }

        foreach ($rows as $row) {
            $targets = ['total'];
            if ($row['message_id'] !== null) {
                $id = (int) $row['message_id'];
                $result['messages'][$id] ??= $empty;
                $targets[] = $id;
            }
            foreach ($targets as $t) {
                $bucket = $t === 'total' ? $result['total'] : $result['messages'][$t];
                $bucket['usd'] += (float) $row['usd'];
                $bucket['tokens_in'] += (int) $row['tin'];
                $bucket['tokens_out'] += (int) $row['tout'];
                match ((string) $row['kind']) {
                    'tts' => $bucket['tts_chars'] += (int) round((float) $row['units']),
                    'stt' => $bucket['stt_seconds'] += (float) $row['units'],
                    'search' => $bucket['searches'] += (int) round((float) $row['units']),
                    default => null,
                };
                if ($t === 'total') {
                    $result['total'] = $bucket;
                } else {
                    $result['messages'][$t] = $bucket;
                }
            }
        }

        return $result;
    }

    /**
     * «💰 Расходы»: balance + spending today / this month / all time, by kind and by model.
     *
     * @return array<string, mixed>
     */
    public function summary(int $tgId): array
    {
        $tz = new \DateTimeZone(Env::get('ORACUL_TIMEZONE', 'Asia/Ho_Chi_Minh'));
        $utc = new \DateTimeZone('UTC');
        $now = new \DateTimeImmutable('now', $tz);
        $periods = [
            'today' => $now->setTime(0, 0)->setTimezone($utc)->format('Y-m-d H:i:s'),
            'month' => $now->modify('first day of this month')->setTime(0, 0)->setTimezone($utc)->format('Y-m-d H:i:s'),
            'all' => '1970-01-01 00:00:00',
        ];

        $out = $this->account($tgId) + ['timezone' => $tz->getName()];
        foreach ($periods as $name => $since) {
            $out[$name] = $this->period($tgId, $since);
        }

        try {
            $rooms = $this->db->fetchAllAssociative(
                "SELECT u.room_id, r.uid, r.question, SUM(u.cost_usd) AS usd, MAX(u.created_at) AS last_at
                 FROM oracul_usage u JOIN oracul_room r ON r.id = u.room_id
                 WHERE u.tg_id = ? AND u.kind <> 'topup' AND u.created_at >= ?
                 GROUP BY u.room_id, r.uid, r.question ORDER BY last_at DESC LIMIT 15",
                [$tgId, $periods['month']]
            );
        } catch (\Throwable) {
            $rooms = [];
        }
        $out['rooms'] = array_map(static fn(array $r): array => [
            'uid' => (string) $r['uid'],
            'question' => mb_substr((string) $r['question'], 0, 120),
            'usd' => round((float) $r['usd'], 6),
        ], $rooms);

        return $out;
    }

    /**
     * @return array{usd: float, by_kind: array<string, float>, by_model: list<array<string, mixed>>}
     */
    private function period(int $tgId, string $sinceUtc): array
    {
        $result = ['usd' => 0.0, 'by_kind' => [], 'by_model' => []];
        try {
            $rows = $this->db->fetchAllAssociative(
                "SELECT kind, IF(kind = 'llm', IF(alias <> '', alias, model), model) AS name,
                        SUM(cost_usd) AS usd, SUM(tokens_in) AS tin, SUM(tokens_out) AS tout, SUM(units) AS units
                 FROM oracul_usage WHERE tg_id = ? AND kind <> 'topup' AND created_at >= ?
                 GROUP BY kind, name ORDER BY usd DESC",
                [$tgId, $sinceUtc]
            );
        } catch (\Throwable) {
            return $result;
        }

        foreach ($rows as $row) {
            $usd = (float) $row['usd'];
            $kind = (string) $row['kind'];
            $result['usd'] += $usd;
            $result['by_kind'][$kind] = round(($result['by_kind'][$kind] ?? 0.0) + $usd, 6);
            $result['by_model'][] = [
                'kind' => $kind,
                'name' => (string) $row['name'],
                'usd' => round($usd, 6),
                'tokens_in' => (int) $row['tin'],
                'tokens_out' => (int) $row['tout'],
                'units' => round((float) $row['units'], 3),
            ];
        }
        $result['usd'] = round($result['usd'], 6);

        return $result;
    }

    public static function money(float $usd): string
    {
        $abs = abs($usd);
        $digits = $abs >= 1 ? 2 : ($abs >= 0.01 ? 3 : 4);

        return ($usd < 0 ? '−' : '') . '$' . number_format($abs, $digits, '.', ' ');
    }
}
