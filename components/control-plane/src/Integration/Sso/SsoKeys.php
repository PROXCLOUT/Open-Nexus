<?php

declare(strict_types=1);

namespace App\Integration\Sso;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The Ed25519 key that signs the portal assertions (contracts/integrations.md, section 7). Until the key management of stage 1 exists, the key is derived from the
 * control plane's own secret (HKDF, purpose `integration.sso`): stable across restarts, never stored, never shown. Only the public half is published (JWKS).
 */
final class SsoKeys
{
    private const PKCS8_PREFIX = '302e020100300506032b657004220420';
    private ?\OpenSSLAsymmetricKey $key = null;

    public function __construct(#[Autowire('%env(APP_SECRET)%')] private readonly string $appSecret)
    {
    }

    public function kid(): string
    {
        return substr(hash('sha256', $this->publicRaw()), 0, 16);
    }

    /** @return array{keys: list<array<string, string>>} */
    public function jwks(): array
    {
        return ['keys' => [['kty' => 'OKP', 'crv' => 'Ed25519', 'x' => self::b64($this->publicRaw()), 'kid' => $this->kid(), 'use' => 'sig', 'alg' => 'EdDSA']]];
    }

    public function sign(string $data): string
    {
        openssl_sign($data, $signature, $this->key(), 0) || throw new \RuntimeException('Signing failed');

        return $signature;
    }

    /** @param array<string, mixed> $claims */
    public function jwt(array $claims): string
    {
        $input = self::b64((string) json_encode(['alg' => 'EdDSA', 'typ' => 'JWT', 'kid' => $this->kid()])).'.'.self::b64((string) json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $input.'.'.self::b64($this->sign($input));
    }

    public static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private function key(): \OpenSSLAsymmetricKey
    {
        if ($this->key === null) {
            $seed = hash_hkdf('sha256', $this->appSecret, 32, 'integration.sso');
            $der = hex2bin(self::PKCS8_PREFIX).$seed;
            $this->key = openssl_pkey_get_private("-----BEGIN PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PRIVATE KEY-----\n") ?: throw new \RuntimeException('SSO key cannot be built');
        }

        return $this->key;
    }

    private function publicRaw(): string
    {
        $pem = (string) openssl_pkey_get_details($this->key())['key'];
        $der = (string) base64_decode(preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem), true);

        return substr($der, -32);
    }
}
