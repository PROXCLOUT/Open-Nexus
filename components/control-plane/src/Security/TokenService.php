<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\ApiToken;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/** Issues, finds and revokes bearer tokens: sign-in sessions (`session`) and personal API tokens (`personal`). Only hashes are stored. */
final readonly class TokenService
{
    public const PERSONAL_PREFIX = 'nxp_';
    public const MAX_PERSONAL_DAYS = 90;

    public function __construct(private EntityManagerInterface $em, private RequestStack $requests, private SecuritySettings $settings)
    {
    }

    /**
     * A sign-in session; the lifetime is what the shortest security setting of the user's subscriptions allows (rule `session.max_age`).
     *
     * @return array{token: string, expiresAt: \DateTimeImmutable, session: ApiToken}
     */
    public function issue(User $user, string $method = 'password', bool $mfa = false): array
    {
        $token = self::random();
        $expiresAt = new \DateTimeImmutable('+'.$this->settings->sessionHours($user).' hours');
        $session = new ApiToken($user, self::hash($token), $expiresAt, self::stamp($user));
        $request = $this->requests->getCurrentRequest();
        $session->describe(ApiToken::SESSION, '', substr($token, 0, 8), $request?->getClientIp(), $request?->headers->get('User-Agent'), $method, $mfa);
        $this->em->persist($session);
        $this->em->flush();

        return ['token' => $token, 'expiresAt' => $expiresAt, 'session' => $session];
    }

    /**
     * A personal API token with a subset of capabilities, a scope and a short life.
     *
     * @param list<string> $capabilities
     *
     * @return array{token: string, apiToken: ApiToken}
     */
    public function issuePersonal(User $user, string $name, array $capabilities, ?string $subscriptionId, ?string $projectId, int $days): array
    {
        $token = self::PERSONAL_PREFIX.self::random();
        $apiToken = new ApiToken($user, self::hash($token), new \DateTimeImmutable("+{$days} days"), self::stamp($user));
        $request = $this->requests->getCurrentRequest();
        $apiToken->describe(ApiToken::PERSONAL, $name, substr($token, 0, 12), $request?->getClientIp(), $request?->headers->get('User-Agent'), 'password', true, $capabilities, $subscriptionId, $projectId);
        $this->em->persist($apiToken);
        $this->em->flush();

        return ['token' => $token, 'apiToken' => $apiToken];
    }

    public function find(string $token): ?ApiToken
    {
        $found = $this->em->getRepository(ApiToken::class)->findOneBy(['tokenHash' => self::hash($token)]);

        return $found !== null && !$found->isRevoked() && !$found->isExpired() && $found->matchesPassword(self::stamp($found->getUser())) ? $found : null;
    }

    public function revoke(string $token): void
    {
        $found = $this->em->getRepository(ApiToken::class)->findOneBy(['tokenHash' => self::hash($token)]);
        $found?->revoke();
        $this->em->flush();
    }

    /** Ends every other session of the user @return int number of sessions ended */
    public function revokeOthers(User $user, ApiToken $keep): int
    {
        $count = 0;
        foreach ($this->em->getRepository(ApiToken::class)->findBy(['user' => $user, 'kind' => ApiToken::SESSION]) as $session) {
            if ($session->getId() !== $keep->getId() && $session->status() === 'active') {
                $session->revoke();
                ++$count;
            }
        }
        $this->em->flush();

        return $count;
    }

    /** @return int number of expired tokens removed */
    public function purgeExpired(): int
    {
        return $this->em->createQuery('DELETE '.ApiToken::class.' t WHERE t.expiresAt <= :now')->setParameter('now', new \DateTimeImmutable('-30 days'))->execute();
    }

    private static function random(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private static function stamp(User $user): string
    {
        return hash('sha256', $user->getPassword());
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
