<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\Scoped;
use Doctrine\ORM\Mapping as ORM;

/** An outage of a monitor (`monitor.down` ... `monitor.up`) or a firing alert rule (`alert.fired` ... `alert.resolved`). */
#[ORM\Entity]
#[ORM\Table(name: 'incidents')]
#[ORM\Index(columns: ['source_type', 'source_id'])]
#[ORM\Index(columns: ['subscription_id'])]
class Incident implements Scoped
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    /** open, acknowledged, resolved */
    #[ORM\Column(length: 16)]
    private string $state = 'open';

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $acknowledgedAt = null;

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $acknowledgedBy = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $resolvedAt = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $note = null;

    /** Last repeat notification (alert incidents) */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastNotifiedAt = null;

    /** @param list<string> $affectedLocations */
    public function __construct(
        #[ORM\Column(length: 16)]
        private string $sourceType,
        #[ORM\Column(length: 26)]
        private string $sourceId,
        #[ORM\Column(length: 16)]
        private string $severity,
        /** display name of the source at the time (monitor or rule name) */
        #[ORM\Column(length: 80)]
        private string $sourceName,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $customerId,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $subscriptionId,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $environmentId,
        #[ORM\Column]
        private \DateTimeImmutable $startedAt,
        #[ORM\Column(type: 'json')]
        private array $affectedLocations = [],
    ) {
        $this->id = Wire::id();
        $this->lastNotifiedAt = $startedAt;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function customerId(): string
    {
        return $this->customerId ?? '';
    }

    public function subscriptionId(): ?string
    {
        return $this->subscriptionId;
    }

    public function getEnvironmentId(): ?string
    {
        return $this->environmentId;
    }

    public function getSourceType(): string
    {
        return $this->sourceType;
    }

    public function getSourceId(): string
    {
        return $this->sourceId;
    }

    public function getSeverity(): string
    {
        return $this->severity;
    }

    public function getState(): string
    {
        return $this->state;
    }

    public function isResolved(): bool
    {
        return $this->state === 'resolved';
    }

    public function isAcknowledged(): bool
    {
        return $this->state === 'acknowledged';
    }

    public function getStartedAt(): \DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getResolvedAt(): ?\DateTimeImmutable
    {
        return $this->resolvedAt;
    }

    public function getLastNotifiedAt(): ?\DateTimeImmutable
    {
        return $this->lastNotifiedAt;
    }

    public function notified(\DateTimeImmutable $at): void
    {
        $this->lastNotifiedAt = $at;
    }

    /** @param list<string> $locations */
    public function affect(array $locations): void
    {
        $this->affectedLocations = $locations;
    }

    public function acknowledge(string $userId, ?string $note, \DateTimeImmutable $at): void
    {
        $this->state = 'acknowledged';
        $this->acknowledgedAt = $at;
        $this->acknowledgedBy = $userId;
        $this->note = $note;
    }

    public function resolve(\DateTimeImmutable $at): void
    {
        $this->state = 'resolved';
        $this->resolvedAt = $at;
    }

    public function durationSeconds(?\DateTimeImmutable $now = null): int
    {
        return max(0, ($this->resolvedAt ?? $now ?? new \DateTimeImmutable())->getTimestamp() - $this->startedAt->getTimestamp());
    }

    /** @return array<string, mixed> `Incident` */
    public function toArray(): array
    {
        $monitor = $this->sourceType === 'monitor';

        return [
            'id' => $this->id,
            'sourceType' => $this->sourceType,
            'sourceId' => $this->sourceId,
            'title' => ['key' => $monitor ? 'incident.title.monitor_down' : 'incident.title.alert_fired', 'params' => [$monitor ? 'monitor' : 'rule' => $this->sourceName]],
            'severity' => $this->severity,
            'state' => $this->state,
            'subscriptionId' => $this->subscriptionId,
            'environmentId' => $this->environmentId,
            'startedAt' => Wire::iso($this->startedAt),
            'acknowledgedAt' => Wire::iso($this->acknowledgedAt),
            'acknowledgedBy' => $this->acknowledgedBy,
            'resolvedAt' => Wire::iso($this->resolvedAt),
            'durationSeconds' => $this->resolvedAt === null ? null : $this->durationSeconds(),
            'note' => $this->note,
            'affectedLocations' => $this->affectedLocations,
        ];
    }
}
