<?php

declare(strict_types=1);

namespace App\Hosting\Files;

use App\Security\Keys;
use App\Security\Secrets;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Short-lived signed addresses (file download, terminal WebSocket): `<base64url claims>.<base64url HMAC>`, bound to a user and a purpose,
 * valid for 60 seconds. Secret values inside (the nexusd ticket) are encrypted, the signature is HMAC-SHA256 over the claims.
 * The component that serves the address (stream relay, WebSocket relay) calls `verify()`; PHP's built-in server does not serve them.
 */
final readonly class SignedLinks
{
    public const TTL = 60;
    private string $key;

    public function __construct(Keys $keys, private Secrets $secrets, #[Autowire('%env(DEFAULT_URI)%')] private string $baseUri)
    {
        $this->key = $keys->key(Keys::SIGNED_LINKS); // HP-07: a key of its own; links live 60 s, a rotation ends them
    }

    /** @param array<string, scalar|null> $claims @param string|null $ticket secret part, stored encrypted as `tk` */
    public function make(string $purpose, array $claims, ?string $ticket = null, ?\DateTimeImmutable $now = null): string
    {
        $claims = ['p' => $purpose, 'exp' => ($now ?? new \DateTimeImmutable())->getTimestamp() + self::TTL] + $claims;
        $ticket === null || $claims['tk'] = $this->secrets->encrypt($ticket);
        $payload = rtrim(strtr(base64_encode(json_encode($claims, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

        return $payload.'.'.rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, $this->key, true)), '+/', '-_'), '=');
    }

    /** @return array<string, mixed>|null the claims (with the decrypted `ticket`), null when the signature, purpose or time is wrong */
    public function verify(string $token, string $purpose, ?\DateTimeImmutable $now = null): ?array
    {
        [$payload, $signature] = array_pad(explode('.', $token, 2), 2, '');
        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, $this->key, true)), '+/', '-_'), '=');
        if (!hash_equals($expected, $signature)) {
            return null;
        }
        $claims = json_decode(base64_decode(strtr($payload, '-_', '+/'), true) ?: '', true);
        if (!is_array($claims) || ($claims['p'] ?? null) !== $purpose || ($claims['exp'] ?? 0) < ($now ?? new \DateTimeImmutable())->getTimestamp()) {
            return null;
        }
        isset($claims['tk']) && $claims['ticket'] = $this->secrets->decrypt($claims['tk']);
        unset($claims['tk']);

        return $claims;
    }

    /** Public address of the panel with another scheme/path (`https://panel/…`, `wss://panel/…`) */
    public function url(string $scheme, string $path): string
    {
        $parts = parse_url($this->baseUri) + ['host' => 'localhost'];
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $scheme = $scheme === 'ws' && ($parts['scheme'] ?? 'http') === 'https' ? 'wss' : $scheme;
        $scheme === 'download' && $scheme = $parts['scheme'] ?? 'http';

        return "{$scheme}://{$parts['host']}{$port}{$path}";
    }
}
