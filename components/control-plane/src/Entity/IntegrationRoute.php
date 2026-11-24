<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** An inbound route (`POST /hooks/i/{integrationKey}/{routeKey}`). */
#[ORM\Entity]
#[ORM\Table(name: 'integration_routes')]
#[ORM\UniqueConstraint(columns: ['integration_id', 'item_key'])]
class IntegrationRoute extends IntegrationPart
{
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $lastDeliveryAt = null;
}
