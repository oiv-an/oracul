<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\RoomRepository;
use App\Repository\UserRepository;
use App\Service\Billing\BillingService;
use App\Support\Env;
use Doctrine\DBAL\Connection;

/**
 * Authentication. A user id is either the local owner (1) or a Telegram user id.
 *
 * `ORACUL_AUTH_MODE=local` (default, self-hosted): a single owner, user id 1, logs in with
 * ORACUL_ACCESS_PASSWORD (at least 12 characters). Telegram is not used at all.
 *
 * `ORACUL_AUTH_MODE=telegram`: every user is a Telegram user (`tg_<id>`). Ways to get a session:
 * - Telegram WebApp: `initData` signed by Telegram, checked with the bot token (HMAC);
 * - desktop browser: a one-time link the bot sends on /login (`/?login=<token>`, 15 minutes);
 * - local development only (APP_ENV=dev): ORACUL_DEV_TG_ID without any proof.
 * Access is limited to ORACUL_ALLOWED_TG_IDS (`*` = everyone).
 *
 * Session tokens are stateless HMACs of the user id keyed with APP_SECRET (at least 32 characters;
 * in local mode also with the access password, so changing it logs everyone out).
 * Rotate ORACUL_SESSION_SALT to log everyone out in either mode.
 */
final class AuthService
{
    private const INIT_DATA_MAX_AGE = 86400 * 7;
    public const LOGIN_TOKEN_TTL = 900;

    private readonly string $secret;

    public function __construct(
        private readonly UserRepository $users,
        private readonly Connection $db,
        private readonly BillingService $billing,
    ) {
        if (strlen(Env::get('APP_SECRET')) < 32) throw new \RuntimeException('Set APP_SECRET');
        $this->secret = Env::get('APP_SECRET') . (self::local() ? '|local|'.Env::get('ORACUL_ACCESS_PASSWORD') : '|telegram') . '|' . Env::get('ORACUL_SESSION_SALT', 'v1');
    }

    /**
     * Telegram WebApp login.
     *
     * @return array<string, mixed>
     */
    public function loginWithInitData(string $initData): array
    {
        $tgUser = $this->verifyInitData($initData);

        return $this->issueFor($tgUser);
    }

    /**
     * One-time link from the bot (/login).
     *
     * @return array<string, mixed>
     */
    public function loginWithToken(string $token): array
    {
        if (!preg_match('/^[a-f0-9]{48}$/', $token)) {
            throw new \InvalidArgumentException('Ссылка для входа неверна. Отправьте боту /login ещё раз.');
        }

        $tgId = $this->db->transactional(function () use ($token): ?int {
            $row = $this->db->fetchAssociative('SELECT * FROM oracul_login_token WHERE token = ? FOR UPDATE', [$token]);
            if ($row === false || $row['used_at'] !== null || RoomRepository::toMs((string) $row['expires_at']) < (int) (microtime(true) * 1000)) {
                return null;
            }
            $this->db->executeStatement('UPDATE oracul_login_token SET used_at = ? WHERE token = ?', [RoomRepository::now(), $token]);

            return (int) $row['tg_id'];
        });

        if ($tgId === null) {
            throw new \InvalidArgumentException('Ссылка для входа устарела или уже использована. Отправьте боту /login ещё раз.');
        }

        $user = $this->users->find($tgId);

        return $this->issueFor(['id' => $tgId, 'username' => $user['username'] ?? null, 'first_name' => $user['first_name'] ?? null]);
    }

    /**
     * Local development login (never available in prod).
     *
     * @return array<string, mixed>
     */
    public function loginDev(): array
    {
        $devId = Env::int('ORACUL_DEV_TG_ID');
        if (!Env::isDev() || $devId === 0) {
            throw new \InvalidArgumentException('Войдите через Telegram: откройте @' . Env::get('TELEGRAM_BOT_USERNAME') . ' и нажмите «Открыть Оракул», или отправьте боту /login.');
        }

        return $this->issueFor(['id' => $devId, 'first_name' => 'Dev']);
    }

    /**
     * Creates a one-time login link token for a Telegram user (bot /login command).
     */
    public function createLoginToken(int $tgId): string
    {
        $token = bin2hex(random_bytes(24));
        $this->db->insert('oracul_login_token', [
            'token' => $token,
            'tg_id' => $tgId,
            'expires_at' => RoomRepository::at(self::LOGIN_TOKEN_TTL),
            'created_at' => RoomRepository::now(),
        ]);
        $this->db->executeStatement('DELETE FROM oracul_login_token WHERE expires_at < ?', [RoomRepository::at(-86400)]);

        return $token;
    }

    public static function local(): bool
    {
        return Env::get('ORACUL_AUTH_MODE', 'local') !== 'telegram';
    }

    public function password(string $password): array
    {
        $expected = Env::get('ORACUL_ACCESS_PASSWORD');
        if (!self::local() || strlen($expected)<12 || !hash_equals($expected,$password)) {
            throw new \InvalidArgumentException('Введите пароль владельца');
        }
        return $this->issueFor(['id'=>1,'first_name'=>'Автор']);
    }

    public function isAllowed(int $tgId): bool
    {
        if (self::local()) return $tgId === 1;
        // `*` = open to everyone (public install where users bring their own keys)
        if (Env::get('ORACUL_ALLOWED_TG_IDS') === '*') {
            return $tgId > 0;
        }
        $allowed = Env::intList('ORACUL_ALLOWED_TG_IDS');
        if ($allowed === []) {
            // No allowlist configured: open only in local development
            return Env::isDev();
        }

        return in_array($tgId, $allowed, true);
    }

    /**
     * Validates a signed session and returns the Telegram user id.
     *
     * @param array<string, mixed> $body
     */
    public function validate(array $body): int
    {
        $userId = trim((string) ($body['user_id'] ?? ''));
        $token = trim((string) ($body['token'] ?? ''));

        if ($userId === '' || $token === '') {
            throw new \InvalidArgumentException('user_id and token are required');
        }
        if (!preg_match('/^tg_(\d{1,20})$/', $userId, $m)) {
            throw new \InvalidArgumentException('Сессия устарела: войдите через Telegram');
        }
        if (!hash_equals($this->signToken($userId), $token)) {
            throw new \InvalidArgumentException('Invalid session token');
        }

        $tgId = (int) $m[1];
        if (!$this->isAllowed($tgId)) {
            throw new \DomainException('Доступ закрыт. Ваш Telegram ID: ' . $tgId);
        }

        return $tgId;
    }

    /**
     * @param array<string, mixed> $tgUser
     * @return array<string, mixed>
     */
    private function issueFor(array $tgUser): array
    {
        $tgId = (int) ($tgUser['id'] ?? 0);
        $allowed = $this->isAllowed($tgId);
        $user = $this->users->upsert($tgUser, $allowed);
        if (!$allowed) {
            throw new \DomainException('Доступ закрыт. Ваш Telegram ID: ' . $tgId . ' — передайте его владельцу Оракула.');
        }

        $userId = 'tg_' . $tgId;

        return [
            'user_id' => $userId,
            'token' => $this->signToken($userId),
            'user' => [
                'tg_id' => $tgId,
                'username' => $user['username'],
                'first_name' => $user['first_name'],
                'settings' => $user['settings'],
                'account' => $this->billing->account($tgId),
            ],
        ];
    }

    /**
     * Checks Telegram WebApp initData (https://core.telegram.org/bots/webapps#validating-data-received-via-the-mini-app).
     *
     * @return array<string, mixed> the Telegram user
     */
    private function verifyInitData(string $initData): array
    {
        $botToken = Env::get('TELEGRAM_BOT_TOKEN');
        if ($botToken === '') {
            throw new \RuntimeException('TELEGRAM_BOT_TOKEN is not configured');
        }

        parse_str($initData, $fields);
        $hash = is_string($fields['hash'] ?? null) ? $fields['hash'] : '';
        if ($hash === '') {
            throw new \InvalidArgumentException('Telegram initData without hash');
        }
        unset($fields['hash']);
        ksort($fields);

        $lines = [];
        foreach ($fields as $key => $value) {
            if (is_string($value)) {
                $lines[] = $key . '=' . $value;
            }
        }

        $secretKey = hash_hmac('sha256', $botToken, 'WebAppData', true);
        $expected = hash_hmac('sha256', implode("\n", $lines), $secretKey);
        if (!hash_equals($expected, $hash)) {
            throw new \InvalidArgumentException('Telegram initData signature is invalid');
        }

        $authDate = (int) ($fields['auth_date'] ?? 0);
        if ($authDate <= 0 || time() - $authDate > self::INIT_DATA_MAX_AGE) {
            throw new \InvalidArgumentException('Telegram initData expired: reopen the app');
        }

        $user = json_decode(is_string($fields['user'] ?? null) ? $fields['user'] : '', true);
        if (!is_array($user) || (int) ($user['id'] ?? 0) === 0) {
            throw new \InvalidArgumentException('Telegram initData has no user');
        }

        return $user;
    }

    private function signToken(string $userId): string
    {
        return hash_hmac('sha256', 'oracul:' . $userId, $this->secret);
    }
}
