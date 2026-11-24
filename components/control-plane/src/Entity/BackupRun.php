<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\Scoped;
use Doctrine\ORM\Mapping as ORM;

/** One run of a policy against one target (and, for subscription/project/environment scopes, one environment): the history of backups. */
#[ORM\Entity]
#[ORM\Table(name: 'backup_runs')]
#[ORM\Index(columns: ['policy_id', 'started_at'])]
class BackupRun implements Scoped
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    /** running, succeeded, failed */
    #[ORM\Column(length: 20)]
    private string $status = 'running';

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $resticSnapshotId = null;

    #[ORM\Column(nullable: true)]
    private ?int $sizeBytes = null;

    #[ORM\Column(nullable: true)]
    private ?int $totalBytes = null;

    #[ORM\Column(nullable: true)]
    private ?int $filesNew = null;

    #[ORM\Column(nullable: true)]
    private ?int $filesChanged = null;

    #[ORM\Column(nullable: true)]
    private ?float $durationSeconds = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $errorCode = null;

    /** @var list<string> */
    #[ORM\Column(type: 'json')]
    private array $log = [];

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $startedAt;

    /** The local snapshot (`Backup`) the run was made from: needed for browsing and restoring */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Backup $backup = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private BackupPolicy $policy,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private BackupTarget $target,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?Environment $environment,
        /** schedule, manual */
        #[ORM\Column(name: 'started_by', length: 20)]
        private string $startedBy,
    ) {
        $this->id = Wire::id();
        $this->startedAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function customerId(): string
    {
        return $this->policy->customerId();
    }

    public function subscriptionId(): ?string
    {
        return $this->policy->subscriptionId();
    }

    public function getPolicy(): BackupPolicy
    {
        return $this->policy;
    }

    public function getTarget(): BackupTarget
    {
        return $this->target;
    }

    public function getEnvironment(): ?Environment
    {
        return $this->environment;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getResticSnapshotId(): ?string
    {
        return $this->resticSnapshotId;
    }

    public function getTotalBytes(): ?int
    {
        return $this->totalBytes;
    }

    public function getSizeBytes(): ?int
    {
        return $this->sizeBytes;
    }

    public function getStartedAt(): \DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getFinishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    public function getBackup(): ?Backup
    {
        return $this->backup;
    }

    public function linkBackup(?Backup $backup): void
    {
        $this->backup = $backup;
    }

    public function line(string $line): void
    {
        $this->log[] = mb_substr($line, 0, 300);
    }

    /** @param array<string, mixed> $result result of `backup.restic.backup` */
    public function succeed(array $result): void
    {
        $this->status = 'succeeded';
        $this->resticSnapshotId = isset($result['resticSnapshotId']) ? (string) $result['resticSnapshotId'] : null;
        $this->sizeBytes = isset($result['bytesAdded']) ? (int) $result['bytesAdded'] : null;
        $this->totalBytes = isset($result['bytesTotal']) ? (int) $result['bytesTotal'] : null;
        $this->filesNew = isset($result['filesNew']) ? (int) $result['filesNew'] : null;
        $this->filesChanged = isset($result['filesChanged']) ? (int) $result['filesChanged'] : null;
        $this->durationSeconds = isset($result['durationSeconds']) ? (float) $result['durationSeconds'] : null;
        $this->finishedAt = new \DateTimeImmutable();
        $this->line(sprintf('backup.run.done files_new=%d files_changed=%d bytes_added=%d', (int) $this->filesNew, (int) $this->filesChanged, (int) $this->sizeBytes));
    }

    public function fail(string $code): void
    {
        $this->status = 'failed';
        $this->errorCode = $code;
        $this->finishedAt = new \DateTimeImmutable();
        $this->line('backup.run.failed code='.$code);
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'policyId' => $this->policy->getId(),
            'policyName' => $this->policy->getName(),
            'targetId' => $this->target->getId(),
            'targetName' => $this->target->getName(),
            'targetType' => $this->target->getType(),
            'environmentId' => $this->environment?->getId(),
            'backupId' => $this->backup?->getId(),
            'trigger' => $this->startedBy,
            'status' => $this->status,
            'resticSnapshotId' => $this->resticSnapshotId,
            'sizeBytes' => $this->sizeBytes,
            'totalBytes' => $this->totalBytes,
            'filesNew' => $this->filesNew,
            'filesChanged' => $this->filesChanged,
            'durationSeconds' => $this->durationSeconds,
            'errorCode' => $this->errorCode,
            'log' => $this->log,
            'startedAt' => Wire::iso($this->startedAt),
            'finishedAt' => Wire::iso($this->finishedAt),
        ];
    }
}
