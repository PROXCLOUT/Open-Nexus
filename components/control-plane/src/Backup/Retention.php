<?php

declare(strict_types=1);

namespace App\Backup;

use App\Api\ProblemException;

/** The retention rules of a policy, calculated like `restic forget --keep-*`: per period the newest snapshot is kept, for the last N periods that have one. */
final class Retention
{
    public const KEYS = ['hourly' => 0, 'daily' => 7, 'weekly' => 4, 'monthly' => 6, 'yearly' => 0];
    private const MAX = ['hourly' => 168, 'daily' => 400, 'weekly' => 260, 'monthly' => 120, 'yearly' => 30];
    private const BUCKET = ['hourly' => 'Y-m-d H', 'daily' => 'Y-m-d', 'weekly' => 'o-W', 'monthly' => 'Y-m', 'yearly' => 'Y'];

    /**
     * @param array<string, mixed>|null $raw
     *
     * @return array<string, int> all five keys
     */
    public static function parse(?array $raw, string $field = 'retention'): array
    {
        $raw ??= [];
        $unknown = array_diff(array_keys($raw), array_keys(self::KEYS));
        $unknown === [] || throw ProblemException::invalid($field, 'unknown field '.reset($unknown));
        $out = [];
        foreach (self::KEYS as $key => $default) {
            $v = $raw[$key] ?? $default;
            is_int($v) && $v >= 0 && $v <= self::MAX[$key] || throw ProblemException::invalid("{$field}.{$key}", '0-'.self::MAX[$key]);
            $out[$key] = $v;
        }
        array_sum($out) > 0 || throw ProblemException::invalid($field, 'at least one period must keep a backup');

        return $out;
    }

    /** True if `$new` keeps fewer backups than `$old` in any period (destructive for existing backups) */
    public static function reduces(array $old, array $new): bool
    {
        foreach (self::KEYS as $key => $_) {
            if (($new[$key] ?? 0) < ($old[$key] ?? 0)) {
                return true;
            }
        }

        return false;
    }

    /** About how far back the retention reaches, in days */
    public static function horizonDays(array $r): int
    {
        return (int) max(
            ceil(($r['hourly'] ?? 0) / 24),
            $r['daily'] ?? 0,
            ($r['weekly'] ?? 0) * 7,
            ($r['monthly'] ?? 0) * 31,
            ($r['yearly'] ?? 0) * 366,
        );
    }

    /**
     * @param list<\DateTimeImmutable> $times snapshot times
     * @param array<string, int>       $retention
     *
     * @return array{keep: int, remove: int, oldestKept: ?\DateTimeImmutable, removeBefore: ?\DateTimeImmutable}
     */
    public static function preview(array $times, array $retention): array
    {
        usort($times, static fn (\DateTimeImmutable $a, \DateTimeImmutable $b) => $b <=> $a);
        $kept = [];
        foreach (self::BUCKET as $unit => $format) {
            $left = $retention[$unit] ?? 0;
            $last = null;
            foreach ($times as $i => $time) {
                if ($left <= 0) {
                    break;
                }
                $bucket = $time->format($format);
                if ($bucket !== $last) {
                    $kept[$i] = true;
                    $last = $bucket;
                    --$left;
                }
            }
        }
        $oldestKept = null;
        $removed = [];
        foreach ($times as $i => $time) {
            isset($kept[$i]) ? $oldestKept = $time : $removed[] = $time;
        }

        return ['keep' => count($kept), 'remove' => count($removed), 'oldestKept' => $oldestKept, 'removeBefore' => $removed === [] ? null : $removed[0]];
    }
}
