<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'domains')]
class Domain implements ProjectOwned
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    /** pending, active, failed */
    #[ORM\Column(length: 20)]
    private string $certificate = 'pending';

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'domains')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Project $project,
        #[ORM\ManyToOne(inversedBy: 'domains')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Site $site,
        #[ORM\Column(length: 253, unique: true)]
        private string $hostname,
    ) {
        $this->id = Wire::id();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getProject(): Project
    {
        return $this->project;
    }

    public function getSite(): Site
    {
        return $this->site;
    }

    public function getHostname(): string
    {
        return $this->hostname;
    }

    public function setCertificate(string $certificate): void
    {
        $this->certificate = $certificate;
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'hostname' => $this->hostname,
            'siteId' => $this->site->getId(),
            'certificate' => $this->certificate,
        ];
    }
}
