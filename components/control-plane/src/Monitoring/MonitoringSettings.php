<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\System\Settings;

/**
 * The `monitoring` settings section (`SettingsMonitoring` of the contract), stored as one JSON value (`monitoring`). The section endpoint of
 * `/system/settings/monitoring` belongs to the settings module; until it writes the value, the defaults apply.
 * Deviation from the contract schema: the default of `resultRetentionDays` is 30 (the contract says 90).
 */
final readonly class MonitoringSettings
{
    public const DEFAULTS = [
        'minIntervalSeconds' => 60,
        'maxMonitorsPerSubscription' => 50,
        'autoMonitorDomains' => true,
        'requireExternalLocation' => true,
        'resultRetentionDays' => 30,
        'defaultFailuresBeforeDown' => 2,
        'tlsWarnDays' => 14,
    ];

    public function __construct(private Settings $settings)
    {
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        try {
            $stored = $this->settings->getJson('monitoring') ?? [];
        } catch (\JsonException) {
            $stored = [];
        }

        return array_intersect_key($stored, self::DEFAULTS) + self::DEFAULTS;
    }

    public function int(string $name): int
    {
        return (int) $this->all()[$name];
    }

    public function bool(string $name): bool
    {
        return (bool) $this->all()[$name];
    }
}
