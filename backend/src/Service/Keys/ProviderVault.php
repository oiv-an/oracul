<?php

declare(strict_types=1);
namespace App\Service\Keys;

use App\Support\Env;
use Doctrine\DBAL\Connection;

/**
 * Encrypted per-user provider settings (table `oracul_user_secret`).
 *
 * The settings JSON is sealed with libsodium secretbox (XSalsa20-Poly1305, random 24-byte nonce).
 * The key is derived per owner with HKDF-SHA256 from APP_SECRET (at least 32 characters), so a row
 * cannot be moved to another user, and changing APP_SECRET makes the stored settings unreadable
 * (enter the keys again). Unavailable for users who must keep keys in the browser.
 */
final class ProviderVault
{
    public function __construct(private Connection $db) {}

    private function key(int $owner): string
    {
        $secret = Env::get('APP_SECRET');
        if ($owner < 1 || KeyRing::requiresBrowser($owner) || strlen($secret) < 32) {
            throw new \DomainException('Vault unavailable');
        }
        return hash_hkdf('sha256', $secret, 32, 'providers/v1/'.$owner);
    }

    public function read(int $owner): array
    {
        $key = $this->key($owner);
        $row = $this->db->fetchOne('SELECT ciphertext FROM oracul_user_secret WHERE tg_id=?', [$owner]);
        if ($row === false) return [];
        $data = base64_decode($row, true);
        $plain = sodium_crypto_secretbox_open(substr($data, 24), substr($data, 0, 24), $key);
        if ($plain === false) throw new \RuntimeException('Cannot unlock provider settings');
        return json_decode($plain, true, 16, JSON_THROW_ON_ERROR);
    }

    public function save(int $owner, array $config): void
    {
        $nonce = random_bytes(24);
        $box = sodium_crypto_secretbox(json_encode($config, JSON_THROW_ON_ERROR), $nonce, $this->key($owner));
        $data = base64_encode($nonce.$box);
        $this->db->executeStatement('INSERT INTO oracul_user_secret (tg_id,ciphertext,updated_at) VALUES (?, ?, NOW(3)) ON DUPLICATE KEY UPDATE ciphertext=?, updated_at=NOW(3)', [$owner, $data, $data]);
    }
}
