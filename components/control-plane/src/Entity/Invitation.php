<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** One-time invitation link; only the hash of the token is stored. */
#[ORM\Entity]
#[ORM\Table(name: 'invitations')]
class Invitation
{
    public const LIFETIME = '+7 days';

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $expiresAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Membership $membership,
        #[ORM\Column(length: 64, unique: true)]
        private string $tokenHash,
    ) {
        $this->id = Wire::id();
        $this->expiresAt = new \DateTimeImmutable(self::LIFETIME);
    }

    public function getMembership(): Membership
    {
        return $this->membership;
    }

    public function isExpired(): bool
    {
        return $this->expiresAt <= new \DateTimeImmutable();
    }
}
