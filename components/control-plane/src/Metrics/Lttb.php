<?php

declare(strict_types=1);

namespace App\Metrics;

/** Largest-Triangle-Three-Buckets downsampling (Steinarsson 2013): keeps the visual shape, spikes included. */
final class Lttb
{
    /**
     * @param list<array{int, float}> $points ascending by time
     *
     * @return list<array{int, float}> at most `$threshold` points, first and last always kept
     */
    public static function downsample(array $points, int $threshold): array
    {
        $n = count($points);
        if ($threshold >= $n || $n <= 2) {
            return $points;
        }
        if ($threshold < 3) {
            return [$points[0], $points[$n - 1]];
        }
        $every = ($n - 2) / ($threshold - 2);
        $out = [$points[0]];
        $a = 0;
        for ($i = 0; $i < $threshold - 2; ++$i) {
            // average of the next bucket
            $nextStart = (int) floor(($i + 1) * $every) + 1;
            $nextEnd = min((int) floor(($i + 2) * $every) + 1, $n);
            $avgX = $avgY = 0.0;
            $count = max(1, $nextEnd - $nextStart);
            for ($j = $nextStart; $j < $nextEnd; ++$j) {
                $avgX += $points[$j][0];
                $avgY += $points[$j][1];
            }
            $avgX /= $count;
            $avgY /= $count;
            // the point of the current bucket with the largest triangle
            $start = (int) floor($i * $every) + 1;
            $end = min((int) floor(($i + 1) * $every) + 1, $n - 1);
            [$ax, $ay] = $points[$a];
            $best = -1.0;
            $pick = $start;
            for ($j = $start; $j < $end; ++$j) {
                $area = abs(($ax - $avgX) * ($points[$j][1] - $ay) - ($ax - $points[$j][0]) * ($avgY - $ay));
                if ($area > $best) {
                    $best = $area;
                    $pick = $j;
                }
            }
            $out[] = $points[$pick];
            $a = $pick;
        }
        $out[] = $points[$n - 1];

        return $out;
    }
}
