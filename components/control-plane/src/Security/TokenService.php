<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\ApiToken;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

final readonly class TokenService
{
    private const LIFETIME = '+30 days';

    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** @return array{token: string, expiresAt: \DateTimeImmutable} */
    public function issue(User $user): array
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $expiresAt = new \DateTimeImmutable(self::LIFETIME);
        $this->em->persist(new ApiToken($user, self::hash($token), $expiresAt, self::stamp($user)));
        $this->em->flush();

        return ['token' => $token, 'expiresAt' => $expiresAt];
    }

    public function find(string $token): ?ApiToken
    {
        $found = $this->em->getRepository(ApiToken::class)->findOneBy(['tokenHash' => self::hash($token)]);

        return $found !== null && !$found->isExpired() && $found->matchesPassword(self::stamp($found->getUser())) ? $found : null;
    }

    public function revoke(string $token): void
    {
        $this->em->createQuery('DELETE '.ApiToken::class.' t WHERE t.tokenHash = :h')->setParameter('h', self::hash($token))->execute();
    }

    /** @return int number of expired tokens removed */
    public function purgeExpired(): int
    {
        return $this->em->createQuery('DELETE '.ApiToken::class.' t WHERE t.expiresAt <= :now')->setParameter('now', new \DateTimeImmutable())->execute();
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
