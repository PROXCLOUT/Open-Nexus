<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\Scoped;
use Doctrine\ORM\Mapping as ORM;

/**
 * A rule on a metric, on events, or on a monitor. Owner: a subscription, or none for operators (platform rule).
 * `state` is `ok` or `firing`; `muted` is shown while the rule is disabled.
 */
#[ORM\Entity]
#[ORM\Table(name: 'alert_rules')]
#[ORM\Index(columns: ['subscription_id'])]
class AlertRule implements Scoped
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column(length: 8)]
    private string $state = 'ok';

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastFiredAt = null;

    /** Since when a metric condition is continuously met (the `forSeconds` clock); null = not met */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $breachingSince = null;

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $incidentId = null;

    /**
     * @param array<string, mixed>       $condition
     * @param list<array<string, mixed>> $channels
     * @param array<string, mixed>|null  $quietHours
     */
    public function __construct(
        #[ORM\Column(length: 80)]
        private string $name,
        #[ORM\Column(type: 'json')]
        private array $condition,
        #[ORM\Column(length: 16)]
        private string $severity,
        #[ORM\Column(type: 'json')]
        private array $channels,
        #[ORM\Column(type: 'json', nullable: true)]
        private ?array $quietHours,
        #[ORM\Column]
        private int $repeatMinutes,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $customerId,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $subscriptionId,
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
        return $this->customerId ?? '';
    }

    public function subscriptionId(): ?string
    {
        return $this->subscriptionId;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** @return array<string, mixed> */
    public function getCondition(): array
    {
        return $this->condition;
    }

    public function getSeverity(): string
    {
        return $this->severity;
    }

    /** @return list<array<string, mixed>> */
    public function getChannels(): array
    {
        return $this->channels;
    }

    /** @return array<string, mixed>|null */
    public function getQuietHours(): ?array
    {
        return $this->quietHours;
    }

    public function getRepeatMinutes(): int
    {
        return $this->repeatMinutes;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function isFiring(): bool
    {
        return $this->state === 'firing';
    }

    public function getLastFiredAt(): ?\DateTimeImmutable
    {
        return $this->lastFiredAt;
    }

    public function getBreachingSince(): ?\DateTimeImmutable
    {
        return $this->breachingSince;
    }

    public function getIncidentId(): ?string
    {
        return $this->incidentId;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * @param array<string, mixed>       $condition
     * @param list<array<string, mixed>> $channels
     * @param array<string, mixed>|null  $quietHours
     */
    public function change(string $name, array $condition, string $severity, array $channels, ?array $quietHours, int $repeatMinutes, bool $enabled): void
    {
        if ($condition !== $this->condition) {
            $this->breachingSince = null; // a new condition starts its own clock
        }
        $this->name = $name;
        $this->condition = $condition;
        $this->severity = $severity;
        $this->channels = $channels;
        $this->quietHours = $quietHours;
        $this->repeatMinutes = $repeatMinutes;
        $this->enabled = $enabled;
    }

    public function breaching(?\DateTimeImmutable $since): void
    {
        $this->breachingSince = $since;
    }

    public function fire(string $incidentId, \DateTimeImmutable $at): void
    {
        $this->state = 'firing';
        $this->incidentId = $incidentId;
        $this->lastFiredAt = $at;
    }

    public function repeated(\DateTimeImmutable $at): void
    {
        $this->lastFiredAt = $at;
    }

    public function clear(): void
    {
        $this->state = 'ok';
        $this->incidentId = null;
        $this->breachingSince = null;
    }

    /** @return array<string, mixed> `AlertRule` */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'enabled' => $this->enabled,
            'condition' => $this->condition,
            'severity' => $this->severity,
            'channels' => $this->channels,
            'quietHours' => $this->quietHours,
            'repeatMinutes' => $this->repeatMinutes,
            'subscriptionId' => $this->subscriptionId,
            'state' => $this->enabled ? $this->state : 'muted',
            'lastFiredAt' => Wire::iso($this->lastFiredAt),
            'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
