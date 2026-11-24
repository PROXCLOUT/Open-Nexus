<?php

declare(strict_types=1);

namespace App\Capacity;

use App\System\Settings;

/**
 * Settings section `capacity` (contracts/capacity.md "Einstellungen"): overcommit, warning threshold, system reserve overrides and the
 * thresholds per resource. Reading only; the section is written through `/system/settings/capacity` (`SettingsEngine`, same storage key).
 */
final readonly class CapacitySettings
{
    private const KEY = 'settings.capacity';
    public const CRITICAL_PCT = 95;
    private const DEFAULTS = [
        'overcommit' => ['cpu' => 4, 'memory' => 1, 'disk' => 1],
        'warnAtPct' => 80,
        'systemReserved' => ['cpu' => null, 'memory' => null, 'disk' => null],
    ];

    public function __construct(private Settings $settings)
    {
    }

    /** @return array{version: int, overcommit: array<string, int|float>, warnAtPct: int, systemReserved: array<string, int|float|null>} */
    public function get(): array
    {
        $stored = $this->stored();

        return [
            'version' => (int) ($stored['version'] ?? 0),
            'overcommit' => array_replace(self::DEFAULTS['overcommit'], array_filter($stored['overcommit'] ?? [], static fn ($v) => $v !== null)),
            'warnAtPct' => (int) ($stored['warnAtPct'] ?? self::DEFAULTS['warnAtPct']),
            'systemReserved' => array_replace(self::DEFAULTS['systemReserved'], $stored['systemReserved'] ?? []),
        ];
    }

    public function warnAtPct(): int
    {
        return $this->get()['warnAtPct'];
    }

    /**
     * Warning and critical threshold (percent of the limit) of a resource; unset ones fall back to `warnAtPct` and 95 %.
     *
     * @return array{int, int} [warn, critical]
     */
    public function thresholds(string $resource): array
    {
        $own = $this->stored()['thresholds'][$resource] ?? [];
        $warn = (int) ($own['warnAtPct'] ?? $this->warnAtPct());
        $critical = (int) ($own['criticalAtPct'] ?? self::CRITICAL_PCT);

        return [$warn, max($critical, $warn + 1)];
    }

    /** @return array<string, mixed> */
    private function stored(): array
    {
        try {
            return $this->settings->getJson(self::KEY) ?? [];
        } catch (\JsonException) {
            return [];
        }
    }
}
