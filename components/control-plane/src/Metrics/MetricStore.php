<?php

declare(strict_types=1);

namespace App\Metrics;

/**
 * The storage seam of metrics (contracts/metrics.md "Quellen"): development uses `SqlMetricStore`; production reads VictoriaMetrics
 * with a fixed set of prepared queries behind the same interface (never a query of the user).
 */
interface MetricStore
{
    /** @param list<array{scope: string, target: string, metric: string, ts: int, value: float}> $points raw points (tier 0) */
    public function write(array $points): void;

    /**
     * Values of one metric over several targets of one store scope, combined per timestamp (`SUM`, or `MAX` for latency).
     *
     * @param list<string> $targets
     *
     * @return list<array{int, float}> ascending
     */
    public function read(string $scope, array $targets, string $metric, int $from, int $to, int $tier): array;

    /**
     * The newest raw value of a metric over several targets (combined like `read`), or null when nothing newer than `$notOlderThan`.
     *
     * @param list<string> $targets
     *
     * @return array{int, float}|null
     */
    public function latest(string $scope, array $targets, string $metric, int $notOlderThan): ?array;

    /** Rolls raw points up into the 5-minute and 1-hour tiers and drops what is past retention */
    public function maintain(int $now): void;
}
