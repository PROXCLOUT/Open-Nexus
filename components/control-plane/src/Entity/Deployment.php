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

    /** queued, running, verifying, succeeded, failed, rolled_back */
    #[ORM\Column(length: 20)]
    private string $status = 'queued';

    /** The backup taken right before this deployment: the rollback point of the state before it */
    #[ORM\Column(length: 26, nullable: true)]
    private ?string $backupId = null;

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $jobId = null;

    /** @var array<string, mixed>|null DeploymentHealth: check path, observation, restarts */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $health = null;

    /** @var array<string, mixed>|null DeploymentProvenance: commit, image digest, SBOM, trigger, actor */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $provenance = null;

    /** @var array<string, mixed>|null ErrorDiagnosis of a failed deployment */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $diagnosis = null;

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
        /** manual, webhook, schedule, automation, rollback, promote */
        #[ORM\Column(name: 'trigger_kind', length: 20)]
        private string $trigger = 'manual',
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
        return in_array($this->status, ['queued', 'running', 'verifying'], true);
    }

    public function getTrigger(): string
    {
        return $this->trigger;
    }

    /** The new revision runs next to the old one: health check and observation time are running (N10) */
    public function verifying(): void
    {
        $this->status = 'verifying';
    }

    /** @param array<string, mixed> $health */
    public function recordHealth(array $health): void
    {
        $this->health = $health;
    }

    /** @param array<string, mixed> $provenance */
    public function recordProvenance(array $provenance): void
    {
        $this->provenance = $provenance;
    }

    /** @param array<string, mixed> $diagnosis */
    public function recordDiagnosis(array $diagnosis): void
    {
        $this->diagnosis = $diagnosis;
    }

    /** @return array<string, mixed>|null */
    public function getDiagnosis(): ?array
    {
        return $this->diagnosis;
    }

    /** @return array<string, mixed>|null */
    public function getProvenance(): ?array
    {
        return $this->provenance;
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
            'health' => $this->health,
            'provenance' => $this->provenance,
            'diagnosis' => $this->diagnosis,
            'jobId' => $this->jobId,
            'createdAt' => Wire::iso($this->createdAt),
            'finishedAt' => Wire::iso($this->finishedAt),
        ];
    }
}
