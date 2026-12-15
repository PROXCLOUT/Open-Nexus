<?php

declare(strict_types=1);

namespace App\Stack;

use App\Api\Body;
use App\Api\ProblemException;
use App\Entity\Stack;

/**
 * The operator's decisions for a stack (ADR-0030 section 3.3 and 4.3): limits per service, volume sizes, the one routed service with its port,
 * egress hosts and build hosts. Checked against the last inspection when there is one (only services and volumes of the file).
 */
final class StackConfigs
{
    /**
     * Applies a (partial) change to the stored decisions: every top-level key present replaces that part.
     *
     * @param array<string, mixed> $change
     *
     * @return array<string, mixed> the new config
     *
     * @throws ProblemException 422 validation.failed|stack.config_invalid
     */
    public static function apply(Stack $stack, array $change): array
    {
        $config = $stack->getConfig();
        $compose = $stack->getInspected()['compose'] ?? null;
        $known = StackModel::serviceNames($compose);
        $body = Body::of($change);

        if ($body->has('services')) {
            $services = [];
            foreach ($body->object('services') as $name => $s) {
                $name = (string) $name;
                self::known($known, $compose, $name, 'services');
                $o = Body::of(is_array($s) ? $s : throw ProblemException::invalid('services.'.$name, 'object'));
                $services[$name] = ['cpu' => $o->int('cpu', 1, 64), 'memoryMB' => $o->int('memoryMB', 64, 262144), 'diskGB' => $o->optionalInt('diskGB', 1, 16384) ?? 5];
            }
            $config['services'] = $services + array_diff_key($config['services'], $services);
        }
        if ($body->has('volumes')) {
            $volumes = [];
            $names = array_keys(StackModel::volumes($compose));
            foreach ($body->object('volumes') as $name => $v) {
                $name = (string) $name;
                ($compose === null ? preg_match('/^[a-z0-9][a-z0-9_-]{0,62}$/', $name) === 1 : in_array($name, $names, true)) || throw new ProblemException(422, 'stack.config_invalid', ['field' => 'volumes.'.$name]);
                $volumes[$name] = ['sizeGB' => Body::of(is_array($v) ? $v : throw ProblemException::invalid('volumes.'.$name, 'object'))->int('sizeGB', 1, 4096)];
            }
            $config['volumes'] = $volumes + array_diff_key($config['volumes'], $volumes);
        }
        if ($body->has('route')) {
            $route = $body->optionalObject('route');
            if ($route === null) {
                $config['route'] = null;
            } else {
                $r = Body::of($route);
                $service = $r->string('service', 1, 31);
                self::known($known, $compose, $service, 'route.service');
                $config['route'] = ['service' => $service, 'port' => $r->int('port', 1, 65535)];
            }
        }
        if ($body->has('egress')) {
            $config['egress'] = self::egress($body->optionalList('egress', 0, 100) ?? throw ProblemException::invalid('egress', 'list'));
        }
        if ($body->has('buildHosts')) {
            $config['buildHosts'] = self::hosts($body->optionalList('buildHosts', 0, 16) ?? throw ProblemException::invalid('buildHosts', 'list'));
        }

        return $config;
    }

    /** `host:port` entries (exact names or addresses, no wildcards, never port 25) @param list<mixed> $entries @return list<string> */
    public static function egress(array $entries): array
    {
        $out = [];
        foreach ($entries as $entry) {
            $entry = is_string($entry) ? mb_strtolower(trim($entry)) : '';
            if (preg_match('/^([a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?):([0-9]{1,5})$/', $entry, $m) !== 1 || (int) $m[3] < 1 || (int) $m[3] > 65535) {
                throw new ProblemException(422, 'stack.config_invalid', ['field' => 'egress', 'entry' => mb_substr($entry, 0, 80)]);
            }
            (int) $m[3] === 25 && throw new ProblemException(422, 'egress.port25_forbidden');
            $out[$entry] = $entry;
        }

        return array_values($out);
    }

    /** @param list<mixed> $entries @return list<string> */
    private static function hosts(array $entries): array
    {
        $out = [];
        foreach ($entries as $entry) {
            $entry = is_string($entry) ? mb_strtolower(trim($entry)) : '';
            preg_match('/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/', $entry) === 1 || throw new ProblemException(422, 'stack.config_invalid', ['field' => 'buildHosts', 'entry' => mb_substr($entry, 0, 80)]);
            $out[$entry] = $entry;
        }

        return array_values($out);
    }

    /** @param list<string> $known */
    private static function known(array $known, ?array $compose, string $name, string $field): void
    {
        (preg_match('/^[a-z][a-z0-9-]{0,30}$/', $name) === 1 && ($compose === null || in_array($name, $known, true))) || throw new ProblemException(422, 'stack.config_invalid', ['field' => $field, 'entry' => mb_substr($name, 0, 40)]);
    }
}
