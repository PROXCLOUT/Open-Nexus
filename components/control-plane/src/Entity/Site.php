<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'sites')]
class Site implements ProjectOwned
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column(length: 20)]
    private string $status = 'stopped';

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $currentDeploymentId = null;

    /** @var Collection<int, Deployment> */
    #[ORM\OneToMany(targetEntity: Deployment::class, mappedBy: 'site', cascade: ['remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['createdAt' => 'DESC', 'id' => 'DESC'])]
    private Collection $deployments;

    /** @var Collection<int, Domain> */
    #[ORM\OneToMany(targetEntity: Domain::class, mappedBy: 'site', cascade: ['remove'])]
    #[ORM\OrderBy(['id' => 'ASC'])]
    private Collection $domains;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'sites')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Project $project,
        #[ORM\Column(length: 100)]
        private string $name,
        #[ORM\Column(enumType: Runtime::class, length: 20)]
        private Runtime $runtime,
        #[ORM\Column(nullable: true)]
        private ?string $gitUrl = null,
        #[ORM\Column(length: 100, nullable: true)]
        private ?string $branch = 'main',
    ) {
        $this->id = Wire::id();
        $this->deployments = new ArrayCollection();
        $this->domains = new ArrayCollection();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getProject(): Project
    {
        return $this->project;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getRuntime(): Runtime
    {
        return $this->runtime;
    }

    public function getGitUrl(): ?string
    {
        return $this->gitUrl;
    }

    public function getBranch(): ?string
    {
        return $this->branch;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
    }

    public function getCurrentDeploymentId(): ?string
    {
        return $this->currentDeploymentId;
    }

    public function setCurrentDeploymentId(?string $id): void
    {
        $this->currentDeploymentId = $id;
    }

    /** @return Collection<int, Deployment> newest first */
    public function getDeployments(): Collection
    {
        return $this->deployments;
    }

    /** @return list<Deployment> those created after $deployment, oldest first */
    public function deploymentsAfter(Deployment $deployment): array
    {
        $newestFirst = $this->deployments->toArray();

        return array_reverse(array_slice($newestFirst, 0, (int) array_search($deployment, $newestFirst, true)));
    }

    /** @return Collection<int, Domain> */
    public function getDomains(): Collection
    {
        return $this->domains;
    }

    public function toArray(): array
    {
        $primary = $this->domains->first();

        return [
            'id' => $this->id,
            'projectId' => $this->project->getId(),
            'name' => $this->name,
            'runtime' => $this->runtime->value,
            'status' => $this->status,
            'gitUrl' => $this->gitUrl,
            'branch' => $this->branch,
            'url' => $primary ? 'https://'.$primary->getHostname() : null,
            'currentDeploymentId' => $this->currentDeploymentId,
        ];
    }
}
