<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Encrypts secrets at rest (environment secrets, database passwords, one-time job results): AES-256-GCM with the `secrets` key of {@see Keys} (HP-07).
 *
 * Format `v2.<kid>.<base64(iv|tag|ciphertext)>`; the associated data binds format, key id and the caller's context (`v2|<kid>|<context>`), so a
 * ciphertext neither decrypts under another key id nor in another context. The format before HP-07 (plain base64, key derived from `APP_SECRET`, no AAD)
 * is still read; `needsRewrap()` finds it and `bin/console nexus:secrets:rewrap` replaces it.
 */
final readonly class Secrets
{
    private const CIPHER = 'aes-256-gcm';
    private const IV_BYTES = 12;
    private const TAG_BYTES = 16;
    private const PREFIX = 'v2.';

    public function __construct(private Keys $keys)
    {
    }

    public function encrypt(string $plain, string $context = ''): string
    {
        $kid = $this->keys->activeKid(Keys::SECRETS);
        $iv = random_bytes(self::IV_BYTES);
        $cipher = openssl_encrypt($plain, self::CIPHER, $this->keys->key(Keys::SECRETS), OPENSSL_RAW_DATA, $iv, $tag, self::aad($kid, $context), self::TAG_BYTES);

        return self::PREFIX.$kid.'.'.base64_encode($iv.$tag.$cipher);
    }

    public function decrypt(string $encoded, string $context = ''): string
    {
        return $this->tryDecrypt($encoded, $context) ?? throw new \RuntimeException('Secret cannot be decrypted (key missing from the keyring, or APP_SECRET changed?)');
    }

    public function tryDecrypt(string $encoded, string $context = ''): ?string
    {
        $keys = $this->keys->keys(Keys::SECRETS);
        if (str_starts_with($encoded, self::PREFIX)) {
            $parts = explode('.', $encoded, 3);
            $kid = $parts[1] ?? '';
            $key = $keys[$kid] ?? null;

            return $key === null || count($parts) !== 3 ? null : self::open((string) $parts[2], $key, self::aad($kid, $context));
        }

        return self::open($encoded, $keys[Keys::LEGACY_KID], ''); // before HP-07: always the APP_SECRET key, no AAD
    }

    /** True if the value is a readable ciphertext that is not under the active key (legacy format or an older kid). */
    public function needsRewrap(string $encoded, string $context = ''): bool
    {
        $active = self::PREFIX.$this->keys->activeKid(Keys::SECRETS).'.';

        return !str_starts_with($encoded, $active) && $this->tryDecrypt($encoded, $context) !== null;
    }

    private static function aad(string $kid, string $context): string
    {
        return 'v2|'.$kid.'|'.$context;
    }

    private static function open(string $b64, string $key, string $aad): ?string
    {
        $raw = base64_decode($b64, true) ?: '';
        if (strlen($raw) <= self::IV_BYTES + self::TAG_BYTES) {
            return null;
        }
        $plain = openssl_decrypt(substr($raw, self::IV_BYTES + self::TAG_BYTES), self::CIPHER, $key, OPENSSL_RAW_DATA, substr($raw, 0, self::IV_BYTES), substr($raw, self::IV_BYTES, self::TAG_BYTES), $aad);

        return $plain === false ? null : $plain;
    }
}
