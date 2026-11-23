<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * One value of the local metric store (contracts/metrics.md, development source). Written and read with SQL by `Metrics\SqlMetricStore`,
 * the entity only defines the table. `scope` is `node`, `environment` or `service` (higher levels are sums at read time),
 * `target` the API id, `tier` 0 raw / 1 five minutes / 2 one hour; `peak` is the maximum of a rolled-up bucket.
 */
#[ORM\Entity]
#[ORM\Table(name: 'metric_points')]
class MetricPoint
{
    #[ORM\Id, ORM\Column(length: 16)]
    private string $scope;

    #[ORM\Id, ORM\Column(length: 40)]
    private string $target;

    #[ORM\Id, ORM\Column(length: 16)]
    private string $metric;

    #[ORM\Id, ORM\Column(type: 'smallint')]
    private int $tier;

    #[ORM\Id, ORM\Column(type: 'integer')]
    private int $ts;

    #[ORM\Column(type: 'float')]
    private float $value;

    #[ORM\Column(type: 'float', nullable: true)]
    private ?float $peak = null;
}
