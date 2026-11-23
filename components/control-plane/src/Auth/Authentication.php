<?php

declare(strict_types=1);

namespace App\Auth;

use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\ApiToken;
use App\Entity\Challenge;
use App\Entity\LoginEvent;
use App\Entity\Passkey;
use App\Entity\RecoveryCode;
use App\Entity\TotpCredential;
use App\Entity\User;
use App\Security\Secrets;
use App\Security\SecuritySettings;
use App\Security\TokenService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Everything about proving who somebody is: the second factor (TOTP, recovery codes, passkeys), the MFA step of the login, sessions and the
 * login history. Controllers only translate HTTP; the rules (rate limit, IP allow list, MFA, replay protection) are here.
 */
final class Authentication
{
    public const CHALLENGE_MINUTES = 5;
    public const RECOVERY_CODES = 10;
    private const MAX_MFA_ATTEMPTS = 5;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TokenService $tokens,
        private readonly SecuritySettings $settings,
        private readonly WebAuthn $webauthn,
        private readonly Secrets $secrets,
        private readonly Audit $audit,
        private readonly RequestStack $requests,
        #[Target('login')]
        private readonly RateLimiterFactoryInterface $loginLimiter,
        #[Target('challenge')]
        private readonly RateLimiterFactoryInterface $challengeLimiter,
    ) {
    }

    /** Creating a challenge (WebAuthn options) is allowed often, but not without limit @throws ProblemException 429 */
    public function throttle(string $key): void
    {
        $limit = $this->challengeLimiter->create($this->ip().'|'.$key)->consume();
        $limit->isAccepted() || throw new ProblemException(429, 'auth.too_many_attempts', ['retryAfter' => max(1, $limit->getRetryAfter()->getTimestamp() - time())]);
    }

    public function ip(): string
    {
        return $this->requests->getCurrentRequest()?->getClientIp() ?? '0.0.0.0';
    }

    /** @throws ProblemException 429 auth.too_many_attempts; only failed attempts count (the caller resets on success) */
    public function limit(string $key): LimiterInterface
    {
        $limiter = $this->loginLimiter->create($this->ip().'|'.$key);
        $limit = $limiter->consume();
        $limit->isAccepted() || throw new ProblemException(429, 'auth.too_many_attempts', ['retryAfter' => max(1, $limit->getRetryAfter()->getTimestamp() - time())]);

        return $limiter;
    }

    // ---- sessions and the login history

    /** A successful sign-in: the session, the history entry and the audit event @return array{token: string, expiresAt: \DateTimeImmutable} */
    public function startSession(User $user, string $method, bool $mfa, string $factor): array
    {
        $issued = $this->tokens->issue($user, $method, $mfa);
        $this->record($user, 'success', $factor, $issued['session']->getId());
        $this->audit->log('login.success', ['actor' => ['type' => 'user', 'id' => $user->getId()], 'resource' => ['type' => 'session', 'id' => $issued['session']->getId()], 'metadata' => ['method' => $method, 'mfa' => $mfa]]);

        return ['token' => $issued['token'], 'expiresAt' => $issued['expiresAt']];
    }

    public function fail(?User $user, string $result, string $factor, string $reason): void
    {
        $this->record($user, $result, $factor, null, $reason);
        $this->audit->log('login.'.$result, [
            'actor' => $user === null ? ['type' => 'system', 'id' => 'anonymous'] : ['type' => 'user', 'id' => $user->getId()],
            'result' => $result === 'blocked' ? 'denied' : 'failure',
            'severity' => 'warning',
            'metadata' => ['method' => $factor, 'reason' => $reason],
        ]);
    }

    private function record(?User $user, string $result, string $factor, ?string $sessionId, ?string $reason = null): void
    {
        $request = $this->requests->getCurrentRequest();
        $this->em->persist(new LoginEvent($user?->getId(), $result, $factor, $this->ip(), Device::describe($request?->headers->get('User-Agent')), $sessionId, $reason));
        $this->em->flush();
    }

    // ---- second factor

    public function totp(User $user): ?TotpCredential
    {
        $credential = $this->em->getRepository(TotpCredential::class)->findOneBy(['user' => $user]);

        return $credential?->isConfirmed() ? $credential : null;
    }

    /** @return list<Passkey> */
    public function passkeys(User $user): array
    {
        return $this->em->getRepository(Passkey::class)->findBy(['user' => $user], ['createdAt' => 'ASC']);
    }

    public function recoveryCodesRemaining(User $user): int
    {
        return count(array_filter($this->em->getRepository(RecoveryCode::class)->findBy(['user' => $user]), static fn (RecoveryCode $c) => !$c->isUsed()));
    }

    /** @return list<string> the second factors the user can use at sign-in: `totp`, `passkey`, `recovery` */
    public function methods(User $user): array
    {
        $methods = [];
        $this->totp($user) !== null && $methods[] = 'totp';
        $this->passkeys($user) !== [] && $methods[] = 'passkey';
        $methods !== [] && $this->recoveryCodesRemaining($user) > 0 && $methods[] = 'recovery';

        return $methods;
    }

    public function hasSecondFactor(User $user): bool
    {
        return $this->totp($user) !== null || $this->passkeys($user) !== [];
    }

    /** Checks a TOTP code; a code of a step that was accepted before is refused (replay) */
    public function verifyTotp(User $user, string $code): bool
    {
        $credential = $this->totp($user);
        if ($credential === null || preg_match('/^[0-9]{6}$/', $code) !== 1) {
            return false;
        }
        $step = Totp::verify($this->secrets->decrypt($credential->getSecret()), $code, time(), 1, $credential->getLastStep());
        if ($step === null) {
            return false;
        }
        $credential->useStep($step);
        $this->em->flush();

        return true;
    }

    /** Checks and consumes a recovery code (constant-time lookup by hash) */
    public function verifyRecovery(User $user, string $code): bool
    {
        $hash = self::recoveryHash($code);
        $match = null;
        foreach ($this->em->getRepository(RecoveryCode::class)->findBy(['user' => $user]) as $stored) {
            if (hash_equals($stored->getCodeHash(), $hash) && !$stored->isUsed()) {
                $match = $stored;
            }
        }
        if ($match === null) {
            return false;
        }
        $match->use();
        $this->em->flush();

        return true;
    }

    /** @return list<string> ten new codes (shown once); the old ones become invalid */
    public function generateRecoveryCodes(User $user): array
    {
        foreach ($this->em->getRepository(RecoveryCode::class)->findBy(['user' => $user]) as $old) {
            $this->em->remove($old);
        }
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODES; ++$i) {
            $raw = Totp::base32Encode(random_bytes(7)); // 12 characters, 56 bits
            $code = substr($raw, 0, 5).'-'.substr($raw, 5, 5);
            $codes[] = $code;
            $this->em->persist(new RecoveryCode($user, self::recoveryHash($code)));
        }
        $this->em->flush();

        return $codes;
    }

    private static function recoveryHash(string $code): string
    {
        return hash('sha256', strtoupper(str_replace(['-', ' '], '', $code)));
    }

    // ---- challenges (MFA step, WebAuthn options)

    /** @param array<string, mixed> $data */
    public function challenge(string $purpose, ?User $user, array $data = [], int $minutes = self::CHALLENGE_MINUTES, ?string $sessionId = null): Challenge
    {
        $challenge = new Challenge($purpose, $user?->getId(), $data, new \DateTimeImmutable("+{$minutes} minutes"), $sessionId);
        $this->em->persist($challenge);
        $this->em->flush();

        return $challenge;
    }

    /** Single-use: marks it used. @throws ProblemException 401 auth.challenge_invalid */
    public function takeChallenge(string $id, string $purpose, ?User $user = null, ?string $sessionId = null, bool $consume = true): Challenge
    {
        $challenge = $this->em->find(Challenge::class, $id);
        if ($challenge === null || $challenge->getPurpose() !== $purpose || !$challenge->isUsable()
            || $user !== null && $challenge->getUserId() !== $user->getId()
            || $sessionId !== null && $challenge->getSessionId() !== $sessionId) {
            throw new ProblemException(401, 'auth.challenge_invalid');
        }
        if ($consume) {
            $challenge->consume();
            $this->em->flush();
        }

        return $challenge;
    }

    /** The options the browser needs to answer with a passkey: `{optionsId, publicKey}` */
    public function passkeyRequestOptions(string $purpose, ?User $user, ?string $sessionId = null, array $extra = []): array
    {
        $challenge = WebAuthn::challenge();
        $ids = $user === null ? [] : array_map(static fn (Passkey $p) => $p->getCredentialId(), $this->passkeys($user));
        $stored = $this->challenge($purpose, $user, ['challenge' => $challenge] + $extra, sessionId: $sessionId);

        return ['optionsId' => $stored->getId(), 'publicKey' => $this->webauthn->requestOptions($challenge, $ids)];
    }

    /**
     * Verifies a passkey assertion against single-use options and returns the passkey (its counter is advanced).
     *
     * @param array<string, mixed> $credential
     *
     * @throws ProblemException 401 auth.challenge_invalid|auth.invalid_credentials
     */
    public function verifyPasskey(array $credential, string $optionsId, string $purpose, ?User $expectedUser = null, ?string $sessionId = null): Passkey
    {
        $options = $this->takeChallenge($optionsId, $purpose, null, $sessionId);
        $passkey = $this->em->getRepository(Passkey::class)->findOneBy(['credentialId' => (string) ($credential['id'] ?? '')]);
        $bound = $options->getUserId();
        if ($passkey === null || $bound !== null && $passkey->getUser()->getId() !== $bound || $expectedUser !== null && $passkey->getUser()->getId() !== $expectedUser->getId()) {
            throw new ProblemException(401, 'auth.invalid_credentials');
        }
        try {
            $count = $this->webauthn->verifyAssertion($credential, (string) $options->getData()['challenge'], $passkey);
        } catch (WebAuthnException $e) {
            $this->fail($passkey->getUser(), 'failed', 'passkey', 'webauthn: '.$e->getMessage());
            throw new ProblemException(401, 'auth.invalid_credentials');
        }
        $passkey->used($count);
        $this->em->flush();

        return $passkey;
    }

    // ---- the MFA step of the login

    /** @return array<string, mixed> `MfaChallenge` */
    public function startMfa(User $user): array
    {
        $methods = $this->methods($user);
        $mfa = $this->challenge('mfa', $user);
        $response = ['mfaRequired' => true, 'challengeId' => $mfa->getId(), 'methods' => $methods, 'expiresAt' => $mfa->getExpiresAt()->format('Y-m-d\TH:i:sp')];
        if (in_array('passkey', $methods, true)) {
            $response['passkeyOptions'] = $this->passkeyRequestOptions(Challenge::LOGIN, $user, extra: ['mfaChallengeId' => $mfa->getId()]);
        }

        return $response;
    }

    /** Counts a wrong answer to the MFA challenge; after five the challenge is gone (a new login is needed) */
    public function mfaFailed(Challenge $challenge, User $user, string $method): never
    {
        $this->fail($user, 'mfa_failed', $method, 'auth.invalid_credentials');
        if ($challenge->failed() >= self::MAX_MFA_ATTEMPTS) {
            $challenge->consume();
        }
        $this->em->flush();
        throw new ProblemException(401, 'auth.invalid_credentials');
    }

    /** Any active session of the request: the token the request came with */
    public function currentSession(): ?ApiToken
    {
        $token = $this->requests->getCurrentRequest()?->attributes->get('_token');

        return $token instanceof ApiToken ? $token : null;
    }
}
