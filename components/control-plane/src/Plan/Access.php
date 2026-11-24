<?php

declare(strict_types=1);

namespace App\Plan;

use App\Api\ProblemException;

/** Access switches of a plan and the per-subscription overrides (contracts/openapi.yaml `AccessSwitches`, `AccessOverrides`). */
final class Access
{
    /** The switches; every one defaults to on so that existing plans keep working. */
    public const KEYS = ['ssh', 'files', 'terminal', 'cron'];

    /**
     * @param array<string, mixed>|null $raw
     *
     * @return array<string, bool> all keys
     */
    public static function parse(?array $raw, string $field = 'access'): array
    {
        $access = [];
        foreach (self::KEYS as $key) {
            $value = $raw[$key] ?? true;
            is_bool($value) || throw ProblemException::invalid("{$field}.{$key}", 'boolean');
            $access[$key] = $value;
        }
        foreach (array_keys($raw ?? []) as $key) {
            in_array($key, self::KEYS, true) || throw ProblemException::invalid("{$field}.{$key}", 'unknown switch');
        }

        return $access;
    }

    /**
     * @param array<string, mixed> $raw
     *
     * @return array<string, bool> only the switches that are set; null/missing = follow the plan
     */
    public static function parseOverrides(array $raw): array
    {
        $overrides = [];
        foreach ($raw as $key => $value) {
            in_array($key, self::KEYS, true) || throw ProblemException::invalid("overrides.{$key}", 'unknown switch');
            if ($value !== null) {
                is_bool($value) || throw ProblemException::invalid("overrides.{$key}", 'boolean or null');
                $overrides[$key] = $value;
            }
        }

        return $overrides;
    }

    /**
     * @param array<string, bool>|null $plan
     * @param array<string, bool>|null $overrides
     *
     * @return array<string, bool>
     */
    public static function effective(?array $plan, ?array $overrides): array
    {
        return array_merge(array_fill_keys(self::KEYS, true), $plan ?? [], $overrides ?? []);
    }
}
