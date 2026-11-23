<?php

declare(strict_types=1);

namespace App\Security;

use App\Api\ProblemResponder;
use App\Entity\ApiToken;
use App\Entity\Subscription;
use App\Entity\SupportAccess;
use App\Entity\User;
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
    ) {
    }

    public function supports(Request $request): bool
    {
        return str_starts_with((string) $request->headers->get('Authorization'), 'Bearer ');
    }

    public function authenticate(Request $request): Passport
    {
        $raw = substr((string) $request->headers->get('Authorization'), 7);
        $user = str_starts_with($raw, self::IMPERSONATION_PREFIX) ? $this->impersonated($raw, $request) : $this->token($raw, $request);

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
        if ($token->getSubscriptionId() === null) {
            return new Grants($base->operator, $base->customers, $base->subscriptions, $allowed);
        }
        $subscription = $this->em->find(Subscription::class, $token->getSubscriptionId());
        $role = $subscription === null ? null : ($base->operator ? Role::Operator : ($base->customers[$subscription->customerId()] ?? $base->subscriptions[$subscription->getId()] ?? null));

        return $role === null ? new Grants(false, [], [], []) : new Grants(false, [], [$subscription->getId() => $role], $allowed, $token->getProjectId());
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return $this->problems->respond($request, 401, (string) $request->attributes->get('_auth_error', 'auth.unauthorized'));
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return $this->problems->respond($request, 401, 'auth.unauthorized');
    }
}
