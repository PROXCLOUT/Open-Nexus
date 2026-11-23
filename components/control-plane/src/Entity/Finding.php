<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A security finding: what is wrong, where, how bad, with evidence and recommended actions. Equal findings (rule, scope, resource) are merged
 * (`fingerprint`, `occurrences`). Status `open` → `acknowledged` → `resolved` (manual, remediated or auto cleared when the check passes again).
 */
#[ORM\Entity]
#[ORM\Table(name: 'findings')]
#[ORM\Index(columns: ['fingerprint', 'status'])]
class Finding
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $firstSeenAt;

    #[ORM\Column]
    private \DateTimeImmutable $lastSeenAt;

    #[ORM\Column(length: 12)]
    private string $status = 'open';

    #[ORM\Column]
    private int $occurrences = 1;

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $acknowledgedBy = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $acknowledgedAt = null;

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $resolvedBy = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $resolvedAt = null;

    /** manual | remediated | auto_cleared */
    #[ORM\Column(length: 12, nullable: true)]
    private ?string $resolution = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $overdueNotifiedAt = null;

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $quarantineId = null;

    /**
     * @param array<string, scalar|null>       $params
     * @param list<array<string, mixed>>       $evidence `{source, time, text}`
     * @param list<array<string, mixed>>       $actions  `RecommendedAction`
     * @param array<string, string|null>       $scope    customerId, subscriptionId, projectId, environmentId, nodeId, resource {type,id}
     */
    public function __construct(
        #[ORM\Column(length: 80)]
        private string $fingerprint,
        #[ORM\Column(length: 60, nullable: true)]
        private ?string $ruleId,
        /** rule | customer_report | operator | quarantine | extension | billing */
        #[ORM\Column(length: 16)]
        private string $source,
        #[ORM\Column(length: 12)]
        private string $layer,
        #[ORM\Column(length: 10)]
        private string $severity,
        #[ORM\Column(type: 'json')]
        private array $params,
        #[ORM\Column(type: 'json')]
        private array $scope,
        #[ORM\Column(type: 'json')]
        private array $evidence,
        #[ORM\Column(type: 'json')]
        private array $actions,
        #[ORM\Column]
        private bool $exploited,
        #[ORM\Column]
        private \DateTimeImmutable $dueAt,
    ) {
        $this->id = Wire::id();
        $this->createdAt = $this->firstSeenAt = $this->lastSeenAt = new \DateTimeImmutable();
    }

    public static function dueIn(string $severity, bool $exploited): \DateTimeImmutable
    {
        return new \DateTimeImmutable($exploited ? '+4 hours' : match ($severity) { 'critical' => '+24 hours', 'warning' => '+7 days', default => '+30 days' });
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getFingerprint(): string
    {
        return $this->fingerprint;
    }

    public function getRuleId(): ?string
    {
        return $this->ruleId;
    }

    public function getLayer(): string
    {
        return $this->layer;
    }

    public function getSeverity(): string
    {
        return $this->severity;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isOpen(): bool
    {
        return $this->status !== 'resolved';
    }

    /** @return array<string, mixed> */
    public function getScope(): array
    {
        return $this->scope;
    }

    public function getDueAt(): \DateTimeImmutable
    {
        return $this->dueAt;
    }

    public function isExploited(): bool
    {
        return $this->exploited;
    }

    /** @return list<array<string, mixed>> */
    public function getActions(): array
    {
        return $this->actions;
    }

    public function overdue(): bool
    {
        return $this->isOpen() && $this->dueAt <= new \DateTimeImmutable();
    }

    public function wasOverdueNotified(): bool
    {
        return $this->overdueNotifiedAt !== null;
    }

    public function markOverdueNotified(): void
    {
        $this->overdueNotifiedAt = new \DateTimeImmutable();
    }

    /** The same finding seen again: merge */
    public function seenAgain(array $evidence): void
    {
        ++$this->occurrences;
        $this->lastSeenAt = new \DateTimeImmutable();
        $this->evidence = $evidence;
    }

    public function acknowledge(string $by): void
    {
        $this->status = 'acknowledged';
        $this->acknowledgedBy = $by;
        $this->acknowledgedAt = new \DateTimeImmutable();
    }

    public function resolve(string $resolution, ?string $by): void
    {
        $this->status = 'resolved';
        $this->resolution = $resolution;
        $this->resolvedBy = $by;
        $this->resolvedAt = new \DateTimeImmutable();
    }

    public function attachQuarantine(string $id): void
    {
        $this->quarantineId = $id;
    }

    /**
     * @param bool $simple customer view: simple wording and only customer-suitable evidence
     *
     * @return array<string, mixed> `SecurityFinding`
     */
    public function toArray(bool $simple = false): array
    {
        $title = 'finding.'.($this->ruleId ?? 'manual').'.title'.($simple ? '.simple' : '');
        $evidence = $simple ? [] : $this->evidence;

        return [
            'id' => $this->id,
            'fingerprint' => $this->fingerprint,
            'ruleId' => $this->ruleId,
            'source' => $this->source,
            'layer' => $this->layer,
            'severity' => $this->severity,
            'status' => $this->status,
            'titleKey' => $title,
            'params' => Wire::object($this->params),
            'whatHappened' => ['key' => 'finding.'.($this->ruleId ?? 'manual').'.what'.($simple ? '.simple' : ''), 'params' => Wire::object($this->params)],
            'scope' => ['layer' => $this->layer] + $this->scope + ['customerId' => null, 'subscriptionId' => null, 'projectId' => null, 'environmentId' => null, 'nodeId' => null, 'resource' => null],
            'evidence' => $evidence,
            'recommendedActions' => array_map(static fn (array $a) => $a + ['params' => new \stdClass()], $this->actions),
            'exploited' => $this->exploited,
            'occurrences' => $this->occurrences,
            'dueAt' => Wire::iso($this->dueAt),
            'quarantineId' => $this->quarantineId,
            'acknowledgedBy' => $this->acknowledgedBy,
            'acknowledgedAt' => Wire::iso($this->acknowledgedAt),
            'resolvedBy' => $this->resolvedBy,
            'resolvedAt' => Wire::iso($this->resolvedAt),
            'resolution' => $this->resolution,
            'firstSeenAt' => Wire::iso($this->firstSeenAt),
            'lastSeenAt' => Wire::iso($this->lastSeenAt),
            'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
