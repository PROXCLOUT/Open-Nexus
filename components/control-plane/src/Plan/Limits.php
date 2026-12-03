<?php

declare(strict_types=1);

namespace App\Plan;

use App\Api\ProblemException;

/** The limits of a service plan and the per-subscription overrides (contracts/openapi.yaml `Limits`, `LimitOverrides`). */
final class Limits
{
    /** key => minimum; `cpu` is a float, everything else an integer */
    public const MIN = [
        'cpu' => 0.1, 'memoryMB' => 128, 'diskGB' => 1, 'maxServices' => 0, 'maxDomains' => 0, 'maxDatabases' => 0, 'backupRetentionDays' => 1,
        'maxProjects' => 1, 'maxEnvironmentsPerProject' => 1, 'buildCpu' => 0.1, 'buildMemoryMB' => 256, 'buildDiskGB' => 1, 'buildTimeoutMinutes' => 1,
    ];
    /** Limits that older plans do not carry: key => default (kept optional so existing plans stay valid, ADR-0019) */
    public const OPTIONAL = ['maxTemporaryAddresses' => 5, 'maxCronJobs' => 10, 'maxPublicPorts' => 0];
    /** Limits with a floating point value */
    private const FLOAT = ['cpu', 'buildCpu'];

    /**
     * @param array<string, mixed> $raw
     *
     * @return array<string, int|float> all keys, validated
     */
    public static function parse(array $raw, string $field = 'limits'): array
    {
        $limits = [];
        foreach (self::MIN as $key => $min) {
            $limits[$key] = self::number($raw[$key] ?? null, $key, $min, "{$field}.{$key}");
        }
        foreach (self::OPTIONAL as $key => $default) {
            $limits[$key] = ($raw[$key] ?? null) === null ? $default : self::number($raw[$key], $key, 0, "{$field}.{$key}");
        }

        return $limits;
    }

    /**
     * @param array<string, mixed> $raw
     *
     * @return array<string, int|float|null> only the keys that are set; null/missing = follow the plan
     */
    public static function parseOverrides(array $raw): array
    {
        $overrides = [];
        foreach ($raw as $key => $value) {
            isset(self::MIN[$key]) || isset(self::OPTIONAL[$key]) || throw ProblemException::invalid("overrides.{$key}", 'unknown limit');
            if ($value !== null) {
                $overrides[$key] = self::number($value, $key, self::MIN[$key] ?? 0, "overrides.{$key}");
            }
        }

        return $overrides;
    }

    /**
     * @param array<string, int|float>      $plan
     * @param array<string, int|float|null> $overrides
     *
     * @return array<string, int|float>
     */
    public static function effective(array $plan, array $overrides): array
    {
        return array_merge(self::OPTIONAL, $plan, array_filter($overrides, static fn ($v) => $v !== null));
    }

    /**
     * Narrows the ceiling by the overrides of a lower level: no value may exceed the ceiling.
     *
     * @param array<string, int|float>      $ceiling
     * @param array<string, int|float|null> $overrides
     *
     * @return array<string, int|float>
     *
     * @throws ProblemException 409 limit.exceeds_ceiling
     */
    public static function narrow(array $ceiling, array $overrides): array
    {
        foreach ($overrides as $key => $value) {
            if ($value !== null && $value > ($ceiling[$key] ?? self::OPTIONAL[$key] ?? PHP_INT_MAX)) {
                throw ProblemException::conflict('limit.exceeds_ceiling', ['limit' => $key]);
            }
        }

        return self::effective($ceiling, $overrides);
    }

    /** @param array<string, int|float> $limits @return array{cpu: float, memoryMB: int, diskGB: int} */
    public static function cell(array $limits): array
    {
        return ['cpu' => (float) $limits['cpu'], 'memoryMB' => (int) $limits['memoryMB'], 'diskGB' => (int) $limits['diskGB']];
    }

    private static function number(mixed $value, string $key, int|float $min, string $field): int|float
    {
        $float = in_array($key, self::FLOAT, true);
        $ok = $float ? is_int($value) || is_float($value) : is_int($value);
        if (!$ok || $value < $min || $key === 'buildTimeoutMinutes' && $value > 240) {
            throw ProblemException::invalid($field, ($float ? 'number' : 'integer').' >= '.$min);
        }

        return $float ? (float) $value : $value;
    }
}
