<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A browser session of phpMyAdmin/Adminer on one database service. Only the SHA-256 of the token is stored; the token itself exists only in the returned address. */
#[ORM\Entity]
#[ORM\Table(name: 'database_admin_sessions')]
#[ORM\Index(columns: ['service_id'])]
#[ORM\UniqueConstraint(columns: ['token_hash'])]
class DatabaseAdminSession
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $endedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Service $service,
        #[ORM\Column(length: 26)]
        private string $userId,
        #[ORM\Column(length: 16)]
        private string $tool,
        #[ORM\Column(length: 64)]
        private string $tokenHash,
        #[ORM\Column]
        private bool $readOnly,
        #[ORM\Column]
        private int $idleMinutes,
        #[ORM\Column]
        private \DateTimeImmutable $expiresAt,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getService(): Service
    {
        return $this->service;
    }

    public function getUserId(): string
    {
        return $this->userId;
    }

    public function getTool(): string
    {
        return $this->tool;
    }

    public function getTokenHash(): string
    {
        return $this->tokenHash;
    }

    public function isReadOnly(): bool
    {
        return $this->readOnly;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function isEnded(): bool
    {
        return $this->endedAt !== null;
    }

    public function isActive(?\DateTimeImmutable $now = null): bool
    {
        return $this->endedAt === null && $this->expiresAt > ($now ?? new \DateTimeImmutable());
    }

    public function end(): void
    {
        $this->endedAt ??= new \DateTimeImmutable();
    }

    /** @return array<string, mixed> `DatabaseAdminSession` (the address is only known at creation) */
    public function toArray(?string $url = null): array
    {
        return ['tool' => $this->tool, 'url' => $url, 'expiresAt' => Wire::iso($this->expiresAt), 'idleMinutes' => $this->idleMinutes, 'readOnly' => $this->readOnly];
    }
}
