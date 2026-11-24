<?php

declare(strict_types=1);

namespace App\Metrics;

use App\Entity\Node;

/** The current utilization of a node for `/system/nodes`: newest samples of the metric store. */
final readonly class NodeUsage
{
    public function __construct(private MetricStore $store)
    {
    }

    /** @return array{memoryUsedMB: int|null, cpuPercent: float|null} */
    public function for(Node $node): array
    {
        $since = time() - 180;
        $memory = $this->store->latest('node', [$node->getId()], 'memory', $since);
        $cpu = $this->store->latest('node', [$node->getId()], 'cpu', $since);

        return [
            'memoryUsedMB' => $memory === null ? null : (int) round($memory[1] / 1048576),
            'cpuPercent' => $cpu === null ? null : round($cpu[1], 1),
        ];
    }
}
