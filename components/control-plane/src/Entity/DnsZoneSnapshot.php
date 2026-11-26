<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** The records of a zone before a critical change (template sync, import `replace`, restore): what "undo" restores. The last {@see self::KEEP} are kept. */
#[ORM\Entity]
#[ORM\Table(name: 'dns_zone_snapshots')]
#[ORM\Index(columns: ['zone_id', 'created_at'])]
class DnsZoneSnapshot
{
    public const REASONS = ['template_sync', 'import_replace', 'restore', 'manual'];
    public const KEEP = 20;

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @param list<array<string, mixed>> $records the stored form of each record (see `DnsRecord::snapshot()`) */
    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private DnsZone $zone,
        #[ORM\Column(length: 20)]
        private string $reason,
        #[ORM\Column(type: 'json')]
        private array $records,
        #[ORM\Column(length: 190, nullable: true)]
        private ?string $createdBy = null,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getZone(): DnsZone
    {
        return $this->zone;
    }

    /** @return list<array<string, mixed>> */
    public function getRecords(): array
    {
        return $this->records;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['id' => $this->id, 'zoneId' => $this->zone->getId(), 'reason' => $this->reason, 'recordCount' => count($this->records), 'createdBy' => $this->createdBy, 'createdAt' => Wire::iso($this->createdAt)];
    }
}
