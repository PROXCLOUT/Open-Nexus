<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A data card (hub mode): shows data of the external system in the context of a customer, subscription or project. */
#[ORM\Entity]
#[ORM\Table(name: 'integration_cards')]
#[ORM\UniqueConstraint(columns: ['integration_id', 'item_key'])]
class IntegrationCard extends IntegrationPart
{
}
