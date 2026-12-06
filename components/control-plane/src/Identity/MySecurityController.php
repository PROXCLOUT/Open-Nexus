<?php

declare(strict_types=1);

namespace App\Identity;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Auth\Authentication;
use App\Auth\Device;
use App\Auth\Totp;
use App\Auth\WebAuthn;
use App\Auth\WebAuthnException;
use App\Entity\ApiToken;
use App\Entity\Challenge;
use App\Entity\LoginEvent;
use App\Entity\Passkey;
use App\Entity\Project;
use App\Entity\Subscription;
use App\Entity\TotpCredential;
use App\Entity\User;
use App\Entity\Wire;
use App\Event\Events;
use App\Security\Access;
use App\Security\Capabilities;
use App\Security\Secrets;
use App\Security\SecuritySettings;
use App\Security\TokenService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** The security of one's own account: sessions and devices, login history, TOTP and recovery codes, passkeys, personal API tokens. */
final class MySecurityController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Authentication $auth,
        private readonly TokenService $tokens,
        private readonly Secrets $secrets,
        private readonly WebAuthn $webauthn,
        private readonly SecuritySettings $settings,
        private readonly Access $access,
        private readonly Audit $audit,
        private readonly Events $events,
        private readonly \App\Security\OperatorPasskeyPolicy $passkeyPolicy,
    ) {
    }

    // ---- sessions and login history

    #[Op('GET', '/me/sessions', 'listMySessions', 'authenticated')]
    public function sessions(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $current = $this->auth->currentSession()?->getId();
        $qb = $this->em->createQueryBuilder()->select('t')->from(ApiToken::class, 't')
            ->where('t.user = :u AND t.kind = :k AND t.revokedAt IS NULL AND t.expiresAt > :now')
            ->setParameter('u', $user)->setParameter('k', ApiToken::SESSION)->setParameter('now', new \DateTimeImmutable());

        return $this->json(Page::from($request)->query($qb, 't', ['t.userAgent', 't.ip'], ['lastSeenAt' => 't.lastSeenAt', 'createdAt' => 't.createdAt'], '-lastSeenAt', fn (ApiToken $t) => [
            'id' => $t->getId(),
            'current' => $t->getId() === $current,
            'device' => Wire::object(Device::describe($t->getUserAgent())),
            'ip' => $t->getIp() ?? '',
            'country' => null,
            'method' => $t->getMethod(),
            'mfa' => $t->hasMfa(),
            'createdAt' => Wire::iso($t->getCreatedAt()),
            'lastSeenAt' => Wire::iso($t->getLastSeenAt() ?? $t->getCreatedAt()),
            'expiresAt' => Wire::iso($t->getExpiresAt()),
        ]));
    }

    #[Op('POST', '/me/sessions/revoke-others', 'revokeOtherSessions', 'authenticated')]
    public function revokeOthers(#[CurrentUser] User $user): JsonResponse
    {
        $current = $this->auth->currentSession() ?? throw new ProblemException(403, 'auth.forbidden');
        $count = $this->tokens->revokeOthers($user, $current);
        $this->audit->log('session.revoked', ['actor' => ['type' => 'user', 'id' => $user->getId()], 'metadata' => ['count' => $count, 'scope' => 'others']]);
        $count > 0 && $this->events->publish('session.revoked', ['count' => $count], ['userId' => $user->getId()]);

        return $this->json(['revoked' => $count]);
    }

    #[Op('DELETE', '/me/sessions/{sessionId}', 'revokeMySession', 'authenticated')]
    public function revoke(string $sessionId, #[CurrentUser] User $user): Response
    {
        $session = $this->em->getRepository(ApiToken::class)->findOneBy(['id' => $sessionId, 'user' => $user, 'kind' => ApiToken::SESSION]);
        ($session === null || $session->status() !== 'active') && throw ProblemException::notFound('session.not_found');
        $session->revoke();
        $this->em->flush();
        $this->audit->log('session.revoked', ['actor' => ['type' => 'user', 'id' => $user->getId()], 'resource' => ['type' => 'session', 'id' => $sessionId]]);
        $this->events->publish('session.revoked', ['count' => 1], ['userId' => $user->getId(), 'sessionId' => $sessionId]);

        return new Response(status: 204);
    }

    #[Op('GET', '/me/login-history', 'listLoginHistory', 'authenticated')]
    public function history(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $qb = $this->em->createQueryBuilder()->select('e')->from(LoginEvent::class, 'e')->where('e.userId = :u')->setParameter('u', $user->getId());
        if (is_string($result = $request->query->get('result'))) {
            in_array($result, ['success', 'failed', 'mfa_failed', 'blocked'], true) || throw ProblemException::invalid('result', 'success, failed, mfa_failed or blocked');
            $qb->andWhere('e.result = :r')->setParameter('r', $result);
        }

        return $this->json(Page::from($request)->query($qb, 'e', ['e.ip'], ['at' => 'e.at'], '-at', static fn (LoginEvent $e) => $e->toArray()));
    }

    // ---- MFA

    #[Op('GET', '/me/mfa', 'getMfaStatus', 'authenticated')]
    public function mfa(#[CurrentUser] User $user): JsonResponse
    {
        $totp = $this->auth->totp($user);
        $required = $this->settings->mfaRequirementFor($user);

        return $this->json([
            'totp' => ['enabled' => $totp !== null, 'enrolledAt' => Wire::iso($totp?->getConfirmedAt())],
            'passkeys' => count($this->auth->passkeys($user)),
            'recoveryCodesRemaining' => $this->auth->recoveryCodesRemaining($user),
            'required' => $required['required'],
            'requiredBy' => $required['by'],
        ]);
    }

    #[Op('POST', '/me/mfa/totp', 'startTotpEnrollment', 'authenticated')]
    public function startTotp(#[CurrentUser] User $user): JsonResponse
    {
        $this->auth->totp($user) !== null && throw ProblemException::conflict('mfa.already_enabled');
        foreach ($this->em->getRepository(TotpCredential::class)->findBy(['user' => $user]) as $pending) {
            $this->em->remove($pending); // a running enrollment is replaced
        }
        $secret = Totp::generateSecret();
        $this->em->persist($credential = new TotpCredential($user, $this->secrets->encrypt($secret)));
        $this->em->flush();

        return $this->json([
            'enrollmentId' => $credential->getId(),
            'secret' => $secret,
            'otpauthUri' => Totp::uri($secret, $user->getEmail()),
            'expiresAt' => Wire::iso($credential->getCreatedAt()->modify('+10 minutes')),
        ]);
    }

    #[Op('POST', '/me/mfa/totp/verify', 'verifyTotpEnrollment', 'authenticated')]
    public function verifyTotp(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $body = Body::from($request);
        $code = $body->string('code', 6, 6);
        $limiter = $this->auth->limit('totp-enroll|'.$user->getId());
        $pending = $this->em->getRepository(TotpCredential::class)->findOneBy(['id' => $body->string('enrollmentId', 1, 26), 'user' => $user]);
        ($pending === null || $pending->isConfirmed() || $pending->getCreatedAt() < new \DateTimeImmutable('-10 minutes')) && throw ProblemException::notFound('enrollment.not_found');
        $step = Totp::verify($this->secrets->decrypt($pending->getSecret()), $code, time());
        $step === null && throw new ProblemException(401, 'auth.invalid_credentials');
        $limiter->reset();
        $first = $this->auth->recoveryCodesRemaining($user) === 0;
        $pending->confirm($step);
        $this->em->flush();
        $codes = $first ? $this->auth->generateRecoveryCodes($user) : null;
        $this->audit->log('mfa.enabled', ['actor' => ['type' => 'user', 'id' => $user->getId()], 'metadata' => ['method' => 'totp']]);
        $this->events->publish('mfa.enabled', ['method' => 'totp'], ['userId' => $user->getId()]);

        return $this->json(['enabled' => true, 'recoveryCodes' => $codes === null ? null : ['codes' => $codes, 'generatedAt' => Wire::iso(new \DateTimeImmutable())]]);
    }

    #[Op('DELETE', '/me/mfa/totp', 'disableTotp', 'authenticated')]
    public function disableTotp(#[CurrentUser] User $user): Response
    {
        $totp = $this->auth->totp($user) ?? throw ProblemException::notFound('mfa.not_enabled');
        $this->settings->mfaRequirementFor($user)['required'] && $this->auth->passkeys($user) === [] && throw ProblemException::conflict('mfa.required');
        $this->em->remove($totp);
        $this->em->flush();
        $this->audit->log('mfa.disabled', ['actor' => ['type' => 'user', 'id' => $user->getId()], 'severity' => 'warning', 'metadata' => ['method' => 'totp']]);
        $this->events->publish('mfa.disabled', ['method' => 'totp'], ['userId' => $user->getId()]);

        return new Response(status: 204);
    }

    #[Op('POST', '/me/mfa/recovery-codes', 'regenerateRecoveryCodes', 'authenticated')]
    public function recoveryCodes(#[CurrentUser] User $user): JsonResponse
    {
        $this->auth->hasSecondFactor($user) || throw ProblemException::conflict('mfa.not_enabled');
        $codes = $this->auth->generateRecoveryCodes($user);
        $this->audit->log('mfa.recovery_codes_regenerated', ['actor' => ['type' => 'user', 'id' => $user->getId()]]);

        return $this->json(['codes' => $codes, 'generatedAt' => Wire::iso(new \DateTimeImmutable())]);
    }

    // ---- passkeys

    #[Op('GET', '/me/passkeys', 'listPasskeys', 'authenticated')]
    public function passkeys(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $qb = $this->em->createQueryBuilder()->select('p')->from(Passkey::class, 'p')->where('p.user = :u')->setParameter('u', $user);

        return $this->json(Page::from($request)->query($qb, 'p', ['p.name'], ['createdAt' => 'p.createdAt', 'name' => 'p.name'], 'createdAt', static fn (Passkey $p) => $p->toArray()));
    }

    #[Op('POST', '/me/passkeys/options', 'getPasskeyRegistrationOptions', 'authenticated')]
    public function passkeyOptions(#[CurrentUser] User $user): JsonResponse
    {
        $challenge = WebAuthn::challenge();
        $stored = $this->auth->challenge(Challenge::REGISTER, $user, ['challenge' => $challenge]);

        return $this->json(['optionsId' => $stored->getId(), 'publicKey' => $this->webauthn->creationOptions($user, $challenge, $this->auth->passkeys($user))]);
    }

    #[Op('POST', '/me/passkeys', 'registerPasskey', 'authenticated')]
    public function registerPasskey(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $body = Body::from($request);
        $options = $this->auth->takeChallenge($body->string('optionsId', 1, 26), Challenge::REGISTER, $user);
        try {
            $verified = $this->webauthn->verifyRegistration($body->object('credential'), (string) $options->getData()['challenge']);
        } catch (WebAuthnException) {
            throw new ProblemException(422, 'passkey.invalid');
        }
        $this->em->getRepository(Passkey::class)->findOneBy(['credentialId' => $verified['credentialId']]) !== null && throw ProblemException::conflict('passkey.exists');
        $this->em->persist($passkey = new Passkey($user, $verified['credentialId'], $verified['publicKeyPem'], $verified['alg'], $verified['signCount'], $body->string('name', 1, 60), $verified['transports'], $verified['backedUp']));
        $this->em->flush();
        $this->audit->log('passkey.registered', ['actor' => ['type' => 'user', 'id' => $user->getId()], 'resource' => ['type' => 'passkey', 'id' => $passkey->getId()], 'metadata' => ['credential_id' => $verified['credentialId']]]);
        $this->events->publish('passkey.registered', ['name' => $passkey->toArray()['name']], ['userId' => $user->getId()]);

        return $this->json($passkey->toArray(), 201);
    }

    #[Op('DELETE', '/me/passkeys/{passkeyId}', 'deletePasskey', 'authenticated')]
    public function deletePasskey(string $passkeyId, #[CurrentUser] User $user): Response
    {
        $passkey = $this->em->getRepository(Passkey::class)->findOneBy(['id' => $passkeyId, 'user' => $user]) ?? throw ProblemException::notFound('passkey.not_found');
        $this->settings->mfaRequirementFor($user)['required'] && $this->auth->totp($user) === null && count($this->auth->passkeys($user)) === 1 && throw ProblemException::conflict('mfa.required');
        // an operator keeps at least one passkey (HP-10): the last one cannot be removed, add the new one first
        $this->passkeyPolicy->required() && $user->isOperator() && count($this->auth->passkeys($user)) === 1 && throw ProblemException::conflict('auth.operator_passkey_required');
        $this->em->remove($passkey);
        $this->em->flush();
        $this->audit->log('passkey.deleted', ['actor' => ['type' => 'user', 'id' => $user->getId()], 'severity' => 'warning', 'resource' => ['type' => 'passkey', 'id' => $passkeyId]]);

        return new Response(status: 204);
    }

    // ---- personal API tokens

    #[Op('GET', '/me/tokens', 'listApiTokens', 'authenticated')]
    public function listTokens(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $qb = $this->em->createQueryBuilder()->select('t')->from(ApiToken::class, 't')->where('t.user = :u AND t.kind = :k')->setParameter('u', $user)->setParameter('k', ApiToken::PERSONAL);

        return $this->json(Page::from($request)->query($qb, 't', ['t.name'], ['createdAt' => 't.createdAt', 'expiresAt' => 't.expiresAt', 'lastUsedAt' => 't.lastSeenAt'], '-createdAt', fn (ApiToken $t) => $this->tokenView($t)));
    }

    #[Op('POST', '/me/tokens', 'createApiToken', 'authenticated')]
    public function createToken(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $body = Body::from($request);
        $name = $body->string('name', 1, 80);
        $capabilities = array_values(array_unique($body->optionalList('capabilities', 1, 200) ?? throw ProblemException::invalid('capabilities', 'at least one capability')));
        $subscriptionId = $body->optionalString('subscriptionId', 1, 26);
        $projectId = $body->optionalString('projectId', 1, 26);
        $projectId !== null && $subscriptionId === null && throw ProblemException::invalid('projectId', 'requires subscriptionId');
        $days = $body->optionalInt('expiresInDays', 1, TokenService::MAX_PERSONAL_DAYS) ?? 30;

        $subscription = $subscriptionId === null ? null : $this->access->load(Subscription::class, $subscriptionId, 'subscription.read');
        $project = null;
        if ($projectId !== null) {
            $project = $this->access->load(Project::class, $projectId, 'project.read');
            $project->subscriptionId() === $subscriptionId || throw ProblemException::invalid('projectId', 'does not belong to the subscription');
        }
        foreach ($capabilities as $capability) {
            is_string($capability) && Capabilities::exists($capability) && !in_array($capability, Capabilities::META, true) || throw ProblemException::invalid('capabilities', 'unknown capability');
            $user->grants()->has($capability, $project ?? $subscription) || throw new ProblemException(422, 'token.capability_not_held', ['capability' => $capability]);
        }
        $issued = $this->tokens->issuePersonal($user, $name, $capabilities, $subscription?->getId(), $project?->getId(), $days);
        $this->audit->log('token.created', [
            'actor' => ['type' => 'user', 'id' => $user->getId()], 'resource' => ['type' => 'api_token', 'id' => $issued['apiToken']->getId()], 'subscription_id' => $subscription?->getId(), 'customer_id' => $subscription?->customerId(),
            'project_id' => $project?->getId(), 'metadata' => ['prefix' => $issued['apiToken']->getPrefix(), 'capabilities' => count($capabilities), 'expires_in_days' => $days],
        ]);

        return $this->json($this->tokenView($issued['apiToken']) + ['token' => $issued['token']], 201);
    }

    #[Op('DELETE', '/me/tokens/{tokenId}', 'revokeApiToken', 'authenticated')]
    public function revokeToken(string $tokenId, #[CurrentUser] User $user): Response
    {
        $token = $this->em->getRepository(ApiToken::class)->findOneBy(['id' => $tokenId, 'user' => $user, 'kind' => ApiToken::PERSONAL]) ?? throw ProblemException::notFound('token.not_found');
        $token->revoke();
        $this->em->flush();
        $this->audit->log('token.revoked', ['actor' => ['type' => 'user', 'id' => $user->getId()], 'resource' => ['type' => 'api_token', 'id' => $tokenId], 'metadata' => ['prefix' => $token->getPrefix()]]);

        return new Response(status: 204);
    }

    /** @return array<string, mixed> `ApiToken` */
    private function tokenView(ApiToken $t): array
    {
        return [
            'id' => $t->getId(),
            'name' => $t->getName(),
            'prefix' => $t->getPrefix(),
            'capabilities' => $t->getCapabilities() ?? [],
            'subscriptionId' => $t->getSubscriptionId(),
            'projectId' => $t->getProjectId(),
            'status' => $t->status(),
            'createdAt' => Wire::iso($t->getCreatedAt()),
            'expiresAt' => Wire::iso($t->getExpiresAt()),
            'lastUsedAt' => Wire::iso($t->getLastSeenAt() !== null && $t->getLastSeenAt() > $t->getCreatedAt() ? $t->getLastSeenAt() : null),
        ];
    }
}
