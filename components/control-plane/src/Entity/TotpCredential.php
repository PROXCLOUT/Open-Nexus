<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** The TOTP secret of a user (encrypted at rest). Unconfirmed until the first valid code: the row id is the `enrollmentId`. */
#[ORM\Entity]
#[ORM\Table(name: 'totp_credentials')]
class TotpCredential
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $confirmedAt = null;

    /** Time step of the last accepted code: a code is never accepted twice (replay) */
    #[ORM\Column(nullable: true)]
    private ?int $lastStep = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $user,
        /** encrypted with Secrets */
        #[ORM\Column(type: 'text')]
        private string $secret,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getSecret(): string
    {
        return $this->secret;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getConfirmedAt(): ?\DateTimeImmutable
    {
        return $this->confirmedAt;
    }

    public function isConfirmed(): bool
    {
        return $this->confirmedAt !== null;
    }

    public function confirm(int $step): void
    {
        $this->confirmedAt = new \DateTimeImmutable();
        $this->lastStep = $step;
    }

    public function getLastStep(): ?int
    {
        return $this->lastStep;
    }

    public function useStep(int $step): void
    {
        $this->lastStep = $step;
    }
}
