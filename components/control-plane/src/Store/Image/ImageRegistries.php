<?php

declare(strict_types=1);

namespace App\Store\Image;

use App\Api\ProblemException;
use App\System\Settings;

/**
 * The registry allowlist for image services (ADR-0028, `GET|PUT /system/store/sources/registries`): host names only, no credentials, no ports,
 * https only (the scheme is implied). **The allowlist is not a trust control** (any public registry hosts any image): trust comes from curation and
 * the pinned digest. nexusd checks the allowlist again on `image.resolve` and on every pull.
 */
final readonly class ImageRegistries
{
    public const SETTING = 'store.image.registries';
    public const DEFAULTS = ['docker.io', 'ghcr.io', 'registry.gitlab.com', 'quay.io'];
    private const MAX = 50;

    public function __construct(private Settings $settings)
    {
    }

    /** @return list<array{host: string, allowed: bool}> */
    public function all(): array
    {
        $stored = $this->settings->getJson(self::SETTING);
        if ($stored === null) {
            return array_map(static fn (string $host) => ['host' => $host, 'allowed' => true], self::DEFAULTS);
        }

        return array_values(array_map(static fn (array $r) => ['host' => (string) $r['host'], 'allowed' => $r['allowed'] === true], $stored));
    }

    public function allows(string $host): bool
    {
        $host = strtolower($host);
        foreach ($this->all() as $registry) {
            if ($registry['host'] === $host) {
                return $registry['allowed'];
            }
        }

        return false;
    }

    /**
     * Replaces the whole list. Refuses everything that is not a plain public host name.
     *
     * @param list<mixed> $list
     *
     * @return list<array{host: string, allowed: bool}>
     *
     * @throws ProblemException 422 validation.failed
     */
    public function replace(array $list): array
    {
        count($list) <= self::MAX || throw ProblemException::invalid('registries', 'at most '.self::MAX.' entries');
        $out = [];
        $seen = [];
        foreach ($list as $i => $entry) {
            is_array($entry) && is_string($entry['host'] ?? null) && is_bool($entry['allowed'] ?? null) || throw ProblemException::invalid("registries.{$i}", 'host and allowed');
            $host = strtolower($entry['host']);
            self::validHost($host) || throw ProblemException::invalid("registries.{$i}.host", 'host name without scheme, path, port or credentials');
            isset($seen[$host]) && throw ProblemException::invalid("registries.{$i}.host", 'unique');
            $seen[$host] = true;
            $out[] = ['host' => $host, 'allowed' => $entry['allowed']];
        }
        $this->settings->setJson(self::SETTING, $out);

        return $out;
    }

    /** A DNS name with at least one dot; no IP address, no internal suffix (the same rule as for template egress). */
    public static function validHost(string $host): bool
    {
        return strlen($host) <= 253
            && preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/', $host) === 1
            && filter_var($host, FILTER_VALIDATE_IP) === false
            && preg_match('/\.(local|localhost|internal|lan|home|corp)$/', $host) !== 1;
    }

    /**
     * The registry host of an image name: the first path component when it looks like a host (dot, port or `localhost`), else `docker.io`.
     * A name that carries a port or credentials yields a host that is never valid (refused by {@see self::validHost()}).
     */
    public static function hostOf(string $name): string
    {
        $first = explode('/', $name, 2)[0];

        return str_contains($name, '/') && (str_contains($first, '.') || str_contains($first, ':') || $first === 'localhost') ? strtolower($first) : 'docker.io';
    }
}
