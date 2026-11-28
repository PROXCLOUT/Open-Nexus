<?php

declare(strict_types=1);

namespace App\Service;

use App\Api\Body;
use App\Api\ProblemException;
use App\Entity\Wire;

/**
 * Web server settings of a service (`spec.web`): redirects, error pages, access protection (basic auth users, IP lists), response headers,
 * caching of static files and upload size. The edge applies them per route (`route.set` `options`, contracts/nexusd-ops.md); this class
 * validates the input (the same rules as nexusd), keeps the stored form and turns it into the route options.
 *
 * Passwords are write-only: only the bcrypt hash is stored and it never appears in a response.
 */
final class WebSettings
{
    public const PRESETS = ['none', 'security', 'security_hsts'];
    public const CACHE_SECONDS = [0, 3600, 86400, 604800, 2592000];
    public const GROUPS = ['redirect', 'errorPages', 'access', 'headers', 'upload'];
    private const WWW = ['none', 'to_apex', 'to_www'];
    private const FORBIDDEN_HEADERS = ['host', 'content-length', 'transfer-encoding', 'connection', 'upgrade', 'set-cookie', 'content-type', 'content-encoding', 'location', 'www-authenticate', 'authorization', 'retry-after', 'trailer', 'te', 'keep-alive'];
    private const PRESET_HEADERS = [
        'security' => ['X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'SAMEORIGIN', 'Referrer-Policy' => 'strict-origin-when-cross-origin', 'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()'],
        'security_hsts' => ['X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'SAMEORIGIN', 'Referrer-Policy' => 'strict-origin-when-cross-origin', 'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()', 'Strict-Transport-Security' => 'max-age=31536000'],
    ];

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'redirect' => ['www' => 'none', 'https' => false],
            'errorPages' => ['404' => null, '500' => null],
            'access' => ['realm' => '', 'users' => [], 'ipAllow' => [], 'ipDeny' => []],
            'headers' => ['preset' => 'none', 'custom' => []],
            'cacheStaticSeconds' => 0,
            'maxUploadMB' => null,
        ];
    }

    /** What is stored, completed with the defaults (older specs have nothing). @return array<string, mixed> */
    public static function stored(array $spec): array
    {
        $web = is_array($spec['web'] ?? null) ? $spec['web'] : [];
        $d = self::defaults();

        return [
            'redirect' => array_replace($d['redirect'], $web['redirect'] ?? []),
            'errorPages' => array_replace($d['errorPages'], $web['errorPages'] ?? []),
            'access' => array_replace($d['access'], $web['access'] ?? []),
            'headers' => array_replace($d['headers'], $web['headers'] ?? []),
            'cacheStaticSeconds' => (int) ($web['cacheStaticSeconds'] ?? 0),
            'maxUploadMB' => isset($web['maxUploadMB']) ? (int) $web['maxUploadMB'] : null,
        ];
    }

    /**
     * What a client sees: no hashes (users by name), and the headers the preset and the custom ones add up to.
     *
     * @return array<string, mixed>
     */
    public static function view(array $spec, bool $ipRules): array
    {
        $web = self::stored($spec);
        $web['access']['users'] = array_map(static fn (array $u) => ['name' => $u['name'], 'updatedAt' => $u['updatedAt'] ?? null], $web['access']['users']);
        $web['effectiveHeaders'] = (object) self::headers($web);
        $web['ipRulesAvailable'] = $ipRules;
        $web['maintenance'] = ($spec['maintenance'] ?? false) === true;

        return $web;
    }

    /**
     * Replaces the groups present in the body. Passwords of new users are required, users that stay keep their hash.
     *
     * @param array<string, mixed> $current {@see stored()}
     *
     * @return array<string, mixed> the new stored settings
     *
     * @throws ProblemException 422 validation.failed
     */
    public static function parse(Body $body, array $current, bool $isWebsite, bool $ipRules): array
    {
        $unknown = array_diff(array_keys($body->all()), ['redirect', 'errorPages', 'access', 'headers', 'cacheStaticSeconds', 'maxUploadMB', 'confirm']);
        $unknown === [] || throw ProblemException::invalid((string) array_values($unknown)[0], 'unknown field');
        $web = $current;

        if ($body->has('redirect')) {
            $r = Body::of($body->object('redirect'));
            $www = $r->optionalString('www', 1, 10) ?? 'none';
            in_array($www, self::WWW, true) || throw ProblemException::invalid('redirect.www', 'one of: '.implode(', ', self::WWW));
            $web['redirect'] = ['www' => $www, 'https' => $r->optionalBool('https') ?? false];
        }
        if ($body->has('errorPages')) {
            $e = Body::of($body->object('errorPages'));
            $pages = [];
            foreach (['404', '500'] as $code) {
                $path = $e->has($code) && $e->all()[$code] !== null ? $e->string($code, 0, 200) : '';
                $pages[$code] = $path === '' ? null : self::errorPage($path, 'errorPages.'.$code);
            }
            $isWebsite || array_filter($pages) === [] || throw ProblemException::invalid('errorPages', 'only for websites');
            $web['errorPages'] = $pages;
        }
        if ($body->has('access')) {
            $web['access'] = self::access(Body::of($body->object('access')), $current['access'], $ipRules);
        }
        if ($body->has('headers')) {
            $h = Body::of($body->object('headers'));
            $preset = $h->optionalString('preset', 1, 20) ?? 'none';
            in_array($preset, self::PRESETS, true) || throw ProblemException::invalid('headers.preset', 'one of: '.implode(', ', self::PRESETS));
            $web['headers'] = ['preset' => $preset, 'custom' => self::customHeaders($h->optionalObject('custom') ?? [])];
        }
        if ($body->has('cacheStaticSeconds')) {
            $seconds = $body->int('cacheStaticSeconds', 0, 31536000);
            in_array($seconds, self::CACHE_SECONDS, true) || throw ProblemException::invalid('cacheStaticSeconds', 'one of: '.implode(', ', self::CACHE_SECONDS));
            $web['cacheStaticSeconds'] = $seconds;
        }
        if ($body->has('maxUploadMB')) {
            $web['maxUploadMB'] = $body->all()['maxUploadMB'] === null ? null : $body->int('maxUploadMB', 1, 2048);
        }

        return $web;
    }

    /** Which groups differ (for the plan). @return list<string> */
    public static function changed(array $before, array $after): array
    {
        $groups = [];
        foreach ([
            'redirect' => ['redirect'],
            'errorPages' => ['errorPages'],
            'access' => ['access'],
            'headers' => ['headers', 'cacheStaticSeconds'],
            'upload' => ['maxUploadMB'],
        ] as $group => $keys) {
            foreach ($keys as $key) {
                $before[$key] === $after[$key] || $groups[$group] = $group;
            }
        }

        return array_values($groups);
    }

    /**
     * The options `route.set` gets: null when nothing is configured. IP lists only act on the address of the connection, so they are left out
     * behind the tunnel (every connection comes from `cloudflared` there).
     *
     * @return array<string, mixed>|null
     */
    public static function routeOptions(array $spec, bool $tunnel): ?array
    {
        $web = self::stored($spec);
        $o = [];
        if ($web['redirect']['www'] !== 'none' || $web['redirect']['https']) {
            $o['redirect'] = ['www' => $web['redirect']['www'], 'https' => $web['redirect']['https']];
        }
        $pages = array_filter(array_map(static fn (?string $p) => $p === null ? null : '/'.$p, $web['errorPages']));
        $pages === [] || $o['errorPages'] = $pages;
        if ($web['access']['users'] !== []) {
            $o['basicAuth'] = ['realm' => $web['access']['realm'] !== '' ? $web['access']['realm'] : 'Restricted', 'users' => array_map(static fn (array $u) => ['name' => $u['name'], 'hash' => $u['hash']], $web['access']['users'])];
        }
        if (!$tunnel) {
            $web['access']['ipAllow'] === [] || $o['ipAllow'] = $web['access']['ipAllow'];
            $web['access']['ipDeny'] === [] || $o['ipDeny'] = $web['access']['ipDeny'];
        }
        $headers = self::headers($web);
        $headers === [] || $o['headers'] = $headers;
        $web['cacheStaticSeconds'] > 0 && $o['staticCacheSeconds'] = $web['cacheStaticSeconds'];
        $web['maxUploadMB'] !== null && $o['maxBodyMB'] = $web['maxUploadMB'];

        return $o === [] ? null : $o;
    }

    /** Preset headers, overridden by the custom ones. @return array<string, string> */
    public static function headers(array $web): array
    {
        return array_replace(self::PRESET_HEADERS[$web['headers']['preset']] ?? [], $web['headers']['custom']);
    }

    private static function errorPage(string $path, string $field): string
    {
        $path = ltrim($path, '/');
        preg_match('#^[A-Za-z0-9][A-Za-z0-9._/-]{0,199}\.(html|htm|txt)$#', $path) === 1 && !str_contains($path, '..') && !str_contains($path, '//')
            || throw ProblemException::invalid($field, 'file in the document root ending in .html, .htm or .txt');

        return $path;
    }

    /** @param array<string, mixed> $raw @return array<string, string> */
    private static function customHeaders(array $raw): array
    {
        count($raw) <= 20 || throw ProblemException::invalid('headers.custom', 'at most 20 headers');
        $out = [];
        foreach ($raw as $name => $value) {
            $name = (string) $name;
            preg_match('/^[A-Za-z][A-Za-z0-9-]{0,63}$/', $name) === 1 && !in_array(strtolower($name), self::FORBIDDEN_HEADERS, true) && !str_starts_with(strtolower($name), 'x-nexus')
                || throw ProblemException::invalid('headers.custom.'.$name, 'allowed header name');
            is_string($value) && strlen($value) <= 512 && preg_match('/^[\x20-\x7e]*$/', $value) === 1 && !str_contains($value, '{') && !str_contains($value, '}')
                || throw ProblemException::invalid('headers.custom.'.$name, 'printable ASCII without braces, at most 512 characters');
            $out[$name] = $value;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $current
     *
     * @return array<string, mixed>
     */
    private static function access(Body $b, array $current, bool $ipRules): array
    {
        $realm = $b->optionalString('realm', 0, 60) ?? '';
        preg_match('/^[A-Za-z0-9 ._-]*$/', $realm) === 1 || throw ProblemException::invalid('access.realm', 'letters, digits, space and . _ -');
        $existing = array_column($current['users'], null, 'name');
        $users = [];
        $list = $b->optionalList('users', 0, 50) ?? [];
        foreach ($list as $i => $item) {
            $u = is_array($item) ? Body::of($item) : throw ProblemException::invalid("access.users.{$i}", 'object');
            $name = $u->string('name', 1, 64);
            preg_match('/^[A-Za-z0-9._-]{1,64}$/', $name) === 1 || throw ProblemException::invalid("access.users.{$i}.name", 'letters, digits and . _ -');
            isset($users[$name]) && throw ProblemException::invalid("access.users.{$i}.name", 'duplicate');
            $password = $u->optionalString('password', 10, 128);
            if ($password !== null) {
                $users[$name] = ['name' => $name, 'hash' => password_hash($password, PASSWORD_BCRYPT), 'updatedAt' => Wire::iso(new \DateTimeImmutable())];
            } elseif (isset($existing[$name])) {
                $users[$name] = $existing[$name];
            } else {
                throw ProblemException::invalid("access.users.{$i}.password", 'required for a new user (10-128 characters)');
            }
        }

        $allow = self::ips($b->optionalList('ipAllow', 0, 100) ?? [], 'access.ipAllow');
        $deny = self::ips($b->optionalList('ipDeny', 0, 100) ?? [], 'access.ipDeny');
        $ipRules || ($allow === [] && $deny === []) || ($allow === $current['ipAllow'] && $deny === $current['ipDeny']) || throw ProblemException::conflict('web.ip_rules_unavailable');

        return ['realm' => $realm, 'users' => array_values($users), 'ipAllow' => $allow, 'ipDeny' => $deny];
    }

    /** @param list<mixed> $raw @return list<string> */
    private static function ips(array $raw, string $field): array
    {
        $out = [];
        foreach ($raw as $i => $entry) {
            is_string($entry) && self::ip($entry) || throw ProblemException::invalid("{$field}.{$i}", 'IP address or CIDR range');
            $out[] = $entry;
        }

        return array_values(array_unique($out));
    }

    private static function ip(string $entry): bool
    {
        [$ip, $prefix] = array_pad(explode('/', $entry, 2), 2, null);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if ($prefix === null) {
            return true;
        }
        $max = str_contains($ip, ':') ? 128 : 32;

        return preg_match('/^[0-9]{1,3}$/', $prefix) === 1 && (int) $prefix <= $max;
    }
}
