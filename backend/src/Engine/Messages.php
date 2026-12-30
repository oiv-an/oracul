<?php

declare(strict_types=1);

namespace App\Engine;

/**
 * Builders and helpers for CouncilMessage arrays (the same schema as frontend/src/shared/api/types.ts).
 */
final class Messages
{
    public const AUTHOR_COLOR = '#38bdf8';
    public const ORACLE_COLOR = '#818cf8';
    public const ORACLE_VOICE = 'EXAVITQu4vr4xnSDxMaL';
    public const DEFAULT_VOICE = 'JBFqnCBsd6RMkjVDRZzb';
    public const EVENT_COLOR = '#64748b';
    public const ERROR_COLOR = '#f43f5e';

    public static function nowMs(): int
    {
        return (int) (microtime(true) * 1000);
    }

    public static function id(string $prefix): string
    {
        return $prefix . '_' . self::nowMs() . '_' . bin2hex(random_bytes(3));
    }

    /**
     * @param array<string, mixed> $seat
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    public static function seat(array $seat, string $voiceId, string $model, string $phase, int $round, string $content, array $extra = []): array
    {
        $persona = is_array($seat['persona'] ?? null) ? $seat['persona'] : [];

        return array_merge([
            'id' => self::id('msg_' . preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($seat['seat_id'] ?? 'seat'))),
            'role' => 'seat',
            'seat_id' => (string) ($seat['seat_id'] ?? ''),
            'persona_name' => (string) ($persona['name'] ?? 'Участник'),
            'initials' => (string) ($persona['initials'] ?? ''),
            'color' => (string) ($persona['color'] ?? '#94a3b8'),
            'voice_id' => $voiceId,
            'model' => $model,
            'phase' => $phase,
            'round' => $round,
            'content' => $content,
            'created_at' => self::nowMs(),
            'visibility' => 'public',
        ], $extra);
    }

    /**
     * @return array<string, mixed>
     */
    public static function event(string $content, string $phase, int $round, string $color = self::EVENT_COLOR): array
    {
        return [
            'id' => self::id('evt'),
            'role' => 'event',
            'persona_name' => '',
            'initials' => '',
            'color' => $color,
            'phase' => $phase,
            'round' => $round,
            'content' => $content,
            'created_at' => self::nowMs(),
            'visibility' => 'public',
        ];
    }

    /** Name of the room owner shown instead of «Автор вопроса» (Telegram first name). */
    public static function authorLabel(string $authorName): string
    {
        $authorName = trim($authorName);

        return $authorName !== '' ? $authorName : 'Автор вопроса';
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    public static function user(string $content, string $phase, int $round, array $extra = [], string $authorName = ''): array
    {
        return array_merge([
            'id' => self::id('msg_user'),
            'role' => 'user',
            'persona_name' => self::authorLabel($authorName),
            'initials' => 'Я',
            'color' => self::AUTHOR_COLOR,
            'phase' => $phase,
            'round' => $round,
            'content' => $content,
            'created_at' => self::nowMs(),
            'visibility' => 'public',
        ], $extra);
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    public static function oracle(string $model, int $round, string $content, array $extra = []): array
    {
        return array_merge([
            'id' => self::id('msg_oracle'),
            'role' => 'oracle',
            'persona_name' => 'Итоговый Вердикт Стола',
            'initials' => '👁',
            'color' => self::ORACLE_COLOR,
            'voice_id' => self::ORACLE_VOICE,
            'model' => $model,
            'phase' => 'synthesis',
            'round' => $round,
            'content' => $content,
            'created_at' => self::nowMs(),
            'visibility' => 'public',
        ], $extra);
    }

    /**
     * History for the model: everything except service events (private entries are filtered
     * per seat inside CouncilService).
     *
     * @param list<array<string, mixed>> $payloads
     * @return list<array<string, mixed>>
     */
    public static function transcript(array $payloads): array
    {
        return array_values(array_filter($payloads, static fn(array $m): bool => ($m['role'] ?? '') !== 'event'));
    }

    /**
     * @param array<string, mixed> $msg
     */
    public static function isPublic(array $msg): bool
    {
        return ($msg['visibility'] ?? 'public') !== 'private';
    }

    /**
     * Should this message get a voice clip under the given voice mode?
     *
     * @param array<string, mixed> $msg
     */
    public static function wantsVoice(array $msg, string $voiceMode): bool
    {
        $role = (string) ($msg['role'] ?? '');
        if (($role !== 'seat' && $role !== 'oracle') || trim((string) ($msg['content'] ?? '')) === '' || !self::isPublic($msg)) {
            return false;
        }
        // Summaries («🧾 Подвести итог») and the Oracle verdict are always voiced, whatever the voice mode
        if (in_array($msg['phase'] ?? '', ['summary', 'synthesis'], true)) {
            return true;
        }

        return match ($voiceMode) {
            'all' => true,
            'conclusions' => in_array($msg['phase'] ?? '', ['summary', 'synthesis'], true),
            default => false,
        };
    }

    /**
     * Short label of what kind of speech a message is (Telegram header, now-playing block).
     *
     * @param array<string, mixed> $msg
     */
    public static function kindLabel(array $msg): string
    {
        $round = (int) ($msg['round'] ?? 1);

        $replyTo = trim((string) ($msg['reply_to_name'] ?? ''));
        $cycle = (int) ($msg['cycle'] ?? 0);

        return match ((string) ($msg['phase'] ?? '')) {
            'initial' => 'Первичное мнение',
            'discussion' => $cycle > 0 ? 'Круг ' . $cycle . ' · Раунд ' . $round : 'Реплика в дискуссии · Раунд ' . $round,
            'summary' => 'Личный итог',
            'synthesis' => 'Итог Оракула',
            'reply' => ($msg['visibility'] ?? 'public') === 'private'
                ? '🔒 Личная беседа'
                : ($replyTo !== '' ? 'Ответ → ' . $replyTo . ' · при всех' : 'Ответ автору при всех'),
            default => 'Раунд ' . $round,
        };
    }

    /**
     * Who raised a hand for the next cycle and who stays silent.
     *
     * @param list<array<string, mixed>> $hands raised hands in speaking order
     * @param list<array<string, mixed>> $bids all bids of the poll
     */
    public static function describeCycleBids(array $hands, array $bids): string
    {
        $handIds = array_map(static fn(array $b): string => (string) $b['seat_id'], $hands);
        $raised = array_map(static fn(array $b): string => $b['persona_name'] . ' (' . (int) $b['urgency'] . ')', $hands);
        $silent = [];
        foreach ($bids as $b) {
            if (!in_array((string) $b['seat_id'], $handIds, true)) {
                $silent[] = (string) $b['persona_name'];
            }
        }
        $text = '✋ ' . implode(' → ', $raised);
        if ($silent !== []) {
            $text .= ' · 🤐 молчат: ' . implode(', ', $silent);
        }

        return $text;
    }

    /**
     * Who else wanted the floor in this poll (same text as the web client).
     *
     * @param list<array<string, mixed>> $bids
     */
    public static function describeOtherBids(array $bids, ?string $winnerId): string
    {
        $hands = $waits = $passes = [];
        foreach ($bids as $b) {
            $name = (string) ($b['persona_name'] ?? '');
            if ($b['action'] === 'raise_hand' && $b['seat_id'] !== $winnerId) {
                $hands[] = $name . ' (' . (int) $b['urgency'] . ')';
            } elseif ($b['action'] === 'wait') {
                $waits[] = $name;
            } elseif ($b['action'] === 'pass') {
                $passes[] = $name;
            }
        }
        $parts = [];
        if ($hands !== []) {
            $parts[] = '✋ ещё руки: ' . implode(', ', $hands);
        }
        if ($waits !== []) {
            $parts[] = '⏳ ждут: ' . implode(', ', $waits);
        }
        if ($passes !== []) {
            $parts[] = '🤐 пас: ' . implode(', ', $passes);
        }

        return implode(' · ', $parts);
    }

    /**
     * Voice casting (port of castSeatVoices in CouncilPage.tsx): every guest keeps a hand-cast
     * voice of the right gender while it is free, the rest get a free voice of their gender.
     *
     * @param list<array<string, mixed>> $seats
     * @param list<array<string, string>> $catalog
     * @return array<string, string> seat_id => voice id
     */
    public static function castVoices(array $seats, array $catalog): array
    {
        $result = [];
        $byId = [];
        foreach ($catalog as $v) {
            $byId[$v['id']] = $v;
        }

        $genderOf = static function (array $persona) use ($byId): string {
            $g = (string) ($persona['gender'] ?? '');
            if ($g === 'male' || $g === 'female') {
                return $g;
            }

            return $byId[(string) ($persona['voice_id'] ?? '')]['gender'] ?? 'male';
        };

        if ($catalog === []) {
            foreach ($seats as $s) {
                $result[(string) $s['seat_id']] = (string) ($s['persona']['voice_id'] ?? '') ?: self::DEFAULT_VOICE;
            }

            return $result;
        }

        $used = [];
        foreach ($seats as $s) {
            $persona = is_array($s['persona'] ?? null) ? $s['persona'] : [];
            $own = $byId[(string) ($persona['voice_id'] ?? '')] ?? null;
            if ($own !== null && $own['gender'] === $genderOf($persona) && !isset($used[$own['id']])) {
                $result[(string) $s['seat_id']] = $own['id'];
                $used[$own['id']] = true;
            }
        }

        foreach ($seats as $s) {
            $sid = (string) $s['seat_id'];
            if (isset($result[$sid])) {
                continue;
            }
            $persona = is_array($s['persona'] ?? null) ? $s['persona'] : [];
            $gender = $genderOf($persona);
            $own = $byId[(string) ($persona['voice_id'] ?? '')] ?? null;
            $free = array_values(array_filter($catalog, static fn(array $v): bool => $v['gender'] === $gender && !isset($used[$v['id']])));
            $sameAge = $own !== null ? array_values(array_filter($free, static fn(array $v): bool => $v['age'] === $own['age'])) : [];
            $pool = $sameAge !== [] ? $sameAge : ($free !== [] ? $free : array_values(array_filter($catalog, static fn(array $v): bool => $v['gender'] === $gender)));
            $pick = $pool !== [] ? $pool[self::hashString((string) ($persona['name'] ?? '')) % count($pool)]['id'] : self::DEFAULT_VOICE;
            $result[$sid] = $pick;
            $used[$pick] = true;
        }

        return $result;
    }

    /** djb2, same as hashString() in the web client (BMP characters). */
    private static function hashString(string $value): int
    {
        $h = 5381;
        foreach (mb_str_split($value) as $ch) {
            $h = (($h << 5) + $h + mb_ord($ch)) & 0xFFFFFFFF;
        }

        return $h;
    }

    /**
     * First line of an error, short enough for a feed note.
     */
    public static function shortError(\Throwable|string $error, int $max = 160): string
    {
        $text = $error instanceof \Throwable ? $error->getMessage() : $error;

        return mb_substr(trim(explode("\n", $text)[0]), 0, $max) ?: 'ошибка модели';
    }
}
