<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A named, parameterized request to the external system ("custom API query"). */
#[ORM\Entity]
#[ORM\Table(name: 'integration_actions')]
#[ORM\UniqueConstraint(columns: ['integration_id', 'item_key'])]
class IntegrationAction extends IntegrationPart
{
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $lastCallAt = null;

    #[ORM\Column(nullable: true)]
    public ?int $lastStatus = null;
}
