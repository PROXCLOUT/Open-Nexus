<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The short-lived (5 minutes) proof of a fresh re-authentication (`POST /auth/reauth`), sent as `X-Nexus-Reauth`.
 * Stateless: an HMAC over user, session and expiry, so it is bound to one person and one session and can be used repeatedly until it expires.
 */
final readonly class ReauthTokens
{
    public const LIFETIME_SECONDS = 300;
    private string $key;

    public function __construct(#[Autowire('%env(APP_SECRET)%')] string $appSecret)
    {
        $this->key = hash_hkdf('sha256', $appSecret, 32, 'opennexus.reauth');
    }

    /** @return array{token: string, expiresAt: \DateTimeImmutable} */
    public function issue(string $userId, string $sessionId, string $method, ?\DateTimeImmutable $now = null): array
    {
        $expires = ($now ?? new \DateTimeImmutable())->modify('+'.self::LIFETIME_SECONDS.' seconds');
        $payload = rtrim(strtr(base64_encode(json_encode(['u' => $userId, 's' => $sessionId, 'e' => $expires->getTimestamp(), 'm' => $method], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

        return ['token' => $payload.'.'.$this->sign($payload), 'expiresAt' => $expires];
    }

    public function valid(string $token, string $userId, string $sessionId, ?\DateTimeImmutable $now = null): bool
    {
        [$payload, $signature] = array_pad(explode('.', $token, 2), 2, '');
        if ($payload === '' || !hash_equals($this->sign($payload), $signature)) {
            return false;
        }
        $data = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true);

        return is_array($data)
            && hash_equals((string) ($data['u'] ?? ''), $userId)
            && hash_equals((string) ($data['s'] ?? ''), $sessionId)
            && (int) ($data['e'] ?? 0) > ($now ?? new \DateTimeImmutable())->getTimestamp();
    }

    /** The method of the proof (`password`, `totp`, `passkey`) a token was issued for; null for a token that is not valid (see `valid`) or has none. */
    public function method(string $token): ?string
    {
        [$payload] = array_pad(explode('.', $token, 2), 2, '');
        $data = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true);

        return is_array($data) && is_string($data['m'] ?? null) ? $data['m'] : null;
    }

    private function sign(string $payload): string
    {
        return rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, $this->key, true)), '+/', '-_'), '=');
    }
}
