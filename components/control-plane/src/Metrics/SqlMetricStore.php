<?php

declare(strict_types=1);

namespace App\Metrics;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** The development store: one SQL table (`metric_points`), portable between SQLite and PostgreSQL. */
final readonly class SqlMetricStore implements MetricStore
{
    public function __construct(private Connection $db)
    {
    }

    public function write(array $points): void
    {
        foreach (array_chunk($points, 200) as $chunk) {
            foreach ($chunk as $p) {
                $this->db->executeStatement(
                    'INSERT INTO metric_points (scope, target, metric, tier, ts, value, peak) VALUES (?, ?, ?, 0, ?, ?, ?)
                     ON CONFLICT (scope, target, metric, tier, ts) DO UPDATE SET value = excluded.value, peak = excluded.peak',
                    [$p['scope'], $p['target'], $p['metric'], $p['ts'], $p['value'], $p['value']],
                );
            }
        }
    }

    public function read(string $scope, array $targets, string $metric, int $from, int $to, int $tier): array
    {
        if ($targets === []) {
            return [];
        }
        $agg = MetricCatalog::aggregate($metric);
        // for rolled-up tiers the maximum of a bucket is the better "peak" only for MAX metrics; the mean is what the charts draw
        $column = $agg === 'MAX' ? 'COALESCE(peak, value)' : 'value';
        $rows = $this->db->fetchAllNumeric(
            "SELECT ts, {$agg}({$column}) FROM metric_points WHERE scope = ? AND metric = ? AND tier = ? AND ts >= ? AND ts <= ? AND target IN (?) GROUP BY ts ORDER BY ts",
            [$scope, $metric, $tier, $from, $to, $targets],
            [3 => ParameterType::INTEGER, 4 => ParameterType::INTEGER, 5 => ArrayParameterType::STRING],
        );

        return array_map(static fn (array $r) => [(int) $r[0], (float) $r[1]], $rows);
    }

    public function latest(string $scope, array $targets, string $metric, int $notOlderThan): ?array
    {
        if ($targets === []) {
            return null;
        }
        $agg = MetricCatalog::aggregate($metric);
        $row = $this->db->fetchNumeric(
            "SELECT ts, {$agg}(value) FROM metric_points WHERE scope = ? AND metric = ? AND tier = 0 AND ts >= ? AND target IN (?)
             AND ts = (SELECT MAX(ts) FROM metric_points WHERE scope = ? AND metric = ? AND tier = 0 AND ts >= ? AND target IN (?)) GROUP BY ts",
            [$scope, $metric, $notOlderThan, $targets, $scope, $metric, $notOlderThan, $targets],
            [3 => ArrayParameterType::STRING, 7 => ArrayParameterType::STRING],
        );

        return $row === false ? null : [(int) $row[0], (float) $row[1]];
    }

    public function maintain(int $now): void
    {
        $tiers = MetricCatalog::TIERS;
        foreach ([1, 2] as $tier) {
            $source = $tier - 1;
            $step = $tiers[$tier]['step'];
            $done = $this->db->fetchOne('SELECT MAX(ts) FROM metric_points WHERE tier = ?', [$tier]);
            $from = $done === null || $done === false ? $now - $tiers[$source]['retention'] : (int) $done - $step;
            $to = intdiv($now, $step) * $step; // only complete buckets
            if ($to <= $from) {
                continue;
            }
            $this->db->executeStatement(
                "INSERT INTO metric_points (scope, target, metric, tier, ts, value, peak)
                 SELECT scope, target, metric, {$tier}, (ts / {$step}) * {$step}, AVG(value), MAX(COALESCE(peak, value))
                 FROM metric_points WHERE tier = ? AND ts >= ? AND ts < ? GROUP BY scope, target, metric, (ts / {$step}) * {$step}
                 ON CONFLICT (scope, target, metric, tier, ts) DO UPDATE SET value = excluded.value, peak = excluded.peak",
                [$source, intdiv($from, $step) * $step, $to],
            );
        }
        foreach ($tiers as $tier => $spec) {
            $this->db->executeStatement('DELETE FROM metric_points WHERE tier = ? AND ts < ?', [$tier, $now - $spec['retention']]);
        }
    }
}
