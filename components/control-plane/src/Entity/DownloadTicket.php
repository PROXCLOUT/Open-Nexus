<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * One-time download of a backup snapshot or an evidence snapshot: the nexusd export (id and transfer token, the token encrypted) and who may
 * redeem it. Only the SHA-256 of the link token is stored; valid 15 minutes, used once.
 */
#[ORM\Entity]
#[ORM\Table(name: 'download_tickets')]
#[ORM\Index(columns: ['expires_at'])]
class DownloadTicket
{
    public const TTL_MINUTES = 15;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $usedAt = null;

    public function __construct(
        #[ORM\Id, ORM\Column(length: 64)]
        private string $tokenHash,
        /** backup | evidence */
        #[ORM\Column(length: 12)]
        private string $kind,
        #[ORM\Column(length: 26)]
        private string $resourceId,
        #[ORM\Column(length: 26)]
        private string $userId,
        #[ORM\Column(length: 26)]
        private string $nodeId,
        #[ORM\Column(length: 80)]
        private string $exportId,
        /** encrypted (`Secrets`) */
        #[ORM\Column(length: 600)]
        private string $transferToken,
        #[ORM\Column(length: 80)]
        private string $sha256,
        #[ORM\Column]
        private int $sizeBytes,
        #[ORM\Column(length: 120)]
        private string $fileName,
        #[ORM\Column]
        private \DateTimeImmutable $expiresAt,
    ) {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getResourceId(): string
    {
        return $this->resourceId;
    }

    public function getUserId(): string
    {
        return $this->userId;
    }

    public function getNodeId(): string
    {
        return $this->nodeId;
    }

    public function getExportId(): string
    {
        return $this->exportId;
    }

    public function getTransferToken(): string
    {
        return $this->transferToken;
    }

    public function getSha256(): string
    {
        return $this->sha256;
    }

    public function getSizeBytes(): int
    {
        return $this->sizeBytes;
    }

    public function getFileName(): string
    {
        return $this->fileName;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function isUsable(?\DateTimeImmutable $now = null): bool
    {
        return $this->usedAt === null && $this->expiresAt > ($now ?? new \DateTimeImmutable());
    }

    public function markUsed(): void
    {
        $this->usedAt = new \DateTimeImmutable();
    }
}
