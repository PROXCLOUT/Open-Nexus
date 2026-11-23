<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\User;
use App\Entity\Wire;
use App\Security\TokenService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

final class AuthController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly TokenService $tokens,
        #[Target('login')]
        private readonly RateLimiterFactoryInterface $loginLimiter,
    ) {
    }

    #[Route('/auth/login', methods: 'POST')]
    public function login(Request $request): JsonResponse
    {
        $body = Body::from($request);
        $email = mb_strtolower($body->string('email'));
        $password = $body->string('password', 1, 1000);

        $limiter = $this->loginLimiter->create($request->getClientIp().'|'.$email);
        $limit = $limiter->consume();
        if (!$limit->isAccepted()) {
            throw new ProblemException(429, 'auth.too_many_attempts', ['retryAfter' => max(1, $limit->getRetryAfter()->getTimestamp() - time())]);
        }

        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        if ($user === null) {
            password_hash($password, PASSWORD_ARGON2ID); // equal effort, so timing does not reveal accounts
        }
        if ($user === null || !$this->hasher->isPasswordValid($user, $password)) {
            throw new ProblemException(401, 'auth.invalid_credentials');
        }

        $limiter->reset(); // only failed attempts count
        $issued = $this->tokens->issue($user);

        return new JsonResponse(['token' => $issued['token'], 'expiresAt' => Wire::iso($issued['expiresAt'])]);
    }

    #[Route('/auth/logout', methods: 'POST')]
    public function logout(Request $request): Response
    {
        $this->tokens->revoke(substr((string) $request->headers->get('Authorization'), 7));

        return new Response(status: 204);
    }
}
