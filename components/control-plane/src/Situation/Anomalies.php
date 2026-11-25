<?php

declare(strict_types=1);

namespace App\Situation;

use App\Entity\User;

/**
 * Simple statistical baselines, no model: per layer (WAF, bans, sign-in failures, scanners, malware) the hourly count in the period is compared with the
 * MEDIAN hourly count of the 7 days before the period. A run of hours above `max(10, 3 x median)` is one `traffic_spike` (for bans: `ban_burst`); an origin
 * country with 10 or more events that did not appear at all in the 7 days before is a `new_origin`. The explanation is a fixed pattern (`explanationKey`).
 */
final class Anomalies
{
    private const HOUR = 3600;
    private const BASELINE = 7 * 86400;
    private const MIN_SPIKE = 10;
    private const FACTOR = 3;
    private const NEW_ORIGIN_MIN = 10;
    private const LAYERS = ['waf', 'ips', 'login', 'scan', 'malware'];

    public function __construct(private readonly Signals $signals)
    {
    }

    /**
     * @param list<string> $kinds layers to look at
     *
     * @return list<array<string, mixed>> `SecurityAnomaly`, newest first
     */
    public function detect(User $user, Period $period, array $kinds = self::LAYERS, ?string $kind = null): array
    {
        $layers = array_values(array_intersect(self::LAYERS, $kinds));
        $all = $this->signals->collect($user, $period->from - self::BASELINE, $period->to, $layers, null, null, true);
        $before = array_filter($all, static fn (Signal $s) => $s->ts < $period->from);
        $now = array_filter($all, static fn (Signal $s) => $s->ts >= $period->from);
        $out = [];
        foreach ($layers as $layer) {
            $kindOf = $layer === 'ips' ? 'ban_burst' : 'traffic_spike';
            if ($kind !== null && $kind !== $kindOf) {
                continue;
            }
            array_push($out, ...$this->spikes($layer, $kindOf, $before, $now, $period));
        }
        if ($kind === null || $kind === 'new_origin') {
            array_push($out, ...$this->newOrigins($before, $now));
        }
        usort($out, static fn (array $a, array $b) => strcmp($b['startedAt'], $a['startedAt']));

        return $out;
    }

    /**
     * @param iterable<Signal> $before
     * @param iterable<Signal> $now
     *
     * @return list<array<string, mixed>>
     */
    private function spikes(string $layer, string $kind, iterable $before, iterable $now, Period $period): array
    {
        $history = array_fill(0, intdiv(self::BASELINE, self::HOUR), 0);
        $base = intdiv($period->from - self::BASELINE, self::HOUR);
        foreach ($before as $s) {
            $s->kind === $layer && isset($history[$i = intdiv($s->ts, self::HOUR) - $base]) && ++$history[$i];
        }
        $median = self::median($history);
        $threshold = max(self::MIN_SPIKE, self::FACTOR * max(1.0, $median));

        $hours = [];
        $targets = [];
        foreach ($now as $s) {
            if ($s->kind !== $layer) {
                continue;
            }
            $h = intdiv($s->ts, self::HOUR);
            $hours[$h] = ($hours[$h] ?? 0) + 1;
            $s->targetKey() === null || $targets[$h][$s->targetKey()] = ($targets[$h][$s->targetKey()] ?? 0) + 1;
            $s->targetKey() === null || $targets[$h]['_label'][$s->targetKey()] = [$s->targetType, $s->targetId, $s->targetLabel];
        }
        ksort($hours);
        $runs = [];
        foreach ($hours as $h => $n) {
            if ($n < $threshold) {
                continue;
            }
            $i = count($runs) - 1;
            if ($i >= 0 && $runs[$i]['end'] === $h - 1) {
                $runs[$i]['end'] = $h;
                $runs[$i]['peak'] = max($runs[$i]['peak'], $n);
                $runs[$i]['hours'][] = $h;
            } else {
                $runs[] = ['start' => $h, 'end' => $h, 'peak' => $n, 'hours' => [$h]];
            }
        }
        $out = [];
        foreach ($runs as $r) {
            $dominant = $this->dominant($targets, $r['hours']);
            $ratio = $r['peak'] / max(1.0, $median);
            $out[] = [
                'id' => 'an_'.substr(sha1($kind.$layer.$r['start']), 0, 20),
                'kind' => $kind,
                'severity' => $ratio >= 10 ? 'critical' : ($ratio >= 5 ? 'warning' : 'info'),
                'startedAt' => gmdate('Y-m-d\TH:i:s\Z', $r['start'] * self::HOUR),
                'endedAt' => gmdate('Y-m-d\TH:i:s\Z', ($r['end'] + 1) * self::HOUR),
                'target' => $dominant ?? ['type' => 'platform', 'id' => $layer, 'label' => null],
                'metric' => $layer.'.events_per_hour',
                'value' => (float) $r['peak'],
                'baseline' => (float) $median,
                'explanationKey' => ['key' => 'security.anomaly.explain.'.$kind, 'params' => ['layer' => $layer, 'value' => $r['peak'], 'baseline' => round($median, 1)]],
                'explanation' => null,
            ];
        }

        return $out;
    }

    /**
     * @param iterable<Signal> $before
     * @param iterable<Signal> $now
     *
     * @return list<array<string, mixed>>
     */
    private function newOrigins(iterable $before, iterable $now): array
    {
        $known = [];
        foreach ($before as $s) {
            $s->country === null || $known[$s->country] = true;
        }
        $fresh = [];
        foreach ($now as $s) {
            if ($s->country === null || isset($known[$s->country])) {
                continue;
            }
            $f = &$fresh[$s->country];
            $f ??= ['n' => 0, 'first' => $s->ts];
            ++$f['n'];
            $f['first'] = min($f['first'], $s->ts);
            unset($f);
        }
        $out = [];
        foreach ($fresh as $country => $f) {
            if ($f['n'] < self::NEW_ORIGIN_MIN) {
                continue;
            }
            $out[] = [
                'id' => 'an_'.substr(sha1('new_origin'.$country), 0, 20),
                'kind' => 'new_origin',
                'severity' => $f['n'] >= 10 * self::NEW_ORIGIN_MIN ? 'warning' : 'info',
                'startedAt' => gmdate('Y-m-d\TH:i:s\Z', $f['first']),
                'endedAt' => null,
                'target' => ['type' => 'origin', 'id' => (string) $country, 'label' => (string) $country],
                'metric' => 'origin.events',
                'value' => (float) $f['n'],
                'baseline' => 0.0,
                'explanationKey' => ['key' => 'security.anomaly.explain.new_origin', 'params' => ['country' => (string) $country, 'value' => $f['n']]],
                'explanation' => null,
            ];
        }

        return $out;
    }

    /**
     * @param array<int, array<string, mixed>> $targets per hour: count per target key, plus `_label`
     * @param list<int>                        $hours
     *
     * @return array{type: string, id: string, label: string|null}|null the target with at least half of the events of the run
     */
    private function dominant(array $targets, array $hours): ?array
    {
        $sum = [];
        $labels = [];
        foreach ($hours as $h) {
            foreach ($targets[$h] ?? [] as $key => $n) {
                if ($key === '_label') {
                    $labels += $n;
                } else {
                    $sum[$key] = ($sum[$key] ?? 0) + $n;
                }
            }
        }
        if ($sum === []) {
            return null;
        }
        arsort($sum);
        $key = array_key_first($sum);
        $total = array_sum($sum);
        if ($sum[$key] * 2 < $total) {
            return null;
        }
        [$type, $id, $label] = $labels[$key];

        return ['type' => (string) $type, 'id' => (string) $id, 'label' => $label];
    }

    /** @param list<int> $values */
    public static function median(array $values): float
    {
        if ($values === []) {
            return 0.0;
        }
        sort($values);
        $n = count($values);

        return $n % 2 === 1 ? (float) $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2;
    }
}
