<?php

declare(strict_types=1);

namespace App\Entity;

use App\Plan\Limits;
use App\Security\InProject;
use Doctrine\ORM\Mapping as ORM;

/** production | staging | preview: ONE cell on the node of its project. The cell name is derived from the id, never from a label (N14). */
#[ORM\Entity]
#[ORM\Table(name: 'environments')]
class Environment implements InProject
{
    public const KINDS = ['production', 'staging', 'preview'];

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    /** provisioning, active, stopped, suspended, quarantined, pending_deletion, error, deleting */
    #[ORM\Column(length: 20)]
    private string $status = 'provisioning';

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $statusBeforeDeletion = null;

    /** The cell after a restore from quarantine (`cell.release` with a replacement): a new `c-<ulid>`; null = the cell named after the environment */
    #[ORM\Column(length: 40, nullable: true)]
    private ?string $cellName = null;

    /** Status to return to when a quarantine ends */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $statusBeforeQuarantine = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $purgeAfter = null;

    /** @var array{mode: string, allow: list<string>, updatedAt: string, updatedBy: string}|null null = inherits the rule of the project */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $egress = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @param array<string, int|float>|null $limits explicit cell limits (never above the project's), null = default */
    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private Project $project,
        #[ORM\Column(length: 20)]
        private string $kind,
        #[ORM\Column(length: 60)]
        private string $name,
        #[ORM\Column(length: 255, nullable: true)]
        private ?string $branch = null,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $clonedFromId = null,
        #[ORM\Column(type: 'json', nullable: true)]
        private ?array $limits = null,
        #[ORM\Column(nullable: true)]
        private ?\DateTimeImmutable $expiresAt = null,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    /** The cell in nexusd: `c-<ulid of the environment>`, lower case (contracts/nexusd-ops.md "Namen und Kennungen") */
    public function cellId(): string
    {
        return $this->cellName ?? 'c-'.strtolower($this->id);
    }

    /** After a clean restore the replacement cell becomes the environment's cell (its own identifier stays; nothing is renamed, N14) */
    public function replaceCell(string $name): void
    {
        $this->cellName = $name;
    }

    public function quarantine(): void
    {
        $this->statusBeforeQuarantine ??= $this->status;
        $this->status = 'quarantined';
    }

    public function releaseQuarantine(): void
    {
        $this->status = $this->statusBeforeQuarantine ?? 'active';
        $this->statusBeforeQuarantine = null;
    }

    public function isQuarantined(): bool
    {
        return $this->status === 'quarantined';
    }

    public function projectId(): string
    {
        return $this->project->getId();
    }

    public function customerId(): string
    {
        return $this->project->customerId();
    }

    public function subscriptionId(): ?string
    {
        return $this->project->subscriptionId();
    }

    public function getProject(): Project
    {
        return $this->project;
    }

    public function getSubscription(): Subscription
    {
        return $this->project->getSubscription();
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function isProduction(): bool
    {
        return $this->kind === 'production';
    }

    /**
     * This environment becomes the production of its project (the old production gives the role up with `giveUpProduction`). A preview
     * that was meant to expire stays for good; the cell limits follow the production rule from the next `project.apply_limits`.
     */
    public function becomeProduction(): void
    {
        $this->kind = 'production';
        $this->expiresAt = null;
    }

    /** The former production: it stays as a `staging` (so that restoring it within the retention period cannot create a second production). */
    public function giveUpProduction(): void
    {
        $this->kind = 'staging';
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getBranch(): ?string
    {
        return $this->branch;
    }

    public function getClonedFromId(): ?string
    {
        return $this->clonedFromId;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function isPendingDeletion(): bool
    {
        return $this->status === 'pending_deletion';
    }

    public function markDeleted(\DateTimeImmutable $purgeAfter): void
    {
        $this->statusBeforeDeletion ??= $this->status;
        $this->status = 'pending_deletion';
        $this->purgeAfter = $purgeAfter;
    }

    public function undelete(): void
    {
        $this->status = $this->statusBeforeDeletion ?? 'active';
        $this->statusBeforeDeletion = null;
        $this->purgeAfter = null;
    }

    public function getPurgeAfter(): ?\DateTimeImmutable
    {
        return $this->purgeAfter;
    }

    public function getExpiresAt(): ?\DateTimeImmutable
    {
        return $this->expiresAt;
    }

    /** @param array<string, int|float>|null $limits */
    public function update(string $name, ?\DateTimeImmutable $expiresAt, ?array $limits): void
    {
        [$this->name, $this->expiresAt, $this->limits] = [$name, $expiresAt, $limits];
    }

    /** @return array<string, int|float>|null */
    public function getLimits(): ?array
    {
        return $this->limits;
    }

    /**
     * What the cell gets: explicit limits, else the project's limits (production) or half of them (staging, preview).
     *
     * @return array{cpu: float, memoryMB: int, diskGB: int}
     */
    public function cellLimits(): array
    {
        if ($this->limits !== null) {
            return Limits::cell($this->limits);
        }
        $project = Limits::cell($this->project->effectiveLimits());
        if ($this->isProduction()) {
            return $project;
        }

        return ['cpu' => max(0.1, round($project['cpu'] / 2, 2)), 'memoryMB' => max(128, intdiv($project['memoryMB'], 2)), 'diskGB' => max(1, intdiv($project['diskGB'], 2))];
    }

    /** @return array{mode: string, allow: list<string>, updatedAt: string, updatedBy: string}|null */
    public function getEgress(): ?array
    {
        return $this->egress;
    }

    /** @param list<string> $allow null mode removes the own rule (inherit) */
    public function setEgress(?string $mode, array $allow, string $by): void
    {
        $this->egress = $mode === null ? null : ['mode' => $mode, 'allow' => $allow, 'updatedAt' => Wire::iso(new \DateTimeImmutable()), 'updatedBy' => $by];
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * @param array<string, mixed> $usage
     * @param list<string>         $permissions
     */
    public function toArray(array $usage, array $permissions): array
    {
        return [
            'id' => $this->id,
            'projectId' => $this->project->getId(),
            'subscriptionId' => $this->project->subscriptionId(),
            'kind' => $this->kind,
            'name' => $this->name,
            'branch' => $this->branch,
            'cellId' => $this->cellId(),
            'status' => $this->status,
            'clonedFromId' => $this->clonedFromId,
            'limits' => $this->cellLimits(),
            'usage' => $usage,
            'expiresAt' => Wire::iso($this->expiresAt),
            'purgeAfter' => Wire::iso($this->purgeAfter),
            'quarantineId' => null,
            'permissions' => $permissions,
            'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
