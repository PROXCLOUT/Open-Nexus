<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** The identifier of a resource in an external system (`externalRefs`). Unique per (integration, resource type, external id). */
#[ORM\Entity]
#[ORM\Table(name: 'external_refs')]
#[ORM\UniqueConstraint(columns: ['integration_id', 'resource_type', 'external_id'])]
#[ORM\UniqueConstraint(columns: ['integration_id', 'resource_type', 'resource_id'])]
#[ORM\Index(columns: ['resource_type', 'resource_id'])]
class ExternalRef
{
    #[ORM\Id, ORM\Column(length: 26)]
    public string $id;

    #[ORM\Column]
    public \DateTimeImmutable $linkedAt;

    public function __construct(
        #[ORM\Column(length: 26)]
        public string $integrationId,
        #[ORM\Column(length: 20)]
        public string $resourceType,
        #[ORM\Column(length: 26)]
        public string $resourceId,
        #[ORM\Column(length: 200)]
        public string $externalId,
        #[ORM\Column(length: 500, nullable: true)]
        public ?string $url,
    ) {
        $this->id = Wire::id();
        $this->linkedAt = new \DateTimeImmutable();
    }
}
