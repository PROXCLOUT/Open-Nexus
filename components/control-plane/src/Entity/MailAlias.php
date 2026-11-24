<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'mail_aliases')]
#[ORM\UniqueConstraint(columns: ['domain_id', 'source'])]
class MailAlias
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @param list<string> $destinations */
    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private MailDomain $domain,
        /** local part or `*` */
        #[ORM\Column(length: 64)]
        private string $source,
        #[ORM\Column(type: 'json')]
        private array $destinations,
        #[ORM\Column]
        private bool $keepCopy = false,
        #[ORM\Column]
        private bool $enabled = true,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getDomain(): MailDomain
    {
        return $this->domain;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    /** @return list<string> */
    public function getDestinations(): array
    {
        return $this->destinations;
    }

    public function keepsCopy(): bool
    {
        return $this->keepCopy;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /** @param list<string>|null $destinations */
    public function change(?array $destinations, ?bool $keepCopy, ?bool $enabled): void
    {
        $this->destinations = $destinations ?? $this->destinations;
        $this->keepCopy = $keepCopy ?? $this->keepCopy;
        $this->enabled = $enabled ?? $this->enabled;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'mailDomainId' => $this->domain->getId(), 'source' => $this->source, 'address' => $this->source.'@'.$this->domain->getDomain(),
            'destinations' => $this->destinations, 'keepCopy' => $this->keepCopy, 'enabled' => $this->enabled, 'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
