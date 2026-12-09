<?php

declare(strict_types=1);

namespace App\Identity;

use App\Api\Body;
use App\Api\Op;
use App\Api\ProblemException;
use App\Auth\Authentication;
use App\Auth\WebAuthn;
use App\Entity\Challenge;
use App\Entity\Invitation;
use App\Entity\User;
use App\Entity\Wire;
use App\Security\SecuritySettings;
use App\Security\SessionCookie;
use App\Security\TokenService;
use App\Security\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Sign-in: password (and the MFA step), passkey, invitation, logout. A user with a second factor gets an `MfaChallenge` instead of a token;
 * the token comes with `POST /auth/mfa/verify`. Every attempt lands in the login history and the audit chain.
 */
final class AuthController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly UserFactory $users,
        private readonly TokenService $tokens,
        private readonly Authentication $auth,
        private readonly SecuritySettings $settings,
        private readonly WebAuthn $webauthn,
        private readonly SessionCookie $cookie,
    ) {
    }

    #[Op('POST', '/auth/login', 'login', 'public')]
    public function login(Request $request): JsonResponse
    {
        $body = Body::from($request);
        $email = mb_strtolower($body->string('email'));
        $password = $body->string('password', 1, 1000);

        $limiter = $this->auth->limit($email);
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        if ($user === null) {
            password_hash($password, PASSWORD_ARGON2ID); // equal effort, so timing does not reveal accounts
        }
        if ($user === null || !$user->hasPassword() || !$this->hasher->isPasswordValid($user, $password)) {
            $this->auth->fail($user, 'failed', 'password', 'auth.invalid_credentials');
            throw new ProblemException(401, 'auth.invalid_credentials');
        }
        $this->assertIpAllowed($user, 'password');
        $limiter->reset(); // only failed attempts count

        if ($this->auth->hasSecondFactor($user)) {
            return new JsonResponse($this->auth->startMfa($user));
        }

        return $this->issue($user, 'password', false, 'password');
    }

    #[Op('POST', '/auth/mfa/verify', 'verifyMfa', 'public')]
    public function verifyMfa(Request $request): JsonResponse
    {
        $body = Body::from($request);
        $method = $body->string('method');
        in_array($method, ['totp', 'recovery', 'passkey'], true) || throw ProblemException::invalid('method', 'totp, recovery or passkey');
        $challengeId = $body->string('challengeId', 1, 26);
        $limiter = $this->auth->limit('mfa|'.$challengeId);

        $challenge = $this->auth->takeChallenge($challengeId, Challenge::MFA, consume: false);
        $user = $this->em->find(User::class, (string) $challenge->getUserId()) ?? throw new ProblemException(401, 'auth.challenge_invalid');
        $ok = match ($method) {
            'totp' => $this->auth->verifyTotp($user, $body->string('code', 6, 6)),
            'recovery' => $this->auth->verifyRecovery($user, $body->string('code', 8, 32)),
            'passkey' => $this->verifyMfaPasskey($body, $user, $challengeId),
        };
        $ok || $this->auth->mfaFailed($challenge, $user, $method);
        $this->assertIpAllowed($user, $method);
        $challenge->consume();
        $limiter->reset();

        return $this->issue($user, 'password', true, $method);
    }

    #[Op('POST', '/auth/passkey/options', 'getPasskeyLoginOptions', 'public')]
    public function passkeyOptions(Request $request): JsonResponse
    {
        $email = Body::from($request)->optionalString('email', 3, 255);
        $this->auth->throttle('passkey-options');
        $user = $email === null ? null : $this->em->getRepository(User::class)->findOneBy(['email' => mb_strtolower($email)]);
        if ($email !== null && ($user === null || $this->auth->passkeys($user) === [])) {
            // unknown or without passkey: indistinguishable from a known one (a stable fake credential id per address), never an enumeration
            $challenge = WebAuthn::challenge();
            $stored = $this->auth->challenge(Challenge::LOGIN, null, ['challenge' => $challenge, 'decoy' => true]);
            $options = $this->webauthn->requestOptions($challenge, [WebAuthn::b64(hash_hmac('sha256', mb_strtolower($email), 'decoy', true))]);

            return new JsonResponse(['optionsId' => $stored->getId(), 'publicKey' => $options]);
        }

        return new JsonResponse($this->auth->passkeyRequestOptions(Challenge::LOGIN, $user));
    }

    #[Op('POST', '/auth/passkey/verify', 'verifyPasskeyLogin', 'public')]
    public function verifyPasskey(Request $request): JsonResponse
    {
        $body = Body::from($request);
        $credential = $body->object('credential');
        $limiter = $this->auth->limit('passkey|'.substr(hash('sha256', (string) ($credential['id'] ?? '')), 0, 16));
        $passkey = $this->auth->verifyPasskey($credential, $body->string('optionsId', 1, 26), Challenge::LOGIN);
        $user = $passkey->getUser();
        $this->assertIpAllowed($user, 'passkey');
        $limiter->reset();

        return $this->issue($user, 'passkey', true, 'passkey'); // a passkey with user verification is both factors
    }

    /** The invitation link carries a one-time token; a new account gets its password here, an existing one must prove it. */
    #[Op('POST', '/auth/accept-invitation', 'acceptInvitation', 'public')]
    public function acceptInvitation(Request $request): JsonResponse
    {
        $body = Body::from($request);
        $token = $body->string('token', 1, 200);
        $password = $body->string('password', 12, 1000);

        $limiter = $this->auth->limit('invitation|'.substr(hash('sha256', $token), 0, 16));
        $invitation = $this->em->getRepository(Invitation::class)->findOneBy(['tokenHash' => hash('sha256', $token)]);
        if ($invitation === null || $invitation->isExpired()) {
            throw ProblemException::notFound('invitation.invalid');
        }
        $membership = $invitation->getMembership();
        $user = $membership->getUser();

        if ($user->hasPassword()) {
            $this->hasher->isPasswordValid($user, $password) || throw new ProblemException(401, 'auth.invalid_credentials');
        } else {
            $this->users->setPassword($user, $password);
            $user->setName($body->optionalString('name', 1, 255) ?? $user->getName());
        }
        $membership->activate();
        $this->em->remove($invitation);
        $this->em->flush();
        $limiter->reset();

        return $this->issue($user, 'invitation', false, 'password');
    }

    #[Op('POST', '/auth/logout', 'logout')]
    public function logout(Request $request): Response
    {
        $this->tokens->revoke(SessionCookie::token($request) ?? substr((string) $request->headers->get('Authorization'), 7));

        return $this->cookie->clear(new Response(status: 204));
    }

    private function verifyMfaPasskey(Body $body, User $user, string $challengeId): bool
    {
        $optionsId = $body->string('optionsId', 1, 26);
        $options = $this->em->find(Challenge::class, $optionsId);
        if ($options === null || ($options->getData()['mfaChallengeId'] ?? null) !== $challengeId) {
            return false;
        }
        try {
            $this->auth->verifyPasskey($body->object('credential'), $optionsId, Challenge::LOGIN, $user);
        } catch (ProblemException) {
            return false;
        }

        return true;
    }

    /** @throws ProblemException 403 auth.ip_not_allowed */
    private function assertIpAllowed(User $user, string $factor): void
    {
        if (!$this->settings->ipAllowed($user, $this->auth->ip())) {
            $this->auth->fail($user, 'blocked', $factor, 'auth.ip_not_allowed');
            throw new ProblemException(403, 'auth.ip_not_allowed');
        }
    }

    private function issue(User $user, string $method, bool $mfa, string $factor): JsonResponse
    {
        $issued = $this->auth->startSession($user, $method, $mfa, $factor);

        // HP-04: the browser keeps the session in the HttpOnly cookie; the body keeps the token for API clients (contract unchanged)
        return $this->cookie->attach(new JsonResponse(['token' => $issued['token'], 'expiresAt' => Wire::iso($issued['expiresAt'])]), $issued['token'], $issued['expiresAt']);
    }
}
