<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'deployments')]
class Deployment
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $revision = null;

    /** queued, running, succeeded, failed, rolled_back */
    #[ORM\Column(length: 20)]
    private string $status = 'queued';

    /** The backup taken right before this deployment: the rollback point of the state before it */
    #[ORM\Column(length: 26, nullable: true)]
    private ?string $backupId = null;

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $jobId = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Service $service,
        #[ORM\Column(length: 255, nullable: true, name: 'git_ref')]
        private ?string $ref,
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

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getRef(): ?string
    {
        return $this->ref;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getRevision(): ?string
    {
        return $this->revision;
    }

    public function getBackupId(): ?string
    {
        return $this->backupId;
    }

    public function isActive(): bool
    {
        return in_array($this->status, ['queued', 'running'], true);
    }

    public function start(string $jobId): void
    {
        $this->status = 'running';
        $this->jobId = $jobId;
    }

    public function attachBackup(Backup $backup): void
    {
        $this->backupId = $backup->getId();
    }

    public function finish(string $status, ?string $revision = null): void
    {
        $this->status = $status;
        $this->revision = $revision ?? $this->revision;
        $this->finishedAt = new \DateTimeImmutable();
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'serviceId' => $this->service->getId(),
            'ref' => $this->ref,
            'revision' => $this->revision,
            'status' => $this->status,
            'backupId' => $this->backupId,
            'jobId' => $this->jobId,
            'createdAt' => Wire::iso($this->createdAt),
            'finishedAt' => Wire::iso($this->finishedAt),
        ];
    }
}
