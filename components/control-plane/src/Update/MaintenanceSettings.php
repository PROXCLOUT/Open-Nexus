<?php

declare(strict_types=1);

namespace App\Update;

use App\Api\ProblemException;
use App\System\Settings;

/** Operator settings: the maintenance window and whether security updates are applied automatically. */
final readonly class MaintenanceSettings
{
    private const KEY = 'maintenance.settings';

    public function __construct(private Settings $settings)
    {
    }

    /** @return array{window: array{weekday: int|null, start: string, durationMinutes: int, timezone: string}, autoApplySecurity: bool} */
    public function get(): array
    {
        $stored = $this->settings->getJson(self::KEY) ?? [];

        return [
            'window' => [
                'weekday' => $stored['window']['weekday'] ?? null,
                'start' => $stored['window']['start'] ?? '03:00',
                'durationMinutes' => $stored['window']['durationMinutes'] ?? 60,
                'timezone' => $stored['window']['timezone'] ?? 'UTC',
            ],
            'autoApplySecurity' => $stored['autoApplySecurity'] ?? true,
        ];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{window: array{weekday: int|null, start: string, durationMinutes: int, timezone: string}, autoApplySecurity: bool}
     */
    public function save(array $input): array
    {
        $window = $input['window'] ?? null;
        if (!is_array($window)) {
            throw ProblemException::invalid('window', 'object');
        }
        $weekday = $window['weekday'] ?? null;
        if ($weekday !== null && (!is_int($weekday) || $weekday < 1 || $weekday > 7)) {
            throw ProblemException::invalid('window.weekday', '1-7 or null');
        }
        if (!is_string($window['start'] ?? null) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $window['start'])) {
            throw ProblemException::invalid('window.start', 'HH:MM');
        }
        $minutes = $window['durationMinutes'] ?? null;
        if (!is_int($minutes) || $minutes < 15 || $minutes > 1440) {
            throw ProblemException::invalid('window.durationMinutes', '15-1440');
        }
        if (!is_string($window['timezone'] ?? null) || !in_array($window['timezone'], \DateTimeZone::listIdentifiers(), true)) {
            throw ProblemException::invalid('window.timezone', 'IANA timezone');
        }
        if (!is_bool($input['autoApplySecurity'] ?? null)) {
            throw ProblemException::invalid('autoApplySecurity', 'boolean');
        }

        $clean = [
            'window' => ['weekday' => $weekday, 'start' => $window['start'], 'durationMinutes' => $minutes, 'timezone' => $window['timezone']],
            'autoApplySecurity' => $input['autoApplySecurity'],
        ];
        $this->settings->setJson(self::KEY, $clean);

        return $clean;
    }
}
