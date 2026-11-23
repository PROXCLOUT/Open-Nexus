<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** An open `GET /metrics/live` stream: the per-user limit counts these rows (shared by all PHP workers). */
#[ORM\Entity]
#[ORM\Table(name: 'metric_live_connections')]
#[ORM\Index(columns: ['user_id'])]
class LiveConnection
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column(length: 26)]
    private string $userId;

    #[ORM\Column(type: 'integer')]
    private int $touchedAt;
}
