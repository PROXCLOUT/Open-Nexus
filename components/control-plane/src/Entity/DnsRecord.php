<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** One record of a zone. `name` is the full name without the trailing dot, `value` the data without priority (MX, SRV) and without the trailing dot of a target. */
#[ORM\Entity]
#[ORM\Table(name: 'dns_records')]
#[ORM\Index(columns: ['zone_id', 'name', 'type'])]
class DnsRecord
{
    public const OWNERS = ['user', 'template', 'mail', 'verification', 'certificate', 'ingress', 'system', 'external'];

    /** pending, applied, failed */
    #[ORM\Column(length: 10)]
    private string $state = 'pending';

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $jobId = null;

    /** The record's id at the provider (Cloudflare); `null` until it was written or adopted */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $providerRecordId = null;

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $templateId = null;

    #[ORM\Column(nullable: true)]
    private ?int $templateVersion = null;

    /** Created or changed by hand (or taken over from the provider): template sync never overwrites it */
    #[ORM\Column]
    private bool $isCustom;

    /** Only operators change or delete it; templates never touch it */
    #[ORM\Column]
    private bool $isLocked = false;

    /** `false` = excluded from template sync */
    #[ORM\Column]
    private bool $syncEnabled = true;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastSyncedAt = null;

    /** `missing` (not at the provider any more) or `changed` (different at the provider); found by the reconcile, never overwritten silently */
    #[ORM\Column(length: 10, nullable: true)]
    private ?string $drift = null;

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private DnsZone $zone,
        #[ORM\Column(length: 253)]
        private string $name,
        #[ORM\Column(length: 10)]
        private string $type,
        #[ORM\Column(type: 'text')]
        private string $value,
        #[ORM\Column]
        private int $ttl,
        #[ORM\Column(nullable: true)]
        private ?int $priority = null,
        #[ORM\Column(nullable: true)]
        private ?int $weight = null,
        #[ORM\Column(nullable: true)]
        private ?int $port = null,
        #[ORM\Column(nullable: true)]
        private ?bool $proxied = null,
        #[ORM\Column(length: 200, nullable: true)]
        private ?string $comment = null,
        #[ORM\Column(length: 20)]
        private string $managedBy = 'user',
    ) {
        $this->id = Wire::id();
        $this->updatedAt = new \DateTimeImmutable();
        $this->isCustom = in_array($managedBy, ['user', 'external'], true);
        $managedBy === 'external' && $this->syncEnabled = false;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getZone(): DnsZone
    {
        return $this->zone;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getValue(): string
    {
        return $this->value;
    }

    public function getTtl(): int
    {
        return $this->ttl;
    }

    public function getPriority(): ?int
    {
        return $this->priority;
    }

    public function getWeight(): ?int
    {
        return $this->weight;
    }

    public function getPort(): ?int
    {
        return $this->port;
    }

    public function getManagedBy(): string
    {
        return $this->managedBy;
    }

    public function getState(): string
    {
        return $this->state;
    }

    public function getComment(): ?string
    {
        return $this->comment;
    }

    public function getProviderRecordId(): ?string
    {
        return $this->providerRecordId;
    }

    public function getTemplateId(): ?string
    {
        return $this->templateId;
    }

    public function getTemplateVersion(): ?int
    {
        return $this->templateVersion;
    }

    public function isCustom(): bool
    {
        return $this->isCustom;
    }

    public function isLocked(): bool
    {
        return $this->isLocked;
    }

    public function isSyncEnabled(): bool
    {
        return $this->syncEnabled;
    }

    public function getDrift(): ?string
    {
        return $this->drift;
    }

    public function getLastSyncedAt(): ?\DateTimeImmutable
    {
        return $this->lastSyncedAt;
    }

    public function isProxied(): ?bool
    {
        return $this->proxied;
    }

    public function lock(bool $locked): void
    {
        $this->isLocked = $locked;
    }

    public function setSyncEnabled(bool $enabled): void
    {
        $this->syncEnabled = $enabled;
    }

    /** The record is written by a template of that version (`template` owner) */
    public function fromTemplate(string $templateId, int $version): void
    {
        [$this->templateId, $this->templateVersion, $this->isCustom] = [$templateId, $version, false];
    }

    public function setDrift(?string $drift): void
    {
        $this->drift = $drift;
    }

    /** Written to (or found at) the provider under this id */
    public function synced(string $providerRecordId): void
    {
        [$this->providerRecordId, $this->lastSyncedAt, $this->drift, $this->state, $this->updatedAt] = [$providerRecordId, new \DateTimeImmutable(), null, 'applied', new \DateTimeImmutable()];
    }

    /** A synchronization of the template changes the record: not a manual change (`is_custom` stays false), written at the next push */
    public function updateFromTemplate(string $value, int $ttl, ?int $priority, ?int $weight, ?int $port, ?bool $proxied, ?string $comment, string $templateId, int $version): void
    {
        [$this->value, $this->ttl, $this->priority, $this->weight, $this->port, $this->proxied, $this->comment] = [$value, $ttl, $priority, $weight, $port, $proxied, $comment];
        $this->fromTemplate($templateId, $version);
        $this->requeue();
    }

    /** Takes over what the provider has now (resolving drift with `adopt`); a template record changed that way counts as a manual change */
    public function takeOver(string $value, int $ttl, ?int $priority, ?int $weight, ?int $port, ?bool $proxied, ?string $comment, string $providerId): void
    {
        [$this->value, $this->ttl, $this->priority, $this->weight, $this->port, $this->proxied, $this->comment] = [$value, $ttl, $priority, $weight, $port, $proxied, $comment];
        $this->managedBy === 'template' && $this->isCustom = true;
        $this->synced($providerId);
    }

    /** The record is the one with this id at the provider (without changing its state) */
    public function linkProviderId(string $id): void
    {
        $this->providerRecordId = $id;
    }

    /** Wait for the next write again (the local value is wanted at the provider) */
    public function requeue(): void
    {
        [$this->state, $this->drift, $this->updatedAt] = ['pending', null, new \DateTimeImmutable()];
    }

    /** Forgets the provider id (the record does not exist there any more) */
    public function unlink(): void
    {
        $this->providerRecordId = null;
    }

    /** The platform's own records: mail, ownership proof, certificate challenge, tunnel, the zone itself (never editable) */
    public function isProtected(): bool
    {
        return in_array($this->managedBy, ['mail', 'verification', 'certificate', 'ingress', 'system'], true);
    }

    public function isSystem(): bool
    {
        return $this->managedBy === 'system';
    }

    /** @param array{value?: string, ttl?: int, priority?: int|null, weight?: int|null, port?: int|null, proxied?: bool|null, comment?: string|null} $changes */
    public function change(array $changes): void
    {
        $this->value = $changes['value'] ?? $this->value;
        $this->ttl = $changes['ttl'] ?? $this->ttl;
        $this->priority = array_key_exists('priority', $changes) ? $changes['priority'] : $this->priority;
        $this->weight = array_key_exists('weight', $changes) ? $changes['weight'] : $this->weight;
        $this->port = array_key_exists('port', $changes) ? $changes['port'] : $this->port;
        $this->proxied = array_key_exists('proxied', $changes) ? $changes['proxied'] : $this->proxied;
        $this->comment = array_key_exists('comment', $changes) ? $changes['comment'] : $this->comment;
        $this->managedBy === 'template' && $this->isCustom = true; // a hand-made change to a template record: sync leaves it alone
        $this->drift = null;
        $this->state = 'pending';
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function mark(string $state, ?string $jobId = null): void
    {
        $this->state = $state;
        $this->jobId = $jobId ?? $this->jobId;
        $this->updatedAt = new \DateTimeImmutable();
    }

    /** The stored form for a snapshot (`DnsZoneSnapshot`) @return array<string, mixed> */
    public function snapshot(): array
    {
        return [
            'name' => $this->name, 'type' => $this->type, 'value' => $this->value, 'ttl' => $this->ttl, 'priority' => $this->priority, 'weight' => $this->weight, 'port' => $this->port,
            'proxied' => $this->proxied, 'comment' => $this->comment, 'managedBy' => $this->managedBy, 'isCustom' => $this->isCustom, 'isLocked' => $this->isLocked,
            'syncEnabled' => $this->syncEnabled, 'templateId' => $this->templateId, 'templateVersion' => $this->templateVersion,
        ];
    }

    /** @return array<string, mixed> */
    public function toArray(bool $operator = false): array
    {
        return [
            'id' => $this->id,
            'zoneId' => $this->zone->getId(),
            'name' => $this->name,
            'type' => $this->type,
            'value' => $this->value,
            'ttl' => $this->ttl,
            'priority' => $this->priority,
            'weight' => $this->weight,
            'port' => $this->port,
            'proxied' => $this->proxied,
            'comment' => $this->comment,
            'managedBy' => $this->managedBy,
            'protected' => $this->isProtected(),
            'protectedReason' => $this->isProtected() ? $this->managedBy : null,
            'state' => $this->state,
            'jobId' => $this->jobId,
            'updatedAt' => Wire::iso($this->updatedAt),
            'origin' => $this->managedBy,
            'templateId' => $this->templateId,
            'templateVersion' => $this->templateVersion,
            'isCustom' => $this->isCustom,
            'isLocked' => $this->isLocked,
            'syncEnabled' => $this->syncEnabled,
            'lastSyncedAt' => Wire::iso($this->lastSyncedAt),
            'providerRecordId' => $operator ? $this->providerRecordId : null,
            'drift' => $this->drift,
        ];
    }
}
