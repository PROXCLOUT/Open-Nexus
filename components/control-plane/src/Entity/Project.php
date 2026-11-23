<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\Role;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'projects')]
class Project
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column(length: 20)]
    private string $status = 'provisioning';

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @var Collection<int, Site> */
    #[ORM\OneToMany(targetEntity: Site::class, mappedBy: 'project', cascade: ['remove'])]
    private Collection $sites;

    /** @var Collection<int, Domain> */
    #[ORM\OneToMany(targetEntity: Domain::class, mappedBy: 'project', cascade: ['remove'])]
    private Collection $domains;

    /** @var Collection<int, Snapshot> */
    #[ORM\OneToMany(targetEntity: Snapshot::class, mappedBy: 'project', cascade: ['remove'])]
    private Collection $snapshots;

    /** @var Collection<int, Membership> */
    #[ORM\OneToMany(targetEntity: Membership::class, mappedBy: 'project', cascade: ['remove'])]
    private Collection $memberships;

    public function __construct(
        #[ORM\Column(length: 60)]
        private string $name,
        /** Also the cell name in nexusd */
        #[ORM\Column(length: 41, unique: true)]
        private string $slug,
        #[ORM\Column(enumType: Isolation::class, length: 20)]
        private Isolation $isolation = Isolation::Standard,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
        $this->sites = new ArrayCollection();
        $this->domains = new ArrayCollection();
        $this->snapshots = new ArrayCollection();
        $this->memberships = new ArrayCollection();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function getIsolation(): Isolation
    {
        return $this->isolation;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
    }

    public function isReady(): bool
    {
        return $this->status === 'ready';
    }

    /** @return Collection<int, Site> */
    public function getSites(): Collection
    {
        return $this->sites;
    }

    /** @return Collection<int, Domain> */
    public function getDomains(): Collection
    {
        return $this->domains;
    }

    /** @return Collection<int, Snapshot> */
    public function getSnapshots(): Collection
    {
        return $this->snapshots;
    }

    public function addMembership(Membership $membership): void
    {
        $this->memberships->add($membership);
    }

    public function toArray(?Role $role = null): array
    {
        $latest = null;
        foreach ($this->snapshots as $snapshot) {
            $latest = max($latest, $snapshot->getCreatedAt());
        }

        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'isolation' => $this->isolation->value,
            'status' => $this->status,
            'role' => $role?->value,
            'summary' => [
                'sites' => count($this->sites),
                'domains' => count($this->domains),
                'lastSnapshotAt' => Wire::iso($latest),
                // Restore tests are not implemented yet
                'lastRestoreTestAt' => null,
            ],
            'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
