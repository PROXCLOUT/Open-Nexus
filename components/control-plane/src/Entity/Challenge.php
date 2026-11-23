<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A one-time challenge with a short life: WebAuthn options (`login`, `register`, `reauth`, `approval`) and the MFA step of a login (`mfa`).
 * The id is the `optionsId` / `challengeId` the client sends back. Single use: `consume()` marks it used.
 */
#[ORM\Entity]
#[ORM\Table(name: 'challenges')]
class Challenge
{
    public const LOGIN = 'login';
    public const REGISTER = 'register';
    public const REAUTH = 'reauth';
    public const APPROVAL = 'approval';
    public const MFA = 'mfa';

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $usedAt = null;

    /** @param array<string, mixed> $data */
    public function __construct(
        #[ORM\Column(length: 12)]
        private string $purpose,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $userId,
        #[ORM\Column(type: 'json')]
        private array $data,
        #[ORM\Column]
        private \DateTimeImmutable $expiresAt,
        /** session the challenge belongs to (reauth, approval): never usable from another one */
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $sessionId = null,
    ) {
        $this->id = Wire::id();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getPurpose(): string
    {
        return $this->purpose;
    }

    public function getUserId(): ?string
    {
        return $this->userId;
    }

    public function getSessionId(): ?string
    {
        return $this->sessionId;
    }

    /** @return array<string, mixed> */
    public function getData(): array
    {
        return $this->data;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function isUsable(): bool
    {
        return $this->usedAt === null && $this->expiresAt > new \DateTimeImmutable();
    }

    /** Counts a failed answer; returns the number of failures so far */
    public function failed(): int
    {
        $this->data['attempts'] = (int) ($this->data['attempts'] ?? 0) + 1;

        return $this->data['attempts'];
    }

    public function consume(): void
    {
        $this->usedAt = new \DateTimeImmutable();
    }
}
