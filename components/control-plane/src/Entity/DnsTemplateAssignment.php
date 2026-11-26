<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A template assigned to the apex of a zone or to one subdomain of it (`host`). `inherit` takes the rules whose scope fits, `override` lets the rules of this assignment win over inherited ones. */
#[ORM\Entity]
#[ORM\Table(name: 'dns_template_assignments')]
#[ORM\UniqueConstraint(columns: ['zone_id', 'host', 'template_id'])]
class DnsTemplateAssignment
{
    public const MODES = ['inherit', 'override'];

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private DnsZone $zone,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private DnsTemplate $template,
        #[ORM\Column(length: 253)]
        private string $host,
        #[ORM\Column(length: 10)]
        private string $mode = 'inherit',
        #[ORM\Column(nullable: true)]
        private ?int $pinnedVersion = null,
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

    public function getTemplate(): DnsTemplate
    {
        return $this->template;
    }

    public function getHost(): string
    {
        return $this->host;
    }

    public function getMode(): string
    {
        return $this->mode;
    }

    public function getPinnedVersion(): ?int
    {
        return $this->pinnedVersion;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'zoneId' => $this->zone->getId(), 'templateId' => $this->template->getId(), 'templateName' => $this->template->getName(), 'host' => $this->host,
            'mode' => $this->mode, 'pinnedVersion' => $this->pinnedVersion, 'templateVersion' => $this->template->getVersion(), 'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
