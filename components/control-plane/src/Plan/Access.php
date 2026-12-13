<?php

declare(strict_types=1);

namespace App\Plan;

use App\Api\ProblemException;

/** Access switches of a plan and the per-subscription overrides (contracts/openapi.yaml `AccessSwitches`, `AccessOverrides`). */
final class Access
{
    /** The switches; every one defaults to on so that existing plans keep working, except the ones in OFF_BY_DEFAULT. */
    public const KEYS = ['ssh', 'files', 'terminal', 'cron', 'externalDatabase', 'externalDatabaseAny', 'privateGit'];

    /**
     * Default OFF (ADR-0024): databases are reachable from their own cell only; an operator opens `externalDatabase` for a plan or a
     * subscription, and `externalDatabaseAny` additionally permits "every address" (0.0.0.0/0) as source. `privateGit` (ADR-0031) lets a customer
     * deploy from a private GitHub repository with a deploy key; it works only while the admin setting `security.privateGit.enabled` is on as well.
     */
    public const OFF_BY_DEFAULT = ['externalDatabase', 'externalDatabaseAny', 'privateGit'];

    /**
     * @param array<string, mixed>|null $raw
     *
     * @return array<string, bool> all keys
     */
    public static function parse(?array $raw, string $field = 'access'): array
    {
        $access = [];
        foreach (self::KEYS as $key) {
            $value = $raw[$key] ?? !in_array($key, self::OFF_BY_DEFAULT, true);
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
        $defaults = [];
        foreach (self::KEYS as $key) {
            $defaults[$key] = !in_array($key, self::OFF_BY_DEFAULT, true);
        }

        return array_merge($defaults, $plan ?? [], $overrides ?? []);
    }
}
