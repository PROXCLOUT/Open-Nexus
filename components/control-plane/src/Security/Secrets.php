<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Encrypts secrets at rest (environment secrets, database passwords, one-time job results): AES-256-GCM, key derived from APP_SECRET. */
final readonly class Secrets
{
    private const CIPHER = 'aes-256-gcm';
    private const IV_BYTES = 12;
    private const TAG_BYTES = 16;

    private string $key;

    public function __construct(#[Autowire('%env(APP_SECRET)%')] string $appSecret)
    {
        $this->key = hash_hkdf('sha256', $appSecret, 32, 'opennexus.secrets');
    }

    public function encrypt(string $plain): string
    {
        $iv = random_bytes(self::IV_BYTES);
        $cipher = openssl_encrypt($plain, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_BYTES);

        return base64_encode($iv.$tag.$cipher);
    }

    public function decrypt(string $encoded): string
    {
        $raw = base64_decode($encoded, true) ?: '';
        $plain = strlen($raw) > self::IV_BYTES + self::TAG_BYTES
            ? openssl_decrypt(substr($raw, self::IV_BYTES + self::TAG_BYTES), self::CIPHER, $this->key, OPENSSL_RAW_DATA, substr($raw, 0, self::IV_BYTES), substr($raw, self::IV_BYTES, self::TAG_BYTES))
            : false;

        return $plain === false ? throw new \RuntimeException('Secret cannot be decrypted (APP_SECRET changed?)') : $plain;
    }
}
