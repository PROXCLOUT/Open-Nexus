<?php

declare(strict_types=1);

namespace App\Security;

use App\Api\ProblemException;
use App\Api\ProblemResponder;
use App\Entity\ApiToken;
use App\Entity\ServiceAccount;
use App\Entity\Subscription;
use App\Entity\SupportAccess;
use App\Entity\User;
use App\Integration\ServiceAccount\ServiceAccounts;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * Bearer tokens: sign-in sessions, personal API tokens (restricted grants: a subset of capabilities, one scope) and impersonation tokens
 * (`nxi_…`: the request runs as the target user with exactly the target's grants, the session of the operator is not involved).
 * Puts what the rest of the request needs into the request attributes: `_token` (ApiToken) or `_impersonation` (SupportAccess).
 */
final class BearerTokenAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    public const IMPERSONATION_PREFIX = 'nxi_';

    public function __construct(
        private readonly TokenService $tokens,
        private readonly ProblemResponder $problems,
        private readonly EntityManagerInterface $em,
        private readonly ServiceAccounts $serviceAccounts,
        private readonly SessionCookie $cookie,
    ) {
    }

    public function supports(Request $request): bool
    {
        if (str_starts_with((string) $request->headers->get('Authorization'), 'Bearer ')) {
            return true;
        }
        $fromCookie = SessionCookie::token($request);
        if ($fromCookie === null) {
            return false;
        }
        if (!$this->cookie->csrfOk($request, $fromCookie)) {
            // a write without the matching X-Nexus-Csrf never runs as the user: the request goes on anonymously (a public call like the
            // sign-in still works), a protected one is answered 403 auth.csrf_failed by start()
            $request->attributes->set('_csrf_failed', true);

            return false;
        }

        return true;
    }

    public function authenticate(Request $request): Passport
    {
        $fromCookie = SessionCookie::token($request);
        if ($fromCookie !== null) {
            return $this->cookieSession($fromCookie, $request);
        }
        $raw = substr((string) $request->headers->get('Authorization'), 7);
        $user = match (true) {
            str_starts_with($raw, self::IMPERSONATION_PREFIX) => $this->impersonated($raw, $request),
            str_starts_with($raw, ServiceAccounts::PREFIX) => $this->serviceAccount($raw, $request),
            default => $this->token($raw, $request),
        };

        return new SelfValidatingPassport(new UserBadge($user->getUserIdentifier(), static fn () => $user));
    }

    /**
     * HP-04: the browser session from the HttpOnly cookie. Only a sign-in session (never a personal API token, a service account or an impersonation token,
     * those stay Bearer-only), and a write only with the matching `X-Nexus-Csrf` header.
     */
    private function cookieSession(string $raw, Request $request): Passport
    {
        $request->attributes->set('_session_cookie', true);
        if (str_starts_with($raw, self::IMPERSONATION_PREFIX) || str_starts_with($raw, ServiceAccounts::PREFIX)) {
            throw new BadCredentialsException();
        }
        $user = $this->token($raw, $request);
        $request->attributes->get('_token')?->isPersonal() && throw new BadCredentialsException();

        return new SelfValidatingPassport(new UserBadge($user->getUserIdentifier(), static fn () => $user));
    }

    private function token(string $raw, Request $request): User
    {
        $apiToken = $this->tokens->find($raw) ?? throw new BadCredentialsException();
        $user = $apiToken->getUser();
        $user->overrideGrants($apiToken->isPersonal() ? $this->restricted($user, $apiToken) : null);
        $request->attributes->set('_token', $apiToken);
        if (($apiToken->getLastSeenAt() ?? $apiToken->getCreatedAt()) < new \DateTimeImmutable('-60 seconds')) {
            $apiToken->touch();
            $this->em->flush();
        }

        return $user;
    }

    /**
     * A service account token (`nxsa_…`, ADR-0013): the request runs as the account's creator, but only with the capabilities and scope of the account and never
     * with more than the creator holds right now. Switched-off accounts, revoked or expired tokens, addresses outside the allowlist and calls over the rate limit are refused.
     */
    private function serviceAccount(string $raw, Request $request): User
    {
        $token = $this->serviceAccounts->findToken($raw) ?? throw new BadCredentialsException();
        $account = $this->em->find(ServiceAccount::class, $token->serviceAccountId) ?? throw new BadCredentialsException();
        $token->status() === 'active' || throw new BadCredentialsException();
        if (!$account->enabled) {
            $request->attributes->set('_auth_error', 'serviceaccount.disabled');
            throw new BadCredentialsException();
        }
        $ip = (string) $request->getClientIp();
        $this->serviceAccounts->ipAllowed($account, $ip) || throw new ProblemException(403, 'auth.ip_not_allowed');
        $creator = $this->em->find(User::class, $account->creatorId) ?? throw new BadCredentialsException();
        $this->serviceAccounts->rate($account, $token) || throw new ProblemException(429, 'serviceaccount.rate_limited');
        $creator->overrideGrants($this->serviceAccounts->grants($account, $creator));
        $request->attributes->set('_service_account', $account);
        $request->attributes->set('_service_account_token', $token);
        if ($token->lastUsedAt === null || $token->lastUsedAt < new \DateTimeImmutable('-60 seconds')) {
            $now = new \DateTimeImmutable();
            $token->lastUsedAt = $account->lastUsedAt = $now;
            $token->lastUsedIp = $ip;
            $this->em->flush();
        }

        return $creator;
    }

    private function impersonated(string $raw, Request $request): User
    {
        $access = $this->em->getRepository(SupportAccess::class)->findOneBy(['tokenHash' => hash('sha256', $raw), 'kind' => SupportAccess::IMPERSONATION]) ?? throw new BadCredentialsException();
        if ($access->getStatus() === 'pending_approval') {
            $request->attributes->set('_auth_error', 'impersonation.pending_approval');
            throw new BadCredentialsException();
        }
        if (!$access->isActive()) {
            $request->attributes->set('_auth_error', 'impersonation.expired');
            throw new BadCredentialsException();
        }
        $target = $access->getTargetUser() ?? throw new BadCredentialsException();
        $target->overrideGrants(null); // exactly the memberships of the target at this moment: nothing of the operator's
        $request->attributes->set('_impersonation', $access);

        return $target;
    }

    /** A personal token: only its capabilities, only its scope, never more than the owner has at this moment */
    private function restricted(User $user, ApiToken $token): Grants
    {
        $base = $user->grants();
        $allowed = $token->getCapabilities() ?? [];
        $base->operatorCaps === null || $allowed = array_values(array_intersect($allowed, $base->operatorCaps));
        $allowed = array_values(array_diff($allowed, ['content.access', 'system.purge']));
        if ($token->getSubscriptionId() === null) {
            return new Grants($base->operator, $base->customers, $base->subscriptions, $allowed, operatorCaps: $base->operatorCaps);
        }
        $subscription = $this->em->find(Subscription::class, $token->getSubscriptionId());
        $role = $subscription === null ? null : ($base->operator ? Role::Operator : ($base->customers[$subscription->customerId()] ?? $base->subscriptions[$subscription->getId()] ?? null));

        return $role === null ? new Grants(false, [], [], []) : new Grants(false, [], [$subscription->getId() => $role], $allowed, $token->getProjectId());
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        if ($request->attributes->get('_session_cookie')) {
            // an ended cookie session: the request goes on anonymously (a public call like the sign-in still works, a protected one gets the
            // ordinary 401 from start()), and the answer removes the dead cookies (SessionCookie::onResponse)
            $request->attributes->set(SessionCookie::CLEAR, true);

            return null;
        }

        return $this->problems->respond($request, 401, (string) $request->attributes->get('_auth_error', 'auth.unauthorized'));
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return $request->attributes->get('_csrf_failed')
            ? $this->problems->respond($request, 403, 'auth.csrf_failed')
            : $this->problems->respond($request, 401, 'auth.unauthorized');
    }
}
