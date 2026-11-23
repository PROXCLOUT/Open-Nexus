<?php

declare(strict_types=1);

namespace App\Notification;

/** Daily quiet window in a time zone; may span midnight (22:00 to 07:00). */
final class QuietHours
{
    /**
     * @param array{start: string, end: string, timezone: string}|null $window
     *
     * @return \DateTimeImmutable|null when the window ends if $now lies inside it, otherwise null
     */
    public static function endsAt(?array $window, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        if ($window === null || $window['start'] === $window['end']) {
            return null;
        }
        $local = $now->setTimezone(new \DateTimeZone($window['timezone']));
        $at = static fn (string $time, int $dayOffset): \DateTimeImmutable => $local
            ->modify(sprintf('%+d day', $dayOffset))
            ->setTime((int) substr($time, 0, 2), (int) substr($time, 3, 2));

        $start = $at($window['start'], 0);
        $end = $at($window['end'], 0);
        if ($window['start'] < $window['end']) {
            return $local >= $start && $local < $end ? $end : null;
        }
        // Spans midnight: late evening belongs to tomorrow's end, early morning to today's
        if ($local >= $start) {
            return $at($window['end'], 1);
        }

        return $local < $end ? $end : null;
    }
}
