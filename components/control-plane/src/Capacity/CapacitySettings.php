<?php

declare(strict_types=1);

namespace App\Capacity;

use App\Api\ProblemException;
use App\System\Settings;

/** Settings section `capacity` (contracts/capacity.md "Einstellungen"): overcommit, warning threshold, system reserve overrides. */
final readonly class CapacitySettings
{
    private const KEY = 'settings.capacity';
    private const DEFAULTS = ['overcommit' => ['cpu' => 4, 'memory' => 1, 'disk' => 1], 'warnAtPct' => 80, 'systemReserved' => ['cpu' => null, 'memory' => null, 'disk' => null]];
    /** field => [min, max] */
    private const RANGES = ['overcommit.cpu' => [1, 16], 'overcommit.memory' => [1, 4], 'overcommit.disk' => [1, 4], 'warnAtPct' => [50, 99]];

    public function __construct(private Settings $settings)
    {
    }

    /** @return array{version: int, overcommit: array<string, int|float>, warnAtPct: int, systemReserved: array<string, int|float|null>} */
    public function get(): array
    {
        $stored = $this->settings->getJson(self::KEY) ?? [];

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
     * JSON merge patch (`null` = default).
     *
     * @param array<string, mixed> $changes
     *
     * @return array{version: int, overcommit: array<string, int|float>, warnAtPct: int, systemReserved: array<string, int|float|null>}
     *
     * @throws ProblemException 409 settings.version_conflict, 422 settings.invalid
     */
    public function patch(int $version, array $changes): array
    {
        $current = $this->get();
        $version === $current['version'] || throw ProblemException::conflict('settings.version_conflict');
        $stored = $this->settings->getJson(self::KEY) ?? [];
        foreach ($changes as $field => $value) {
            switch ($field) {
                case 'version':
                    break; // read-only, ignored
                case 'warnAtPct':
                    $stored['warnAtPct'] = $value === null ? null : $this->number($value, 'warnAtPct', true);
                    break;
                case 'overcommit':
                case 'systemReserved':
                    is_array($value) || throw $this->invalid($field, 'object');
                    foreach ($value as $resource => $v) {
                        in_array($resource, ['cpu', 'memory', 'disk'], true) || throw $this->invalid("{$field}.{$resource}", 'unknown');
                        $path = "{$field}.{$resource}";
                        $stored[$field][$resource] = $v === null ? null : ($field === 'overcommit' ? $this->number($v, $path, false) : $this->reserve($v, $resource, $path));
                    }
                    break;
                default:
                    throw $this->invalid((string) $field, 'unknown');
            }
        }
        $stored['version'] = $current['version'] + 1;
        $this->settings->setJson(self::KEY, $stored);

        return $this->get();
    }

    /** @return int|float */
    private function number(mixed $value, string $path, bool $integer): int|float
    {
        is_int($value) || is_float($value) && !$integer || throw $this->invalid($path, 'number');
        [$min, $max] = self::RANGES[$path];
        $value >= $min && $value <= $max || throw $this->invalid($path, "range {$min}..{$max}");

        return $value;
    }

    private function reserve(mixed $value, string $resource, string $path): int|float
    {
        (is_int($value) || is_float($value) && $resource === 'cpu') && $value >= 0 || throw $this->invalid($path, 'number >= 0');

        return $value;
    }

    private function invalid(string $field, string $reason): ProblemException
    {
        return new ProblemException(422, 'settings.invalid', ['field' => $field, 'reason' => $reason]);
    }
}
