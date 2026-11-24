<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Where restic repositories live (ADR-0016). Operator-managed. Credentials (per class `write`, `read`, `maintenance`) and the repository
 * passphrase are stored encrypted (`Secrets`) and are never returned; the passphrase leaves the control plane once, as the recovery key.
 */
#[ORM\Entity]
#[ORM\Table(name: 'backup_targets')]
class BackupTarget
{
    public const TYPES = ['s3', 'b2', 'azure', 'gcs', 'swift', 'sftp', 'ftp', 'rest', 'local', 'node', 'rclone'];

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    /** ok, degraded, unreachable, unverified */
    #[ORM\Column(length: 20)]
    private string $status = 'unverified';

    /** @var array{write: bool, read: bool, delete: bool, objectLock: string} */
    #[ORM\Column(type: 'json')]
    private array $capabilities = ['write' => false, 'read' => false, 'delete' => false, 'objectLock' => 'unknown'];

    /** @var list<array{key: string, params?: array<string, mixed>}> */
    #[ORM\Column(type: 'json')]
    private array $warnings = [];

    #[ORM\Column(nullable: true)]
    private ?int $usedBytes = null;

    #[ORM\Column(nullable: true)]
    private ?int $snapshotCount = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastTestAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastSuccessAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastCheckAt = null;

    /** passed, failed */
    #[ORM\Column(length: 10, nullable: true)]
    private ?string $lastCheckResult = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /**
     * @param array<string, mixed>      $config
     * @param string                    $credentials encrypted JSON {write?: {...}, read?: {...}, maintenance?: {...}}
     * @param string                    $passphrase  encrypted
     * @param array<string, mixed>      $limits
     * @param array<string, mixed>|null $monthlyCostEstimate
     */
    public function __construct(
        #[ORM\Column(length: 80)]
        private string $name,
        #[ORM\Column(length: 20)]
        private string $type,
        #[ORM\Column(type: 'json')]
        private array $config,
        #[ORM\Column(type: 'text')]
        private string $credentials,
        #[ORM\Column(type: 'text')]
        private string $passphrase,
        #[ORM\Column(length: 20)]
        private string $objectLock = 'none',
        #[ORM\Column(nullable: true)]
        private ?int $lockDays = null,
        #[ORM\Column(length: 20)]
        private string $retentionExecutor = 'target_lifecycle',
        #[ORM\Column(type: 'json')]
        private array $limits = [],
        #[ORM\Column]
        private bool $customerSelectable = false,
        #[ORM\Column(name: 'target_usage', length: 20)]
        private string $usage = 'primary',
        #[ORM\Column(length: 200, nullable: true)]
        private ?string $regionKey = null,
        #[ORM\Column(type: 'json', nullable: true)]
        private ?array $monthlyCostEstimate = null,
        #[ORM\Column]
        private bool $acknowledgeDeleteRisk = false,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getType(): string
    {
        return $this->type;
    }

    /** @return array<string, mixed> */
    public function getConfig(): array
    {
        return $this->config;
    }

    public function getCredentials(): string
    {
        return $this->credentials;
    }

    public function getPassphrase(): string
    {
        return $this->passphrase;
    }

    public function getObjectLock(): string
    {
        return $this->objectLock;
    }

    public function getLockDays(): ?int
    {
        return $this->lockDays;
    }

    public function getRetentionExecutor(): string
    {
        return $this->retentionExecutor;
    }

    /** @return array<string, mixed> */
    public function getLimits(): array
    {
        return $this->limits;
    }

    public function isCustomerSelectable(): bool
    {
        return $this->customerSelectable;
    }

    public function getUsage(): string
    {
        return $this->usage;
    }

    public function getRegionKey(): ?string
    {
        return $this->regionKey;
    }

    /** @return array<string, mixed>|null */
    public function getMonthlyCostEstimate(): ?array
    {
        return $this->monthlyCostEstimate;
    }

    public function hasAcknowledgedDeleteRisk(): bool
    {
        return $this->acknowledgeDeleteRisk;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    /** @return array{write: bool, read: bool, delete: bool, objectLock: string} */
    public function getCapabilities(): array
    {
        return $this->capabilities;
    }

    /** @return list<array{key: string, params?: array<string, mixed>}> */
    public function getWarnings(): array
    {
        return $this->warnings;
    }

    public function getUsedBytes(): ?int
    {
        return $this->usedBytes;
    }

    public function getSnapshotCount(): ?int
    {
        return $this->snapshotCount;
    }

    public function getLastTestAt(): ?\DateTimeImmutable
    {
        return $this->lastTestAt;
    }

    public function getLastSuccessAt(): ?\DateTimeImmutable
    {
        return $this->lastSuccessAt;
    }

    public function getLastCheckAt(): ?\DateTimeImmutable
    {
        return $this->lastCheckAt;
    }

    public function getLastCheckResult(): ?string
    {
        return $this->lastCheckResult;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /** Only repositories on another medium or place count as an external copy (3-2-1). */
    public function isOffsite(): bool
    {
        return $this->type !== 'local';
    }

    public function isImmutable(): bool
    {
        return $this->objectLock !== 'none' || ($this->type === 'rest' && ($this->config['appendOnly'] ?? false) === true);
    }

    /** A stable key of the physical place (host/bucket): two targets with the same key are the same location. */
    public function locationKey(): string
    {
        $c = $this->config;

        return $this->type.':'.($c['host'] ?? $c['endpoint'] ?? $c['bucket'] ?? $c['accountName'] ?? $c['nodeId'] ?? $c['path'] ?? $this->id);
    }

    /** @param array<string, mixed> $config */
    public function change(string $name, array $config, string $objectLock, ?int $lockDays, string $retentionExecutor, array $limits, bool $customerSelectable, string $usage, ?string $regionKey, ?array $monthlyCostEstimate, bool $acknowledgeDeleteRisk): void
    {
        [$this->name, $this->config, $this->objectLock, $this->lockDays, $this->retentionExecutor, $this->limits, $this->customerSelectable, $this->usage, $this->regionKey, $this->monthlyCostEstimate, $this->acknowledgeDeleteRisk]
            = [$name, $config, $objectLock, $lockDays, $retentionExecutor, $limits, $customerSelectable, $usage, $regionKey, $monthlyCostEstimate, $acknowledgeDeleteRisk];
    }

    public function replaceCredentials(string $encrypted): void
    {
        $this->credentials = $encrypted;
    }

    /**
     * @param array{write: bool, read: bool, delete: bool, objectLock: string}  $capabilities
     * @param list<array{key: string, params?: array<string, mixed>}> $warnings
     */
    public function recordTest(string $status, array $capabilities, array $warnings): void
    {
        [$this->status, $this->capabilities, $this->warnings, $this->lastTestAt] = [$status, $capabilities, $warnings, new \DateTimeImmutable()];
        if ($status === 'ok' || $status === 'degraded') {
            $this->lastSuccessAt = $this->lastTestAt;
        }
    }

    public function markUnreachable(): void
    {
        [$this->status, $this->lastTestAt] = ['unreachable', new \DateTimeImmutable()];
    }

    public function recordUsage(?int $usedBytes, ?int $snapshotCount): void
    {
        [$this->usedBytes, $this->snapshotCount] = [$usedBytes, $snapshotCount];
    }

    public function recordBackupSuccess(): void
    {
        $this->lastSuccessAt = new \DateTimeImmutable();
    }

    public function recordCheck(bool $passed): void
    {
        [$this->lastCheckAt, $this->lastCheckResult] = [new \DateTimeImmutable(), $passed ? 'passed' : 'failed'];
    }
}
