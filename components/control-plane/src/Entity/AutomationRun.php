<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * One run of an automation. It carries a snapshot of the definition it started with (a run keeps its version, a retry re-uses it),
 * the trigger data and the per-step records (`steps`, secrets already redacted when written).
 */
#[ORM\Entity]
#[ORM\Table(name: 'automation_runs')]
#[ORM\Index(columns: ['automation_id', 'started_at'])]
#[ORM\Index(columns: ['status'])]
#[ORM\UniqueConstraint(columns: ['idempotency_key'])]
class AutomationRun
{
    public const QUEUED = 'queued';
    public const RUNNING = 'running';
    public const WAITING_APPROVAL = 'waiting_approval';
    public const SUCCEEDED = 'succeeded';
    public const FAILED = 'failed';
    public const CANCELLED = 'cancelled';

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column(length: 20)]
    private string $status = self::QUEUED;

    #[ORM\Column]
    private \DateTimeImmutable $startedAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    /** Index of the next step to execute */
    #[ORM\Column(name: 'next_step')]
    private int $cursor = 0;

    /** @var array{code: string, params?: array<string, mixed>, stepId?: string}|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $error = null;

    /** @var list<array<string, mixed>> `StepRun` records, one per step in definition order */
    #[ORM\Column(type: 'json')]
    private array $steps = [];

    /** A waiting run (delay, retry back-off) continues at this time */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $resumeAt = null;

    /** Set while a worker advances the run: a redelivered message cannot run a step twice */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $claimedAt = null;

    /**
     * @param array<string, mixed> $definition    snapshot: name, trigger, steps
     * @param array<string, mixed> $triggerParams
     */
    public function __construct(
        #[ORM\Column(length: 26)]
        private string $automationId,
        #[ORM\Column]
        private int $automationVersion,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $customerId,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $subscriptionId,
        #[ORM\Column(type: 'json')]
        private array $definition,
        #[ORM\Column(length: 20)]
        private string $triggerType,
        #[ORM\Column(length: 100, nullable: true)]
        private ?string $eventKey,
        #[ORM\Column(type: 'json')]
        private array $triggerParams,
        /** Recursion depth of automation-caused events (events.md: aborted after 3) */
        #[ORM\Column]
        private int $depth = 0,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $retryOf = null,
        /** One run per event and automation, one per scheduled minute, one per webhook delivery */
        #[ORM\Column(length: 120, nullable: true)]
        private ?string $idempotencyKey = null,
        /** Who started it by hand (e-mail), for the audit */
        #[ORM\Column(length: 180, nullable: true)]
        private ?string $startedBy = null,
    ) {
        $this->id = Wire::id();
        $this->startedAt = $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getAutomationId(): string
    {
        return $this->automationId;
    }

    public function getAutomationVersion(): int
    {
        return $this->automationVersion;
    }

    public function getCustomerId(): ?string
    {
        return $this->customerId;
    }

    public function getSubscriptionId(): ?string
    {
        return $this->subscriptionId;
    }

    /** @return array<string, mixed> */
    public function getDefinition(): array
    {
        return $this->definition;
    }

    public function getTriggerType(): string
    {
        return $this->triggerType;
    }

    public function getEventKey(): ?string
    {
        return $this->eventKey;
    }

    /** @return array<string, mixed> */
    public function getTriggerParams(): array
    {
        return $this->triggerParams;
    }

    public function getDepth(): int
    {
        return $this->depth;
    }

    public function getRetryOf(): ?string
    {
        return $this->retryOf;
    }

    public function getStartedBy(): ?string
    {
        return $this->startedBy;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isFinished(): bool
    {
        return in_array($this->status, [self::SUCCEEDED, self::FAILED, self::CANCELLED], true);
    }

    public function getCursor(): int
    {
        return $this->cursor;
    }

    public function setCursor(int $cursor): void
    {
        $this->cursor = $cursor;
    }

    /** @return list<array<string, mixed>> */
    public function getSteps(): array
    {
        return $this->steps;
    }

    /** @param list<array<string, mixed>> $steps */
    public function setSteps(array $steps): void
    {
        $this->steps = $steps;
        $this->touch();
    }

    public function getStartedAt(): \DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getResumeAt(): ?\DateTimeImmutable
    {
        return $this->resumeAt;
    }

    public function resumeAt(?\DateTimeImmutable $at): void
    {
        $this->resumeAt = $at;
    }

    public function getClaimedAt(): ?\DateTimeImmutable
    {
        return $this->claimedAt;
    }

    public function claim(?\DateTimeImmutable $at): void
    {
        $this->claimedAt = $at;
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
        $this->touch();
        $this->isFinished() && $this->finishedAt = new \DateTimeImmutable();
    }

    /** @param array{code: string, params?: array<string, mixed>, stepId?: string}|null $error */
    public function fail(?array $error): void
    {
        $this->error = $error;
        $this->setStatus(self::FAILED);
    }

    /** @return array{code: string, params?: array<string, mixed>, stepId?: string}|null */
    public function getError(): ?array
    {
        return $this->error;
    }

    public function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    /** @return array<string, mixed> `AutomationRun` (steps only when asked for) */
    public function toArray(bool $withSteps): array
    {
        $end = $this->finishedAt;
        $out = [
            'id' => $this->id,
            'automationId' => $this->automationId,
            'automationVersion' => $this->automationVersion,
            'status' => $this->status,
            'trigger' => ['type' => $this->triggerType, 'eventKey' => $this->eventKey, 'params' => Wire::object($this->triggerParams)],
            'retryOf' => $this->retryOf,
            'error' => $this->error === null ? null : [...$this->error, 'params' => Wire::object($this->error['params'] ?? [])],
            'startedAt' => Wire::iso($this->startedAt),
            'finishedAt' => Wire::iso($end),
            'durationMs' => $end === null ? null : max(0, (int) round(((float) $end->format('U.u') - (float) $this->startedAt->format('U.u')) * 1000)),
        ];
        if ($withSteps) {
            $out['steps'] = array_map(static fn (array $s) => [...array_filter($s, static fn (string $k) => $k[0] !== '_', ARRAY_FILTER_USE_KEY), 'input' => isset($s['input']) ? Wire::object($s['input']) : null, 'output' => isset($s['output']) ? Wire::object($s['output']) : null], $this->steps);
        }

        return $out;
    }
}
