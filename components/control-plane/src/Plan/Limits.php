<?php

declare(strict_types=1);

namespace App\Plan;

use App\Api\ProblemException;

/** The limits of a service plan and the per-subscription overrides (contracts/openapi.yaml `Limits`, `LimitOverrides`). */
final class Limits
{
    /** key => minimum; `cpu` is a float, everything else an integer */
    public const MIN = ['cpu' => 0.1, 'memoryMB' => 128, 'diskGB' => 1, 'maxServices' => 0, 'maxDomains' => 0, 'maxDatabases' => 0, 'backupRetentionDays' => 1];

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
            isset(self::MIN[$key]) || throw ProblemException::invalid("overrides.{$key}", 'unknown limit');
            if ($value !== null) {
                $overrides[$key] = self::number($value, $key, self::MIN[$key], "overrides.{$key}");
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
        return array_merge($plan, array_filter($overrides, static fn ($v) => $v !== null));
    }

    private static function number(mixed $value, string $key, int|float $min, string $field): int|float
    {
        $ok = $key === 'cpu' ? is_int($value) || is_float($value) : is_int($value);
        if (!$ok || $value < $min) {
            throw ProblemException::invalid($field, ($key === 'cpu' ? 'number' : 'integer').' >= '.$min);
        }

        return $key === 'cpu' ? (float) $value : $value;
    }
}
