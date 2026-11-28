<?php

declare(strict_types=1);

namespace App\Metrics;

/** The metrics of contracts/metrics.md: unit, the scopes they exist in, how a parent scope aggregates, and the retention tiers. */
final class MetricCatalog
{
    public const SCOPES = ['node', 'subscription', 'project', 'environment', 'service'];
    private const ALL = self::SCOPES;
    private const EDGE = ['environment', 'service'];

    /** metric => [unit, scopes] */
    public const METRICS = [
        'cpu' => ['percent', self::ALL],
        'memory' => ['bytes', self::ALL],
        'disk' => ['bytes', self::ALL],
        'net_in' => ['bytes_per_second', self::ALL],
        'net_out' => ['bytes_per_second', self::ALL],
        'load' => ['load', ['node']],
        'requests' => ['per_second', self::EDGE],
        'latency_p95' => ['milliseconds', self::EDGE],
        'errors' => ['per_second', self::EDGE],
        'ai_tokens' => ['count', ['subscription', 'project']],
    ];

    /** Raw 15 s resolution for 2 days, 5 minutes for 30 days, 1 hour for 13 months (dev may keep less, never more) */
    public const TIERS = [
        0 => ['step' => 15, 'retention' => 172800],
        1 => ['step' => 300, 'retention' => 2592000],
        2 => ['step' => 3600, 'retention' => 34214400],
    ];

    public static function unit(string $metric): string
    {
        return self::METRICS[$metric][0];
    }

    public static function supports(string $metric, string $scope): bool
    {
        return in_array($scope, self::METRICS[$metric][1] ?? [], true);
    }

    /** `latency_p95` of a parent is the maximum of its parts, everything else the sum */
    public static function aggregate(string $metric): string
    {
        return $metric === 'latency_p95' ? 'MAX' : 'SUM';
    }

    /** The finest tier whose retention still covers `$from` */
    public static function tierFor(int $from, int $now): int
    {
        foreach (self::TIERS as $tier => $spec) {
            if ($now - $from <= $spec['retention']) {
                return $tier;
            }
        }

        return array_key_last(self::TIERS);
    }
}
