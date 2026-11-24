<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\Scoped;
use Doctrine\ORM\Mapping as ORM;

/** What is backed up (scope), when (cron), how long it is kept (retention) and where to (targets). */
#[ORM\Entity]
#[ORM\Table(name: 'backup_policies')]
#[ORM\Index(columns: ['scope_type', 'scope_id'])]
class BackupPolicy implements Scoped
{
    public const SCOPES = ['system', 'subscription', 'project', 'environment'];

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $nextRunAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastRunAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastSuccessAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $nextRestoreTestAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastRestoreTestAt = null;

    #[ORM\Column]
    private int $consecutiveFailures = 0;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /**
     * @param array<string, mixed>                             $schedule     {cron, timezone, frequency?, at?, weekday?, dayOfMonth?}
     * @param array<string, int>                               $retention
     * @param list<string>                                     $targetIds
     * @param list<array{serviceKind: string, action: string}> $consistencyHooks
     * @param array<string, mixed>                             $restoreTest
     */
    public function __construct(
        #[ORM\Column(length: 80)]
        private string $name,
        #[ORM\Column(length: 20)]
        private string $scopeType,
        /** null for `system`; the id of subscription, project or environment */
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $scopeId,
        /** owner of the scope, '' for `system` (operator only) */
        #[ORM\Column(length: 26)]
        private string $customerId,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $subscriptionId,
        #[ORM\Column(type: 'json')]
        private array $schedule,
        #[ORM\Column(type: 'json')]
        private array $retention,
        #[ORM\Column(type: 'json')]
        private array $targetIds,
        #[ORM\Column(type: 'json')]
        private array $consistencyHooks = [],
        #[ORM\Column(type: 'json')]
        private array $restoreTest = ['enabled' => true, 'frequency' => 'monthly', 'sample' => 'random'],
        #[ORM\Column]
        private bool $includeDatabases = true,
        #[ORM\Column]
        private bool $includeMail = false,
        #[ORM\Column]
        private bool $enabled = true,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function customerId(): string
    {
        return $this->customerId;
    }

    public function subscriptionId(): ?string
    {
        return $this->subscriptionId;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getScopeType(): string
    {
        return $this->scopeType;
    }

    public function getScopeId(): ?string
    {
        return $this->scopeId;
    }

    /** @return array<string, mixed> */
    public function getSchedule(): array
    {
        return $this->schedule;
    }

    /** @return array<string, int> */
    public function getRetention(): array
    {
        return $this->retention;
    }

    /** @return list<string> */
    public function getTargetIds(): array
    {
        return $this->targetIds;
    }

    /** @return list<array{serviceKind: string, action: string}> */
    public function getConsistencyHooks(): array
    {
        return $this->consistencyHooks;
    }

    /** @return array<string, mixed> */
    public function getRestoreTest(): array
    {
        return $this->restoreTest;
    }

    public function includesDatabases(): bool
    {
        return $this->includeDatabases;
    }

    public function includesMail(): bool
    {
        return $this->includeMail;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function getNextRunAt(): ?\DateTimeImmutable
    {
        return $this->nextRunAt;
    }

    public function getLastRunAt(): ?\DateTimeImmutable
    {
        return $this->lastRunAt;
    }

    public function getLastSuccessAt(): ?\DateTimeImmutable
    {
        return $this->lastSuccessAt;
    }

    public function getNextRestoreTestAt(): ?\DateTimeImmutable
    {
        return $this->nextRestoreTestAt;
    }

    public function getLastRestoreTestAt(): ?\DateTimeImmutable
    {
        return $this->lastRestoreTestAt;
    }

    public function getConsecutiveFailures(): int
    {
        return $this->consecutiveFailures;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * @param array<string, mixed>                             $schedule
     * @param array<string, int>                               $retention
     * @param list<string>                                     $targetIds
     * @param list<array{serviceKind: string, action: string}> $consistencyHooks
     * @param array<string, mixed>                             $restoreTest
     */
    public function change(string $name, bool $enabled, array $schedule, array $retention, array $targetIds, array $consistencyHooks, array $restoreTest, bool $includeDatabases, bool $includeMail): void
    {
        [$this->name, $this->enabled, $this->schedule, $this->retention, $this->targetIds, $this->consistencyHooks, $this->restoreTest, $this->includeDatabases, $this->includeMail]
            = [$name, $enabled, $schedule, $retention, $targetIds, $consistencyHooks, $restoreTest, $includeDatabases, $includeMail];
    }

    public function scheduleNext(?\DateTimeImmutable $run, ?\DateTimeImmutable $restoreTest): void
    {
        [$this->nextRunAt, $this->nextRestoreTestAt] = [$run, $restoreTest];
    }

    public function recordRun(bool $success): void
    {
        $this->lastRunAt = new \DateTimeImmutable();
        if ($success) {
            $this->lastSuccessAt = $this->lastRunAt;
            $this->consecutiveFailures = 0;
        } else {
            ++$this->consecutiveFailures;
        }
    }

    public function recordRestoreTest(): void
    {
        $this->lastRestoreTestAt = new \DateTimeImmutable();
    }
}
