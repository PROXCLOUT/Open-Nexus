<?php

declare(strict_types=1);

namespace App\Stack;

/**
 * Reads the normalised Compose model that `stack.inspect` returns (`compose`, the JSON of nexusd's `compose.Stack`): service names, volumes,
 * the ports a service listens on and the variables the file needs. Pure functions; nexusd decides, this is display and pre-checks.
 */
final class StackModel
{
    /** @return list<array<string, mixed>> */
    public static function services(?array $compose): array
    {
        return array_values(array_filter($compose['services'] ?? [], 'is_array'));
    }

    /** @return list<string> */
    public static function serviceNames(?array $compose): array
    {
        return array_map(static fn (array $s): string => (string) $s['name'], self::services($compose));
    }

    /** @return array<string, array{sizeGB: int, sizeSet: bool, usedBy: string}> */
    public static function volumes(?array $compose): array
    {
        $out = [];
        foreach ($compose['volumes'] ?? [] as $v) {
            is_array($v) && isset($v['name']) && $out[(string) $v['name']] = ['sizeGB' => (int) ($v['sizeGB'] ?? 5), 'sizeSet' => (bool) ($v['sizeSet'] ?? false), 'usedBy' => (string) ($v['usedBy'] ?? '')];
        }

        return $out;
    }

    /**
     * The ports a service declares, for the choice of the routed port: `x-opennexus` web port first, then `ports`, then `expose` (tcp only, a range gives its first port).
     *
     * @param array<string, mixed> $service
     *
     * @return list<int>
     */
    public static function ports(array $service): array
    {
        $ports = [];
        isset($service['webPort']) && (int) $service['webPort'] > 0 && $ports[] = (int) $service['webPort'];
        foreach ([...($service['ports'] ?? []), ...($service['expose'] ?? [])] as $p) {
            is_array($p) && ($p['proto'] ?? 'tcp') === 'tcp' && isset($p['containerFrom']) && $ports[] = (int) $p['containerFrom'];
        }

        return array_values(array_unique(array_filter($ports)));
    }

    /**
     * The variables the file needs: `${NAME}` without a default in an `environment` value. Nothing else is mandatory (a list entry `- NAME` passes
     * the variable when there is one). nexusd refuses the deploy when one of these is missing (`stack.variables_missing`).
     *
     * @return list<array{service: string, name: string}>
     */
    public static function required(?array $compose): array
    {
        $out = [];
        foreach (self::services($compose) as $service) {
            foreach ($service['environment'] ?? [] as $env) {
                if (!is_array($env) || ($env['ref'] ?? false) === true) {
                    continue;
                }
                preg_match_all('/\$\{([A-Za-z_][A-Za-z0-9_]*)(:-[^}]*)?\}/', (string) ($env['value'] ?? ''), $m, PREG_SET_ORDER);
                foreach ($m as $hit) {
                    isset($hit[2]) || $out[$service['name'].'.'.$hit[1]] = ['service' => (string) $service['name'], 'name' => $hit[1]];
                }
            }
        }
        ksort($out);

        return array_values($out);
    }

    /** Names a service takes from the store when present (`- NAME`) or all variable sets (`env_file`): display only */
    public static function optionalNames(?array $compose, string $service): array
    {
        foreach (self::services($compose) as $s) {
            if ($s['name'] === $service) {
                return array_values(array_unique(array_map(static fn (array $e): string => (string) $e['name'], array_filter($s['environment'] ?? [], static fn ($e) => is_array($e) && ($e['ref'] ?? false) === true))));
            }
        }

        return [];
    }

    /**
     * What the operator decides, with defaults for what is new: 1 CPU, the file's memory limit (or 512 MB), 5 GB root, the volume sizes of the file,
     * and the route when the file names exactly one web port (`x-opennexus`). Existing decisions are never overwritten; services and volumes that
     * are gone from the file are dropped.
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    public static function withDefaults(array $config, ?array $compose): array
    {
        if ($compose === null) {
            return $config;
        }
        $services = [];
        $web = [];
        foreach (self::services($compose) as $s) {
            $name = (string) $s['name'];
            $memory = (int) ($s['memoryBytes'] ?? 0) > 0 ? max(64, (int) ceil((int) $s['memoryBytes'] / 1048576)) : 512;
            $services[$name] = ($config['services'][$name] ?? []) + ['cpu' => 1, 'memoryMB' => $memory, 'diskGB' => 5];
            (int) ($s['webPort'] ?? 0) > 0 && $web[] = ['service' => $name, 'port' => (int) $s['webPort']];
        }
        $volumes = [];
        foreach (self::volumes($compose) as $name => $v) {
            $volumes[$name] = ($config['volumes'][$name] ?? []) + ['sizeGB' => $v['sizeGB']];
        }
        $config['services'] = $services;
        $config['volumes'] = $volumes;
        $route = $config['route'] ?? null;
        if (is_array($route) && !isset($services[(string) ($route['service'] ?? '')])) {
            $route = null;
        }
        $config['route'] = $route ?? (count($web) === 1 ? $web[0] : null);

        return $config;
    }

    /** The image digests per service as nexusd resolved them: service => digest. @return array<string, string> */
    public static function digests(?array $inspected): array
    {
        $out = [];
        foreach ($inspected['images'] ?? [] as $image) {
            is_array($image) && isset($image['service'], $image['digest']) && $out[(string) $image['service']] = (string) $image['digest'];
        }

        return $out;
    }
}
