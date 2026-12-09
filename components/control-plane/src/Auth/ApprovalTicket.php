<?php

declare(strict_types=1);

namespace App\Auth;

use App\Entity\User;
use App\Nexusd\Signer;

/**
 * The access ticket of the approval page of nexusd (ADR-0017 addendum 2026-11-28): the page only works for a signed-in operator who was sent there by the
 * panel. The control plane signs a short-lived claim set with the Ed25519 key every nexusd already trusts (`--trusted-keys`); nexusd verifies it itself
 * (`components/nexusd/internal/approvepage/access.go`): signature, audience, expiry, purpose, binding to operation/target/nonce and single use.
 * It travels in the URL fragment, never in a query or header a server could log.
 *
 * Wire format: base64url(JSON claims) "." base64url(Ed25519 signature over DOMAIN + the first part).
 */
final readonly class ApprovalTicket
{
    public const LIFETIME_SECONDS = 300;
    public const DOMAIN = "opennexus.approval-ticket.v1\n";
    public const APPROVE = 'approve';
    public const REGISTER = 'register';

    public function __construct(private Signer $signer)
    {
    }

    /**
     * @param string      $audience origin of the approval page the ticket is for
     * @param string|null $target   the signed target string (`batch:a,b` for a batch) of an `approve` ticket
     *
     * @return array{ticket: string, expiresAt: int}
     */
    public function issue(User $user, string $purpose, string $audience, ?string $op = null, ?string $target = null, ?string $nonce = null, ?string $notAfter = null, ?int $now = null): array
    {
        $now ??= time();
        $claims = [
            'v' => 1, 'p' => $purpose, 'aud' => $audience, 'u' => $user->getId(), 'e' => $user->getEmail(),
            'j' => bin2hex(random_bytes(16)), 'iat' => $now, 'x' => $now + self::LIFETIME_SECONDS,
        ] + ($purpose === self::APPROVE ? ['op' => $op, 't' => $target, 'n' => $nonce, 'na' => $notAfter] : []);
        $payload = self::b64(json_encode($claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        $ticket = $payload.'.'.self::b64((string) base64_decode($this->signer->sign(self::DOMAIN.$payload), true));
        $pq = $this->signer->signPq(self::DOMAIN.$payload); // HP-08: third part, mandatory once nexusd trusts an ML-DSA-65 key
        $pq === null || $ticket .= '.'.self::b64((string) base64_decode($pq, true));

        return ['ticket' => $ticket, 'expiresAt' => $claims['x']];
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
