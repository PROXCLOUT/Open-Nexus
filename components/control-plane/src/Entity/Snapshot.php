<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'snapshots')]
#[ORM\Index(columns: ['job_id', 'kind'])]
class Snapshot implements ProjectOwned
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'snapshots')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Project $project,
        /** Snapshot id inside nexusd */
        #[ORM\Column(length: 100)]
        private string $nexusdId,
        #[ORM\Column(length: 255)]
        private string $label,
        #[ORM\Column(length: 20)]
        private string $kind,
        #[ORM\Column]
        private int $sizeBytes = 0,
        /** Makes automatic snapshots idempotent per job */
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $jobId = null,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getProject(): Project
    {
        return $this->project;
    }

    public function getNexusdId(): string
    {
        return $this->nexusdId;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'projectId' => $this->project->getId(),
            'label' => $this->label,
            'kind' => $this->kind,
            'sizeBytes' => $this->sizeBytes,
            'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
