<?php

declare(strict_types=1);

namespace App\Metrics;

use App\Api\ProblemException;
use App\Capacity\CapacitySettings;

/** Reads series from the store: tier choice, server-side LTTB downsampling, gaps as `null`, summary from the undownsampled data (contracts/metrics.md). */
final readonly class MetricQuery
{
    public const RANGES = ['1h' => 3600, '24h' => 86400, '7d' => 604800, '30d' => 2592000];
    private const CRITICAL_PCT = 95;
    /** A value older than this is "no measurement" for live displays */
    private const STALE_SECONDS = 180;

    public function __construct(private MetricStore $store, private CapacitySettings $capacity)
    {
    }

    /**
     * @return list<string> validated metric names
     *
     * @throws ProblemException 422 validation.failed|metrics.metric_unsupported
     */
    public static function metrics(string $raw, string $scope): array
    {
        $names = array_values(array_unique(array_filter(array_map('trim', explode(',', $raw)), static fn (string $m) => $m !== '')));
        $names === [] && throw ProblemException::invalid('metrics', 'required');
        count($names) <= 20 || throw ProblemException::invalid('metrics', 'too many');
        foreach ($names as $name) {
            isset(MetricCatalog::METRICS[$name]) || throw ProblemException::invalid('metrics', 'unknown metric');
            MetricCatalog::supports($name, $scope) || throw new ProblemException(422, 'metrics.metric_unsupported', ['metric' => $name, 'scope' => $scope]);
        }

        return $names;
    }

    /**
     * @param list<string> $metrics
     *
     * @return array<string, mixed> `MetricSeriesResponse`
     */
    public function series(MetricTarget $target, array $metrics, int $from, int $to, int $maxPoints, int $now): array
    {
        $oldest = $now - MetricCatalog::TIERS[array_key_last(MetricCatalog::TIERS)]['retention'];
        $truncated = $from < $oldest;
        $from = max($from, $oldest);
        $tier = MetricCatalog::tierFor($from, $now);
        $step = MetricCatalog::TIERS[$tier]['step'];
        $series = [];
        $stepSeconds = $step;
        foreach ($metrics as $metric) {
            $raw = $this->store->read($target->storeScope, $target->targets, $metric, $from, $to, $tier);
            $points = $this->shape($raw, $maxPoints, $step);
            $stepSeconds = max($stepSeconds, $this->spacing($points, $step));
            $values = array_column($raw, 1);
            $entry = [
                'metric' => $metric,
                'unit' => MetricCatalog::unit($metric),
                'points' => $points,
                'summary' => [
                    'current' => $raw === [] ? null : end($values),
                    'min' => $values === [] ? null : min($values),
                    'max' => $values === [] ? null : max($values),
                    'avg' => $values === [] ? null : array_sum($values) / count($values),
                ],
            ];
            isset($target->limits[$metric]) && $entry['limit'] = $target->limits[$metric];
            $series[] = $entry;
        }

        return [
            'scope' => $target->scope,
            'id' => $target->id,
            'from' => gmdate('Y-m-d\TH:i:s\Z', $from),
            'to' => gmdate('Y-m-d\TH:i:s\Z', $to),
            'stepSeconds' => $stepSeconds,
            'truncated' => $truncated,
            'series' => $series,
        ];
    }

    /**
     * @param list<string> $metrics
     *
     * @return list<array<string, mixed>> `MetricSummaryItem`s
     */
    public function summary(MetricTarget $target, array $metrics, int $range, int $now): array
    {
        $items = [];
        foreach ($metrics as $metric) {
            $current = $this->window($target, $metric, $now - $range, $now, $now);
            $previous = $this->window($target, $metric, $now - 2 * $range, $now - $range, $now);
            $cur = $current === [] ? null : end($current)[1];
            $prev = $previous === [] ? null : end($previous)[1];
            $spark = array_map(static fn (array $p) => $p[1], $this->shape($current, 30, MetricCatalog::TIERS[MetricCatalog::tierFor($now - $range, $now)]['step']));
            $items[] = [
                'metric' => $metric,
                'unit' => MetricCatalog::unit($metric),
                'current' => $cur,
                'previous' => $prev,
                'changePct' => $cur === null || $prev === null || $prev == 0 ? null : round(($cur - $prev) / $prev * 100, 2),
                'sparkline' => $spark,
            ];
        }

        return $items;
    }

    /**
     * One live sample of a target: newest value per metric, limit, percentage and status.
     *
     * @param list<string> $metrics
     *
     * @return array<string, mixed> `MetricLiveSample`
     */
    public function live(MetricTarget $target, array $metrics, int $now): array
    {
        $warn = $this->capacity->warnAtPct();
        $values = [];
        foreach ($metrics as $metric) {
            $latest = $this->store->latest($target->storeScope, $target->targets, $metric, $now - self::STALE_SECONDS);
            $value = $latest === null ? null : $latest[1];
            $limit = $target->limits[$metric] ?? null;
            $pct = $value !== null && $limit !== null && $limit > 0 ? round($value / $limit * 100, 1) : null;
            $values[] = [
                'metric' => $metric,
                'unit' => MetricCatalog::unit($metric),
                'value' => $value,
                'limit' => $limit,
                'pct' => $pct,
                'status' => $pct === null ? ($value === null ? 'unknown' : 'ok') : ($pct >= self::CRITICAL_PCT ? 'critical' : ($pct >= $warn ? 'warning' : 'ok')),
            ];
        }

        return ['t' => $now, 'scope' => $target->scope, 'id' => $target->id, 'label' => $target->label, 'values' => $values];
    }

    /** @return array{int, float}|null newest value of a metric, for other modules (node page, capacity) */
    public function latest(MetricTarget $target, string $metric, int $now): ?array
    {
        return $this->store->latest($target->storeScope, $target->targets, $metric, $now - self::STALE_SECONDS);
    }

    /** @return list<array{int, float}> */
    private function window(MetricTarget $target, string $metric, int $from, int $to, int $now): array
    {
        return $this->store->read($target->storeScope, $target->targets, $metric, max($from, $now - MetricCatalog::TIERS[2]['retention']), $to, MetricCatalog::tierFor($from, $now));
    }

    /**
     * Downsamples to at most `$maxPoints` entries; a gap (no point for more than a few steps) stays visible as a `null` point.
     *
     * @param list<array{int, float}> $raw
     *
     * @return list<array{int, float|null}>
     */
    private function shape(array $raw, int $maxPoints, int $step): array
    {
        if ($raw === []) {
            return [];
        }
        $gap = max($step * 4, 120);
        $segments = [[]];
        $previous = null;
        foreach ($raw as $point) {
            if ($previous !== null && $point[0] - $previous > $gap) {
                $segments[] = [];
            }
            $segments[array_key_last($segments)][] = $point;
            $previous = $point[0];
        }
        if (count($segments) * 3 > $maxPoints) {
            $segments = [$raw]; // so many gaps that markers would eat the budget: plain downsampling
        }
        $budget = $maxPoints - (count($segments) - 1);
        $out = [];
        for ($try = 0; $try < 6; ++$try) {
            $out = [];
            foreach ($segments as $i => $segment) {
                $share = max(min(count($segment), 2), (int) floor($budget * count($segment) / count($raw)));
                $out = [...$out, ...($i > 0 ? [[$segments[$i - 1][array_key_last($segments[$i - 1])][0] + $step, null]] : []), ...Lttb::downsample($segment, $share)];
            }
            if (count($out) <= $maxPoints) {
                break;
            }
            $budget -= count($out) - $maxPoints;
        }

        return count($out) > $maxPoints ? array_slice($out, 0, $maxPoints) : $out;
    }

    /** @param list<array{int, float|null}> $points */
    private function spacing(array $points, int $step): int
    {
        $real = array_values(array_filter($points, static fn (array $p) => $p[1] !== null));
        if (count($real) < 2) {
            return $step;
        }

        return max($step, (int) round(($real[count($real) - 1][0] - $real[0][0]) / (count($real) - 1)));
    }
}
