<?php

declare(strict_types=1);

namespace App\Metrics;

/**
 * What a metric request refers to: the API scope and id, the display name (never sent to the store), the scope and ids that
 * hold the points (environments and services; parents are sums of their environments), and the effective limits per metric.
 */
final readonly class MetricTarget
{
    /**
     * @param list<string>         $targets ids in the store
     * @param array<string, float> $limits  metric => limit in the unit of the metric
     */
    public function __construct(
        public string $scope,
        public string $id,
        public string $label,
        public string $storeScope,
        public array $targets,
        public array $limits = [],
    ) {
    }
}
