<?php

declare(strict_types=1);

namespace App\Hosting\Cron;

use App\Api\ProblemException;

/**
 * Five-field cron schedule (minute hour day-of-month month day-of-week; numbers, lists, ranges, steps, no names, no `@` macros).
 * Same rules as nexusd's `cron.set`: at least 5 minutes between two starts.
 */
final readonly class CronSchedule
{
    public const MIN_INTERVAL_MINUTES = 5;
    private const RANGES = [[0, 59], [0, 23], [1, 31], [1, 12], [0, 7]];

    /** @param list<array<int, true>> $fields value sets of the five fields */
    private function __construct(private array $fields, private bool $dayOfMonthRestricted, private bool $dayOfWeekRestricted)
    {
    }

    /** @throws ProblemException 422 cron.schedule_invalid | cron.interval_too_short */
    public static function parse(string $schedule): self
    {
        $parts = preg_split('/\s+/', trim($schedule)) ?: [];
        count($parts) === 5 && strlen($schedule) <= 200 || throw new ProblemException(422, 'cron.schedule_invalid');
        $fields = [];
        foreach ($parts as $i => $part) {
            $fields[$i] = self::field($part, self::RANGES[$i][0], self::RANGES[$i][1]) ?? throw new ProblemException(422, 'cron.schedule_invalid', ['field' => $i + 1]);
        }
        $minutes = array_keys($fields[0]);
        if (count($minutes) > 1) {
            foreach ($minutes as $i => $minute) {
                $gap = ($minutes[($i + 1) % count($minutes)] - $minute + 60) % 60;
                $gap < self::MIN_INTERVAL_MINUTES && throw new ProblemException(422, 'cron.interval_too_short', ['minutes' => self::MIN_INTERVAL_MINUTES]);
            }
        }
        // Sunday may be 0 or 7
        isset($fields[4][7]) && $fields[4][0] = true;

        return new self($fields, $parts[2] !== '*', $parts[4] !== '*');
    }

    /** @return array<int, true>|null */
    private static function field(string $field, int $lo, int $hi): ?array
    {
        if (preg_match('/^[0-9*\/,-]{1,60}$/', $field) !== 1) {
            return null;
        }
        $set = [];
        foreach (explode(',', $field) as $part) {
            $step = 1;
            if (str_contains($part, '/')) {
                [$part, $stepText] = explode('/', $part, 2);
                if (ctype_digit($stepText) === false || (int) $stepText < 1) {
                    return null;
                }
                $step = (int) $stepText;
            }
            [$from, $to] = [$lo, $hi];
            if ($part === '*') {
                // whole range
            } elseif (str_contains($part, '-')) {
                [$a, $b] = array_pad(explode('-', $part, 2), 2, '');
                if (!ctype_digit($a) || !ctype_digit($b) || (int) $a > (int) $b) {
                    return null;
                }
                [$from, $to] = [(int) $a, (int) $b];
            } else {
                if (!ctype_digit($part)) {
                    return null;
                }
                $from = $to = (int) $part;
                $step !== 1 && $to = $hi;
            }
            if ($from < $lo || $to > $hi) {
                return null;
            }
            for ($v = $from; $v <= $to; $v += $step) {
                $set[$v] = true;
            }
        }
        ksort($set);

        return $set === [] ? null : $set;
    }

    /** Whether the schedule fires in the minute of `$local` (wall clock in the schedule's time zone). */
    public function matches(\DateTimeImmutable $local): bool
    {
        [$minutes, $hours, $days, $months, $weekdays] = $this->fields;
        if (!isset($minutes[(int) $local->format('i')], $hours[(int) $local->format('G')], $months[(int) $local->format('n')])) {
            return false;
        }
        $dayMatch = isset($days[(int) $local->format('j')]);
        $weekdayMatch = isset($weekdays[(int) $local->format('w')]);

        // cron: when both day fields are restricted, either one may match
        return match (true) {
            $this->dayOfMonthRestricted && $this->dayOfWeekRestricted => $dayMatch || $weekdayMatch,
            $this->dayOfWeekRestricted => $weekdayMatch,
            $this->dayOfMonthRestricted => $dayMatch,
            default => true,
        };
    }
}
