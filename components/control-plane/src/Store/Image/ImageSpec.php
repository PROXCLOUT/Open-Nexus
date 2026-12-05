<?php

declare(strict_types=1);

namespace App\Store\Image;

use App\Api\ProblemException;
use App\Hosting\Ports\ServicePorts;
use App\Store\ScriptChecker;

/**
 * Validates the `source` of a store entry of type `image` (`StoreItemSourceImage`, ADR-0028) and turns it into the normalized form that is stored,
 * shown to customers and sent to nexusd as `workload.deploy` (`runtime: image`).
 *
 * Everything is an allowlist: unknown keys are refused (there is no entrypoint or command override, no registry credentials, no host mounts, no devices),
 * the digest is mandatory, the registry must be allowed, volumes need a size and clean paths, env names follow the nexusd rule, egress is exact hosts.
 * "Every layer holds alone": nexusd checks all of this again.
 */
final class ImageSpec
{
    public const KEYS = ['type', 'image', 'ports', 'volumes', 'env', 'resources', 'network', 'tlsInsecureInternal', 'healthCheck', 'runAsNonRoot'];
    public const TRUST = ['official', 'verified', 'community'];
    private const NAME = '/^[a-z0-9]([a-z0-9._-]*[a-z0-9])?(:[0-9]{1,5})?(\/[a-z0-9]([a-z0-9._-]*[a-z0-9])?)*$/';
    private const ENV_NAME = '/^[A-Z_][A-Z0-9_]{0,63}$/';
    private const FORBIDDEN_ENV = ['PATH', 'HOME', 'IFS', 'ENV', 'BASH_ENV', 'SHELL', 'USER', 'LOGNAME', 'PWD', 'OLDPWD', 'SHELLOPTS', 'PS4', 'CDPATH', 'GLOBIGNORE', 'LD_PRELOAD', 'LD_LIBRARY_PATH'];
    private const FORBIDDEN_MOUNT = ['/proc', '/sys', '/dev', '/run'];
    public const MAX_PORTS = 32;
    public const MAX_VOLUMES = 16;
    public const MAX_ENV = 64;
    public const MAX_EGRESS = 64;

    /**
     * @param array<string, mixed> $source
     *
     * @return array<string, mixed> the normalized source
     *
     * @throws ProblemException 422 validation.failed|platform.image_unpinned|image.registry_forbidden|ports.forbidden|container.volume_invalid
     */
    public static function parse(array $source, ImageRegistries $registries): array
    {
        $unknown = array_diff(array_keys($source), self::KEYS);
        $unknown === [] || throw ProblemException::invalid('source.'.reset($unknown), 'known field of an image source (no entrypoint, command, mounts or credentials)');

        $out = ['type' => 'image', 'image' => self::image(is_array($source['image'] ?? null) ? $source['image'] : [], $registries)];
        $ports = self::ports($source['ports'] ?? null);
        $out['ports'] = $ports;
        $out['volumes'] = self::volumes($source['volumes'] ?? []);
        $out['env'] = self::env($source['env'] ?? []);
        $out['resources'] = self::resources(is_array($source['resources'] ?? null) ? $source['resources'] : []);
        $network = is_array($source['network'] ?? null) ? $source['network'] : [];
        array_diff(array_keys($network), ['egress']) === [] || throw ProblemException::invalid('source.network', 'only egress');
        $out['network'] = ['egress' => self::egress($network['egress'] ?? [])];
        $tls = $source['tlsInsecureInternal'] ?? false;
        is_bool($tls) || throw ProblemException::invalid('source.tlsInsecureInternal', 'boolean');
        $tls && count(array_filter($ports, static fn (array $p) => ($p['upstream'] ?? null) === 'https')) === 0
            && throw ProblemException::invalid('source.tlsInsecureInternal', 'only with a panel port whose upstream is https');
        $out['tlsInsecureInternal'] = $tls;
        $out['healthCheck'] = self::healthCheck($source['healthCheck'] ?? null, $ports);
        $nonRoot = $source['runAsNonRoot'] ?? false;
        is_bool($nonRoot) || throw ProblemException::invalid('source.runAsNonRoot', 'boolean');
        $out['runAsNonRoot'] = $nonRoot;

        return $out;
    }

    /** @param array<string, mixed> $image @return array{name: string, digest: string}&array<string, string> */
    private static function image(array $image, ImageRegistries $registries): array
    {
        $unknown = array_diff(array_keys($image), ['name', 'digest', 'tag', 'trust']);
        $unknown === [] || throw ProblemException::invalid('source.image.'.reset($unknown), 'name, digest, tag or trust');
        $name = $image['name'] ?? null;
        is_string($name) && strlen($name) <= 255 && preg_match(self::NAME, $name) === 1 && !str_contains($name, '..')
            || throw ProblemException::invalid('source.image.name', 'image name without tag or digest, lower case');
        $digest = $image['digest'] ?? null;
        ($digest === null || $digest === '') && throw new ProblemException(422, 'platform.image_unpinned');
        is_string($digest) && preg_match('/^sha256:[0-9a-f]{64}$/', $digest) === 1 || throw ProblemException::invalid('source.image.digest', 'sha256:… (64 hex digits)');
        $host = ImageRegistries::hostOf($name);
        ImageRegistries::validHost($host) && $registries->allows($host) || throw new ProblemException(422, 'image.registry_forbidden', ['host' => $host]);
        $out = ['name' => $name, 'digest' => $digest];
        if (isset($image['tag']) && $image['tag'] !== '') {
            is_string($image['tag']) && preg_match('/^[A-Za-z0-9_][A-Za-z0-9._-]{0,127}$/', $image['tag']) === 1 || throw ProblemException::invalid('source.image.tag', 'image tag');
            $out['tag'] = $image['tag'];
        }
        if (isset($image['trust'])) { // what `image.resolve` reported when the operator pinned the digest (display only, never a decision)
            in_array($image['trust'], self::TRUST, true) || throw ProblemException::invalid('source.image.trust', implode(', ', self::TRUST));
            $out['trust'] = $image['trust'];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function ports(mixed $list): array
    {
        is_array($list) && array_is_list($list) && count($list) <= self::MAX_PORTS || throw ProblemException::invalid('source.ports', 'list of up to '.self::MAX_PORTS.' ports');
        $out = [];
        $names = [];
        $upstream = 0;
        $expanded = 0;
        foreach ($list as $i => $port) {
            $f = "source.ports.{$i}";
            is_array($port) || throw ProblemException::invalid($f, 'object');
            $unknown = array_diff(array_keys($port), ['name', 'proto', 'containerPort', 'containerPortFrom', 'containerPortTo', 'public', 'publicPort', 'publicPortFrom', 'publicPortTo', 'upstream']);
            $unknown === [] || throw ProblemException::invalid($f.'.'.reset($unknown), 'known port field');
            $name = $port['name'] ?? null;
            is_string($name) && preg_match('/^[a-z][a-z0-9-]{0,31}$/', $name) === 1 || throw ProblemException::invalid($f.'.name', 'a-z, 0-9, dash (32 characters)');
            isset($names[$name]) && throw ProblemException::invalid($f.'.name', 'unique');
            $names[$name] = true;
            in_array($port['proto'] ?? null, ['tcp', 'udp'], true) || throw ProblemException::invalid($f.'.proto', 'tcp or udp');
            is_bool($port['public'] ?? null) || throw ProblemException::invalid($f.'.public', 'boolean');
            $clean = ['name' => $name, 'proto' => $port['proto'], 'public' => $port['public']];
            [$clean, $count] = self::range($clean, $port, 'containerPort', $f, false);
            if ($port['public']) {
                isset($port['upstream']) && throw ProblemException::invalid($f.'.upstream', 'only for a port that is not public (the panel route)');
                [$clean, $publicCount] = self::range($clean, $port, 'publicPort', $f, true);
                $publicCount === null || $publicCount === $count || throw ProblemException::invalid($f.'.publicPort', 'as many public ports as container ports');
                foreach (self::numbers($clean, 'publicPort') as $number) {
                    ($number < 1024 || ServicePorts::reserved($number)) && throw new ProblemException(422, 'ports.forbidden', ['port' => $number]);
                }
                $expanded += $count;
            } else {
                foreach (['publicPort', 'publicPortFrom', 'publicPortTo'] as $key) {
                    isset($port[$key]) && throw ProblemException::invalid($f.'.'.$key, 'only for a public port');
                }
                if (isset($port['upstream'])) {
                    in_array($port['upstream'], ['http', 'https'], true) && $port['proto'] === 'tcp' && $count === 1 || throw ProblemException::invalid($f.'.upstream', 'http or https on one tcp port');
                    $clean['upstream'] = $port['upstream'];
                    ++$upstream;
                }
            }
            $out[] = $clean;
        }
        $upstream <= 1 || throw ProblemException::invalid('source.ports', 'at most one panel port (upstream)');
        $expanded <= self::MAX_PORTS || throw ProblemException::invalid('source.ports', 'at most '.self::MAX_PORTS.' public ports');

        return $out;
    }

    /**
     * One port number or a range (`<key>` or `<key>From` + `<key>To`), never both.
     *
     * @param array<string, mixed> $clean
     * @param array<string, mixed> $port
     *
     * @return array{array<string, mixed>, int|null} the cleaned port and how many numbers it covers (null: the key is absent)
     */
    private static function range(array $clean, array $port, string $key, string $field, bool $optional): array
    {
        $single = array_key_exists($key, $port);
        $ranged = array_key_exists($key.'From', $port) || array_key_exists($key.'To', $port);
        if (!$single && !$ranged) {
            $optional || throw ProblemException::invalid($field.'.'.$key, 'a port or a range (From and To)');

            return [$clean, null];
        }
        $single && $ranged && throw ProblemException::invalid($field.'.'.$key, 'a port or a range, not both');
        $number = static fn (mixed $v, string $k): int => is_int($v) && $v >= 1 && $v <= 65535 ? $v : throw ProblemException::invalid($field.'.'.$k, '1-65535');
        if ($single) {
            $clean[$key] = $number($port[$key], $key);

            return [$clean, 1];
        }
        $from = $number($port[$key.'From'] ?? null, $key.'From');
        $to = $number($port[$key.'To'] ?? null, $key.'To');
        $from < $to && $to - $from < self::MAX_PORTS || throw ProblemException::invalid($field.'.'.$key.'To', 'greater than From, at most '.self::MAX_PORTS.' ports');
        $clean[$key.'From'] = $from;
        $clean[$key.'To'] = $to;

        return [$clean, $to - $from + 1];
    }

    /** @param array<string, mixed> $port @return list<int> */
    private static function numbers(array $port, string $key): array
    {
        return isset($port[$key]) ? [$port[$key]] : (isset($port[$key.'From']) ? range($port[$key.'From'], $port[$key.'To']) : []);
    }

    /** @return list<array{name: string, path: string, sizeGB: int}> */
    private static function volumes(mixed $list): array
    {
        is_array($list) && array_is_list($list) && count($list) <= self::MAX_VOLUMES || throw ProblemException::invalid('source.volumes', 'list of up to '.self::MAX_VOLUMES.' volumes');
        $out = [];
        $names = [];
        foreach ($list as $i => $volume) {
            $f = "source.volumes.{$i}";
            is_array($volume) && array_diff(array_keys($volume), ['name', 'path', 'sizeGB']) === [] || throw new ProblemException(422, 'container.volume_invalid', ['field' => $f]);
            $name = $volume['name'] ?? null;
            is_string($name) && preg_match('/^[a-z][a-z0-9-]{0,31}$/', $name) === 1 && !isset($names[$name]) || throw new ProblemException(422, 'container.volume_invalid', ['field' => $f.'.name']);
            $names[$name] = true;
            $path = $volume['path'] ?? null;
            is_string($path) && self::mountPath($path) || throw new ProblemException(422, 'container.volume_invalid', ['field' => $f.'.path']);
            // the size is mandatory: it counts against the plan
            is_int($volume['sizeGB'] ?? null) && $volume['sizeGB'] >= 1 && $volume['sizeGB'] <= 4096 || throw new ProblemException(422, 'container.volume_invalid', ['field' => $f.'.sizeGB']);
            $out[] = ['name' => $name, 'path' => $path, 'sizeGB' => $volume['sizeGB']];
        }
        // no duplicate mount point and no overlap (`/a` and `/a/b`)
        foreach ($out as $a => $x) {
            foreach ($out as $b => $y) {
                if ($a < $b && ($x['path'] === $y['path'] || str_starts_with($y['path'], $x['path'].'/') || str_starts_with($x['path'], $y['path'].'/'))) {
                    throw new ProblemException(422, 'container.volume_invalid', ['field' => "source.volumes.{$b}.path"]);
                }
            }
        }

        return $out;
    }

    /** Absolute, normalized (no `//`, `.`, `..`, trailing slash), plain characters, not the root and not below the system directories. */
    public static function mountPath(string $path): bool
    {
        if ($path === '' || strlen($path) > 255 || $path[0] !== '/' || $path === '/' || preg_match('#^[A-Za-z0-9._/-]+$#', $path) !== 1) {
            return false;
        }
        foreach (explode('/', substr($path, 1)) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }
        foreach (self::FORBIDDEN_MOUNT as $dir) {
            if ($path === $dir || str_starts_with($path, $dir.'/')) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, array{input?: string, default?: string}> */
    private static function env(mixed $env): array
    {
        is_array($env) && ($env === [] || !array_is_list($env)) && count($env) <= self::MAX_ENV || throw ProblemException::invalid('source.env', 'object with up to '.self::MAX_ENV.' variables');
        $out = [];
        foreach ($env as $name => $def) {
            $name = (string) $name;
            preg_match(self::ENV_NAME, $name) === 1 && !in_array($name, self::FORBIDDEN_ENV, true) && !str_starts_with($name, 'NEXUS_') && !str_starts_with($name, 'LD_')
                || throw ProblemException::invalid('source.env.'.$name, 'variable name A-Z, 0-9, _ (not a system variable)');
            is_array($def) && array_diff(array_keys($def), ['input', 'default']) === [] && (($def['input'] ?? null) !== null || ($def['default'] ?? null) !== null)
                || throw ProblemException::invalid('source.env.'.$name, 'input and/or default');
            $clean = [];
            if (isset($def['input'])) {
                is_string($def['input']) && preg_match('/^[A-Z][A-Z0-9_]{0,63}$/', $def['input']) === 1 || throw ProblemException::invalid('source.env.'.$name.'.input', 'key of an input of the template');
                $clean['input'] = $def['input'];
            }
            if (array_key_exists('default', $def) && $def['default'] !== null) {
                is_string($def['default']) && self::envValue($def['default']) || throw ProblemException::invalid('source.env.'.$name.'.default', 'text up to 4096 characters without NUL, CR or LF');
                $clean['default'] = $def['default'];
            }
            $out[$name] = $clean;
        }

        return $out;
    }

    /** What nexusd accepts as an environment value: up to 4096 characters, no NUL, CR or LF. */
    public static function envValue(string $value): bool
    {
        return strlen($value) <= 4096 && preg_match('/[\x00\r\n]/', $value) !== 1;
    }

    /** @param array<string, mixed> $r @return array{memoryMB: int, diskGB: int, cpu: float|int} */
    private static function resources(array $r): array
    {
        array_diff(array_keys($r), ['memoryMB', 'diskGB', 'cpu']) === [] || throw ProblemException::invalid('source.resources', 'memoryMB, diskGB, cpu');
        is_int($r['memoryMB'] ?? null) && $r['memoryMB'] >= 64 && $r['memoryMB'] <= 65536 || throw ProblemException::invalid('source.resources.memoryMB', 'integer 64-65536 (a hard limit)');
        is_int($r['diskGB'] ?? null) && $r['diskGB'] >= 1 && $r['diskGB'] <= 4096 || throw ProblemException::invalid('source.resources.diskGB', 'integer 1-4096');
        is_int($r['cpu'] ?? null) || is_float($r['cpu'] ?? null) ? ($r['cpu'] >= 0.1 && $r['cpu'] <= 64 || throw ProblemException::invalid('source.resources.cpu', '0.1-64')) : throw ProblemException::invalid('source.resources.cpu', '0.1-64');

        return ['memoryMB' => $r['memoryMB'], 'diskGB' => $r['diskGB'], 'cpu' => $r['cpu'] + 0];
    }

    /** @return list<string> exact `host:port` entries; no wildcard (they resolve only the apex), no port range, no port 25, no internal target */
    private static function egress(mixed $list): array
    {
        is_array($list) && array_is_list($list) && count($list) <= self::MAX_EGRESS || throw ProblemException::invalid('source.network.egress', 'list of up to '.self::MAX_EGRESS.' host:port entries');
        $out = [];
        foreach ($list as $i => $entry) {
            is_string($entry) && preg_match('/^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?:[0-9]{1,5}$/', $entry) === 1 || throw ProblemException::invalid("source.network.egress.{$i}", 'exact host:port (no wildcard, no range)');
            $problem = ScriptChecker::egressProblem($entry);
            $problem === null || throw new ProblemException(422, 'storeitem.script_invalid', ['phase' => '', 'rule' => $problem, 'entry' => $entry]);
            $out[] = strtolower($entry);
        }
        sort($out);

        return array_values(array_unique($out));
    }

    /**
     * @param list<array<string, mixed>> $ports
     *
     * @return array{path: string}|array{tcp: int}|null
     */
    private static function healthCheck(mixed $check, array $ports): ?array
    {
        if ($check === null) {
            return null;
        }
        is_array($check) && count($check) === 1 || throw ProblemException::invalid('source.healthCheck', 'path or tcp');
        if (isset($check['tcp'])) {
            $declared = array_filter($ports, static fn (array $p) => ($p['containerPort'] ?? null) === $check['tcp'] && $p['proto'] === 'tcp');
            is_int($check['tcp']) && $declared !== [] || throw ProblemException::invalid('source.healthCheck.tcp', 'a declared tcp container port');

            return ['tcp' => $check['tcp']];
        }
        $path = $check['path'] ?? null;
        is_string($path) && strlen($path) <= 255 && $path !== '' && $path[0] === '/' && preg_match('/[\s\x00-\x1f]/', $path) !== 1 || throw ProblemException::invalid('source.healthCheck.path', 'path starting with /');

        return ['path' => $path];
    }

    /** The port the edge routes to (the panel): the one non-public port with an `upstream`. @param array<string, mixed> $source */
    public static function routePort(array $source): ?int
    {
        foreach ($source['ports'] as $port) {
            if (!$port['public'] && isset($port['upstream'])) {
                return $port['containerPort'];
            }
        }

        return null;
    }

    /**
     * What counts against the plan: memory, CPU and disk (rootfs limit plus the sizes of all volumes) of the service.
     *
     * @param array<string, mixed> $source
     *
     * @return array{cpu: float, memoryMB: int, diskGB: int}
     */
    public static function footprint(array $source): array
    {
        return [
            'cpu' => (float) $source['resources']['cpu'], 'memoryMB' => (int) $source['resources']['memoryMB'],
            'diskGB' => (int) $source['resources']['diskGB'] + (int) array_sum(array_column($source['volumes'], 'sizeGB')),
        ];
    }
}
