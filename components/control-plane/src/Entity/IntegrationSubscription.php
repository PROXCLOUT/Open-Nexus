<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** An event subscription: OpenNexus events are sent to the external system. `key` is the id of the subscription. */
#[ORM\Entity]
#[ORM\Table(name: 'integration_subscriptions')]
#[ORM\Index(columns: ['integration_id'])]
class IntegrationSubscription extends IntegrationPart
{
    /** @var array<string, mixed>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    public ?array $lastDelivery = null;
}
