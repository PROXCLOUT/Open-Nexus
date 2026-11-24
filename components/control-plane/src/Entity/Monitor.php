<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\InProject;
use Doctrine\ORM\Mapping as ORM;

/**
 * A reachability check (contracts/security-ops.md section 7). Scope: `domain|service|environment` of a subscription, or `node|platform` (operators).
 * Platform monitors have no customer: nobody but operators can see them. Results live in `monitor_results`, never with a response body.
 */
#[ORM\Entity]
#[ORM\Table(name: 'monitors')]
#[ORM\Index(columns: ['subscription_id'])]
#[ORM\Index(columns: ['scope_type', 'scope_id'])]
class Monitor implements InProject
{
    public const TYPES = ['http', 'tcp', 'dns', 'tls_expiry'];
    public const STATUSES = ['up', 'down', 'degraded', 'paused', 'unknown'];

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column(length: 16)]
    private string $status = 'unknown';

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastCheckAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastChangeAt = null;

    /** When the control plane (builtin location) probed last: scheduling */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastProbeAt = null;

    /** Last run-now request: at most one per 30 s */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastRunRequestAt = null;

    /** Day (Y-m-d) of the last `monitor.tls_expiring` event: once a day */
    #[ORM\Column(length: 10, nullable: true)]
    private ?string $tlsWarnedOn = null;

    /**
     * @param array<string, mixed> $spec
     * @param list<string>         $locations
     */
    public function __construct(
        #[ORM\Column(length: 80)]
        private string $name,
        #[ORM\Column(length: 16)]
        private string $type,
        #[ORM\Column(type: 'json')]
        private array $spec,
        #[ORM\Column(length: 16)]
        private string $scopeType,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $scopeId,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $customerId,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $subscriptionId,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $environmentId,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $projectId,
        #[ORM\Column]
        private int $intervalSeconds,
        #[ORM\Column(type: 'json')]
        private array $locations,
        #[ORM\Column]
        private int $failuresBeforeDown,
        #[ORM\Column]
        private bool $managed = false,
        #[ORM\Column]
        private bool $paused = false,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
        $this->status = $paused ? 'paused' : 'unknown';
    }

    public function getId(): string
    {
        return $this->id;
    }

    /** Platform monitors: empty, so no customer role ever matches */
    public function customerId(): string
    {
        return $this->customerId ?? '';
    }

    public function subscriptionId(): ?string
    {
        return $this->subscriptionId;
    }

    public function projectId(): string
    {
        return $this->projectId ?? '';
    }

    public function getEnvironmentId(): ?string
    {
        return $this->environmentId;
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
    public function getSpec(): array
    {
        return $this->spec;
    }

    public function getScopeType(): string
    {
        return $this->scopeType;
    }

    public function getScopeId(): ?string
    {
        return $this->scopeId;
    }

    public function isPlatform(): bool
    {
        return $this->subscriptionId === null;
    }

    public function isManaged(): bool
    {
        return $this->managed;
    }

    public function isPaused(): bool
    {
        return $this->paused;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getIntervalSeconds(): int
    {
        return $this->intervalSeconds;
    }

    /** @return list<string> */
    public function getLocations(): array
    {
        return $this->locations;
    }

    public function getFailuresBeforeDown(): int
    {
        return $this->failuresBeforeDown;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastCheckAt(): ?\DateTimeImmutable
    {
        return $this->lastCheckAt;
    }

    public function getLastChangeAt(): ?\DateTimeImmutable
    {
        return $this->lastChangeAt;
    }

    public function getLastProbeAt(): ?\DateTimeImmutable
    {
        return $this->lastProbeAt;
    }

    public function getLastRunRequestAt(): ?\DateTimeImmutable
    {
        return $this->lastRunRequestAt;
    }

    public function getTlsWarnedOn(): ?string
    {
        return $this->tlsWarnedOn;
    }

    public function rename(string $name): void
    {
        $this->name = $name;
    }

    /**
     * @param array<string, mixed> $spec
     * @param list<string>         $locations
     */
    public function configure(array $spec, int $intervalSeconds, array $locations, int $failuresBeforeDown): void
    {
        $this->spec = $spec;
        $this->intervalSeconds = $intervalSeconds;
        $this->locations = $locations;
        $this->failuresBeforeDown = $failuresBeforeDown;
    }

    /** Pausing never counts as an outage; resuming starts from `unknown` until the next result */
    public function pause(bool $paused, \DateTimeImmutable $now): void
    {
        if ($paused === $this->paused) {
            return;
        }
        $this->paused = $paused;
        $this->setStatus($paused ? 'paused' : 'unknown', $now);
    }

    public function setStatus(string $status, \DateTimeImmutable $now): void
    {
        if ($status !== $this->status) {
            $this->status = $status;
            $this->lastChangeAt = $now;
        }
    }

    public function recordCheck(\DateTimeImmutable $at): void
    {
        $this->lastCheckAt = $at;
    }

    public function recordProbe(\DateTimeImmutable $at): void
    {
        $this->lastProbeAt = $at;
    }

    public function recordRunRequest(\DateTimeImmutable $at): void
    {
        $this->lastRunRequestAt = $at;
    }

    public function warnedOn(string $day): void
    {
        $this->tlsWarnedOn = $day;
    }
}
