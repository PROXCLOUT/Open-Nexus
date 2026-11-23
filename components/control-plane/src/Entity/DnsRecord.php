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
    public const OWNERS = ['user', 'template', 'mail', 'verification', 'certificate', 'ingress', 'system'];

    /** pending, applied, failed */
    #[ORM\Column(length: 10)]
    private string $state = 'pending';

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $jobId = null;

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
        $this->state = 'pending';
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function mark(string $state, ?string $jobId = null): void
    {
        $this->state = $state;
        $this->jobId = $jobId ?? $this->jobId;
        $this->updatedAt = new \DateTimeImmutable();
    }

    /** @return array<string, mixed> */
    public function toArray(): array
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
        ];
    }
}
