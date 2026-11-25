<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Evidence of a quarantine (filesystem snapshot, memory dump, log extract): metadata only; the content stays on the node. */
#[ORM\Entity]
#[ORM\Table(name: 'evidence')]
class Evidence
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $retentionUntil;

    public function __construct(
        #[ORM\Column(length: 26)]
        private string $quarantineId,
        /** filesystem_snapshot | memory_dump | log_extract */
        #[ORM\Column(length: 24)]
        private string $type,
        #[ORM\Column(length: 26)]
        private string $nodeId,
        #[ORM\Column(length: 40, nullable: true)]
        private ?string $cellId,
        #[ORM\Column(length: 80)]
        private string $sha256,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $subscriptionId,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $projectId,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $environmentId,
        /** nexusd reference (snapshot id, memory dump reference) */
        #[ORM\Column(length: 120, nullable: true)]
        private ?string $ref = null,
        #[ORM\Column(nullable: true)]
        private ?int $sizeBytes = null,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $findingId = null,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
        $this->retentionUntil = $this->createdAt->modify('+90 days');
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getQuarantineId(): string
    {
        return $this->quarantineId;
    }

    public function getSubscriptionId(): ?string
    {
        return $this->subscriptionId;
    }

    public function getProjectId(): ?string
    {
        return $this->projectId;
    }

    public function getEnvironmentId(): ?string
    {
        return $this->environmentId;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getNodeId(): string
    {
        return $this->nodeId;
    }

    public function getCellId(): ?string
    {
        return $this->cellId;
    }

    public function getSha256(): string
    {
        return $this->sha256;
    }

    /** nexusd reference: the id of the evidence snapshot (or of the memory dump) */
    public function getRef(): ?string
    {
        return $this->ref;
    }

    public function getSizeBytes(): ?int
    {
        return $this->sizeBytes;
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'quarantineId' => $this->quarantineId,
            'findingId' => $this->findingId,
            'type' => $this->type,
            'nodeId' => $this->nodeId,
            'cellId' => $this->cellId,
            'sizeBytes' => $this->sizeBytes,
            'sha256' => $this->sha256,
            'createdAt' => Wire::iso($this->createdAt),
            'retentionUntil' => Wire::iso($this->retentionUntil),
        ];
    }
}
