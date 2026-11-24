<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\Scoped;
use Doctrine\ORM\Mapping as ORM;

/**
 * An automation (ADR-0008): trigger plus linear steps as JSON, versioned. `subscriptionId` null = platform-wide (operators).
 * It acts with the rights of its owner (`ownerId`, shown as `createdBy`): whoever last saves the definition becomes the owner,
 * so nobody can lend a stronger person's rights to steps they wrote themselves.
 */
#[ORM\Entity]
#[ORM\Table(name: 'automations')]
#[ORM\Index(columns: ['subscription_id'])]
#[ORM\Index(columns: ['trigger_type', 'enabled'])]
#[ORM\UniqueConstraint(columns: ['webhook_token'])]
class Automation implements Scoped
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private int $version = 1;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /** `event`, `webhook` or `schedule` (denormalized from the trigger for lookups) */
    #[ORM\Column(length: 20)]
    private string $triggerType;

    /** Public part of the webhook URL */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $webhookToken = null;

    /** HMAC key of the webhook trigger, encrypted (App\Security\Secrets) */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $webhookSecret = null;

    #[ORM\Column(length: 12, nullable: true)]
    private ?string $lastTick = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastRunAt = null;

    /**
     * @param array<string, mixed>       $trigger
     * @param list<array<string, mixed>> $steps
     */
    public function __construct(
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $subscriptionId,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $customerId,
        #[ORM\Column(length: 120)]
        private string $name,
        #[ORM\Column(length: 1000, nullable: true)]
        private ?string $description,
        #[ORM\Column]
        private bool $enabled,
        #[ORM\Column(name: 'trigger_def', type: 'json')]
        private array $trigger,
        #[ORM\Column(type: 'json')]
        private array $steps,
        #[ORM\Column(length: 180)]
        private string $createdBy,
        #[ORM\Column(length: 26)]
        private string $ownerId,
    ) {
        $this->id = Wire::id();
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
        $this->triggerType = (string) $trigger['type'];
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

    public function isPlatform(): bool
    {
        return $this->subscriptionId === null;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): void
    {
        $this->enabled = $enabled;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    /** @return array<string, mixed> */
    public function getTrigger(): array
    {
        return $this->trigger;
    }

    public function getTriggerType(): string
    {
        return $this->triggerType;
    }

    /** @return list<array<string, mixed>> */
    public function getSteps(): array
    {
        return $this->steps;
    }

    public function getCreatedBy(): string
    {
        return $this->createdBy;
    }

    public function getOwnerId(): string
    {
        return $this->ownerId;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getWebhookToken(): ?string
    {
        return $this->webhookToken;
    }

    public function getWebhookSecret(): ?string
    {
        return $this->webhookSecret;
    }

    public function setWebhook(?string $token, ?string $encryptedSecret): void
    {
        $this->webhookToken = $token;
        $this->webhookSecret = $encryptedSecret;
    }

    public function getLastTick(): ?string
    {
        return $this->lastTick;
    }

    public function markTick(string $minute): void
    {
        $this->lastTick = $minute;
    }

    public function getLastRunAt(): ?\DateTimeImmutable
    {
        return $this->lastRunAt;
    }

    public function markRun(\DateTimeImmutable $at): void
    {
        $this->lastRunAt = $at;
    }

    /**
     * @param array<string, mixed>       $trigger
     * @param list<array<string, mixed>> $steps
     */
    public function replace(string $name, ?string $description, bool $enabled, array $trigger, array $steps, string $ownerEmail, string $ownerId): void
    {
        [$this->name, $this->description, $this->enabled, $this->trigger, $this->steps] = [$name, $description, $enabled, $trigger, $steps];
        $this->triggerType = (string) $trigger['type'];
        [$this->createdBy, $this->ownerId] = [$ownerEmail, $ownerId];
        ++$this->version;
        $this->updatedAt = new \DateTimeImmutable();
    }

    /**
     * @param array<string, mixed>|null $lastRun
     * @param list<string>              $permissions
     *
     * @return array<string, mixed> `Automation`
     */
    public function toArray(string $baseUrl, ?array $lastRun, array $permissions): array
    {
        $trigger = $this->trigger;
        if ($this->triggerType === 'webhook') {
            $trigger['url'] = $this->webhookToken === null ? null : rtrim($baseUrl, '/').'/api/v1/hooks/'.$this->webhookToken;
            $trigger['secretSet'] = $this->webhookSecret !== null;
        }

        return [
            'id' => $this->id,
            'subscriptionId' => $this->subscriptionId,
            'name' => $this->name,
            'description' => $this->description,
            'enabled' => $this->enabled,
            'trigger' => $trigger,
            'steps' => $this->steps,
            'version' => $this->version,
            'createdBy' => $this->createdBy,
            'createdAt' => Wire::iso($this->createdAt),
            'updatedAt' => Wire::iso($this->updatedAt),
            'lastRun' => $lastRun,
            'permissions' => $permissions,
        ];
    }
}
