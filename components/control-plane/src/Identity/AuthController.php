<?php

declare(strict_types=1);

namespace App\Identity;

use App\Api\Body;
use App\Api\Op;
use App\Api\ProblemException;
use App\Entity\Invitation;
use App\Entity\User;
use App\Entity\Wire;
use App\Security\TokenService;
use App\Security\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final class AuthController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly UserFactory $users,
        private readonly TokenService $tokens,
        #[Target('login')]
        private readonly RateLimiterFactoryInterface $loginLimiter,
    ) {
    }

    #[Op('POST', '/auth/login', 'login', 'public')]
    public function login(Request $request): JsonResponse
    {
        $body = Body::from($request);
        $email = mb_strtolower($body->string('email'));
        $password = $body->string('password', 1, 1000);

        $limiter = $this->limit($request, $email);
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        if ($user === null) {
            password_hash($password, PASSWORD_ARGON2ID); // equal effort, so timing does not reveal accounts
        }
        if ($user === null || !$user->hasPassword() || !$this->hasher->isPasswordValid($user, $password)) {
            throw new ProblemException(401, 'auth.invalid_credentials');
        }

        $limiter->reset(); // only failed attempts count

        return $this->issue($user);
    }

    /** The invitation link carries a one-time token; a new account gets its password here, an existing one must prove it. */
    #[Op('POST', '/auth/accept-invitation', 'acceptInvitation', 'public')]
    public function acceptInvitation(Request $request): JsonResponse
    {
        $body = Body::from($request);
        $token = $body->string('token', 1, 200);
        $password = $body->string('password', 12, 1000);

        $limiter = $this->limit($request, 'invitation|'.substr(hash('sha256', $token), 0, 16));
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

        return $this->issue($user);
    }

    #[Op('POST', '/auth/logout', 'logout')]
    public function logout(Request $request): Response
    {
        $this->tokens->revoke(substr((string) $request->headers->get('Authorization'), 7));

        return new Response(status: 204);
    }

    private function limit(Request $request, string $key): \Symfony\Component\RateLimiter\LimiterInterface
    {
        $limiter = $this->loginLimiter->create($request->getClientIp().'|'.$key);
        $limit = $limiter->consume();
        if (!$limit->isAccepted()) {
            throw new ProblemException(429, 'auth.too_many_attempts', ['retryAfter' => max(1, $limit->getRetryAfter()->getTimestamp() - time())]);
        }

        return $limiter;
    }

    private function issue(User $user): JsonResponse
    {
        $issued = $this->tokens->issue($user);

        return new JsonResponse(['token' => $issued['token'], 'expiresAt' => Wire::iso($issued['expiresAt'])]);
    }
}
