<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'deployments')]
class Deployment implements ProjectOwned
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $revision = null;

    /** queued, running, succeeded, failed, rolled_back */
    #[ORM\Column(length: 20)]
    private string $status = 'queued';

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $snapshotId = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'deployments')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Site $site,
        #[ORM\Column(length: 255, nullable: true, name: 'git_ref')]
        private ?string $ref,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getSite(): Site
    {
        return $this->site;
    }

    public function getProject(): Project
    {
        return $this->site->getProject();
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getRef(): ?string
    {
        return $this->ref;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getSnapshotId(): ?string
    {
        return $this->snapshotId;
    }

    public function isActive(): bool
    {
        return in_array($this->status, ['queued', 'running'], true);
    }

    public function start(): void
    {
        $this->status = 'running';
    }

    public function attachSnapshot(Snapshot $snapshot): void
    {
        $this->snapshotId = $snapshot->getId();
    }

    public function finish(string $status, ?string $revision = null): void
    {
        $this->status = $status;
        $this->revision = $revision ?? $this->revision;
        $this->finishedAt = new \DateTimeImmutable();
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'siteId' => $this->site->getId(),
            'ref' => $this->ref,
            'revision' => $this->revision,
            'status' => $this->status,
            'snapshotId' => $this->snapshotId,
            'createdAt' => Wire::iso($this->createdAt),
            'finishedAt' => Wire::iso($this->finishedAt),
        ];
    }
}
