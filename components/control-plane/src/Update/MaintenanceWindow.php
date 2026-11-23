<?php

declare(strict_types=1);

namespace App\Update;

/** Recurring maintenance window: daily or on one ISO weekday (1 = Monday), in a time zone. */
final class MaintenanceWindow
{
    /**
     * Start of the window that contains $now, otherwise of the next one.
     *
     * @param array{weekday: int|null, start: string, durationMinutes: int, timezone: string} $window
     *
     * @return array{start: \DateTimeImmutable, end: \DateTimeImmutable, inside: bool}
     */
    public static function nextOrCurrent(array $window, \DateTimeImmutable $now): array
    {
        $local = $now->setTimezone(new \DateTimeZone($window['timezone']));
        // From yesterday (a window may span midnight) to a week ahead, so a weekly window is always found
        for ($offset = -1; $offset <= 8; ++$offset) {
            $start = $local->modify(sprintf('%+d day', $offset))->setTime((int) substr($window['start'], 0, 2), (int) substr($window['start'], 3, 2));
            if ($window['weekday'] !== null && (int) $start->format('N') !== $window['weekday']) {
                continue;
            }
            $end = $start->modify("+{$window['durationMinutes']} minutes");
            if ($end > $now) {
                return ['start' => $start, 'end' => $end, 'inside' => $start <= $now];
            }
        }

        throw new \LogicException('No maintenance window found'); // unreachable: validated weekday exists within 8 days
    }

    /** @param array{weekday: int|null, start: string, durationMinutes: int, timezone: string} $window */
    public static function contains(array $window, \DateTimeImmutable $now): bool
    {
        return self::nextOrCurrent($window, $now)['inside'];
    }
}
