<?php

declare(strict_types=1);

namespace App\Backup;

use App\Api\ProblemException;

/** A five-field cron expression (minute hour day-of-month month day-of-week) with `*`, lists, ranges and steps; plus the friendly `frequency` form. */
final class Cron
{
    private const RANGES = [[0, 59], [0, 23], [1, 31], [1, 12], [0, 7]];

    /**
     * Builds the cron of a friendly schedule.
     *
     * @param array<string, mixed> $schedule {frequency, at?, weekday?, dayOfMonth?}
     */
    public static function fromFrequency(array $schedule): string
    {
        [$hour, $minute] = self::time((string) ($schedule['at'] ?? '02:00'));

        return match ($schedule['frequency'] ?? null) {
            'hourly' => "{$minute} * * * *",
            'daily' => "{$minute} {$hour} * * *",
            'weekly' => "{$minute} {$hour} * * ".(int) ($schedule['weekday'] ?? 0),
            'monthly' => "{$minute} {$hour} ".(int) ($schedule['dayOfMonth'] ?? 1).' * *',
            default => throw ProblemException::invalid('schedule.frequency', 'one of: hourly, daily, weekly, monthly'),
        };
    }

    /** @return array{int, int} hour, minute */
    private static function time(string $at): array
    {
        preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $at, $m) === 1 || throw ProblemException::invalid('schedule.at', 'HH:MM');

        return [(int) $m[1], (int) $m[2]];
    }

    /** @return list<array<int, true>> allowed values of the five fields */
    public static function parse(string $cron): array
    {
        $parts = preg_split('/\s+/', trim($cron)) ?: [];
        count($parts) === 5 || throw ProblemException::invalid('schedule.cron', 'five fields');
        $fields = [];
        foreach ($parts as $i => $part) {
            [$min, $max] = self::RANGES[$i];
            $allowed = [];
            foreach (explode(',', $part) as $item) {
                preg_match('~^(\*|\d+(?:-\d+)?)(?:/(\d+))?$~', $item, $m) === 1 || throw ProblemException::invalid('schedule.cron', 'invalid field '.($i + 1));
                $step = isset($m[2]) ? (int) $m[2] : 1;
                $step >= 1 || throw ProblemException::invalid('schedule.cron', 'invalid step');
                if ($m[1] === '*') {
                    [$from, $to] = [$min, $max];
                } else {
                    $bounds = array_map('intval', explode('-', $m[1]));
                    [$from, $to] = [$bounds[0], $bounds[1] ?? (isset($m[2]) ? $max : $bounds[0])];
                }
                ($from >= $min && $to <= $max && $from <= $to) || throw ProblemException::invalid('schedule.cron', 'value out of range in field '.($i + 1));
                for ($v = $from; $v <= $to; $v += $step) {
                    $allowed[$i === 4 && $v === 7 ? 0 : $v] = true;
                }
            }
            $fields[] = $allowed;
        }
        // day-of-month and day-of-week: "restricted" decides the Vixie rule (either matches when both are restricted)
        $fields[5] = ['domRestricted' => !str_starts_with($parts[2], '*'), 'dowRestricted' => !str_starts_with($parts[4], '*')];

        return $fields;
    }

    public static function assertValid(string $cron): void
    {
        self::parse($cron);
    }

    /** The first run strictly after `$after` (never more than a year ahead: `null` for impossible dates such as 31 February). */
    public static function next(string $cron, \DateTimeImmutable $after, string $timezone = 'UTC'): ?\DateTimeImmutable
    {
        $f = self::parse($cron);
        $tz = new \DateTimeZone($timezone);
        $t = $after->setTimezone($tz)->setTime((int) $after->setTimezone($tz)->format('G'), (int) $after->setTimezone($tz)->format('i'))->modify('+1 minute');
        $limit = $t->modify('+400 days');
        while ($t < $limit) {
            $dom = isset($f[2][(int) $t->format('j')]);
            $dow = isset($f[4][(int) $t->format('w')]);
            $dayOk = ($f[5]['domRestricted'] && $f[5]['dowRestricted']) ? ($dom || $dow) : ($dom && $dow);
            if (!isset($f[3][(int) $t->format('n')]) || !$dayOk) {
                $t = $t->setTime(0, 0)->modify('+1 day');
                continue;
            }
            for ($h = (int) $t->format('G'); $h < 24; ++$h) {
                if (!isset($f[1][$h])) {
                    continue;
                }
                for ($m = $h === (int) $t->format('G') ? (int) $t->format('i') : 0; $m < 60; ++$m) {
                    if (isset($f[0][$m])) {
                        return $t->setTime($h, $m);
                    }
                }
            }
            $t = $t->setTime(0, 0)->modify('+1 day');
        }

        return null;
    }

    /**
     * @param int $count how many upcoming runs
     *
     * @return list<\DateTimeImmutable>
     */
    public static function upcoming(string $cron, \DateTimeImmutable $after, string $timezone, int $count): array
    {
        $out = [];
        for ($t = $after; count($out) < $count && ($t = self::next($cron, $t, $timezone)) !== null;) {
            $out[] = $t;
        }

        return $out;
    }
}
