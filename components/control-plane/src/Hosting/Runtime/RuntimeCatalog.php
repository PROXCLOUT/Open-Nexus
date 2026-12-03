<?php

declare(strict_types=1);

namespace App\Hosting\Runtime;

use App\Hosting\Php\PhpFeed;

/**
 * The runtimes of the (signed) store as constants: versions with end of life, engines, the extension allowlist, the changeable `php.ini` keys.
 * `GET /runtimes` answers from here; `ServiceSpec` validates against it. Filtering by `settings.hostingDefaults.availableRuntimes` is not part of this stage.
 */
final class RuntimeCatalog
{
    public const PHP_VERSIONS = ['8.1' => '2025-12-31', '8.2' => '2026-12-31', '8.3' => '2027-12-31', '8.4' => '2028-12-31', '8.5' => '2029-12-31'];
    public const NODE_VERSIONS = ['18' => '2025-04-30', '20' => '2026-04-30', '22' => '2027-04-30', '24' => '2028-04-30'];
    public const PHP_DEFAULT = '8.4';
    public const NODE_DEFAULT = '24';
    public const PHP_ENGINES = ['php' => ['frankenphp', 'php-fpm'], 'php-legacy' => ['apache-fpm']];
    public const PHP_EXTENSIONS = ['bcmath', 'curl', 'gd', 'intl', 'mbstring', 'mysqli', 'opcache', 'pdo_mysql', 'pdo_pgsql', 'pgsql', 'redis', 'sodium', 'xml', 'zip', 'imagick', 'apcu'];
    public const INI_KEYS = ['memoryLimit', 'uploadMaxFilesize', 'postMaxSize', 'maxExecutionTime', 'maxInputVars', 'opcache.enabled', 'opcache.validateTimestamps', 'displayErrors', 'errorReporting', 'dateTimezone', 'opcacheMemoryConsumption', 'sessionGcMaxlifetime', 'allowUrlFopen'];
    public const PACKAGE_MANAGERS = ['npm', 'pnpm', 'yarn'];
    /** Warning window of `eol_soon` in days */
    private const SOON_DAYS = 180;

    /** @return 'supported'|'eol_soon'|'eol' */
    public static function eolStatus(string $eolDate, ?\DateTimeImmutable $now = null): string
    {
        $now ??= new \DateTimeImmutable();
        $eol = new \DateTimeImmutable($eolDate.' 23:59:59', new \DateTimeZone('UTC'));

        return match (true) {
            $eol < $now => 'eol',
            $eol < $now->modify('+'.self::SOON_DAYS.' days') => 'eol_soon',
            default => 'supported',
        };
    }

    /** @return array<string, string> version => end of life of a runtime kind */
    public static function versions(string $kind): array
    {
        return $kind === 'node' ? self::NODE_VERSIONS : self::PHP_VERSIONS;
    }

    public static function defaultVersion(string $kind): string
    {
        return $kind === 'node' ? self::NODE_DEFAULT : self::PHP_DEFAULT;
    }

    /** Whether a new service may use this version (EOL versions are not selectable). */
    public static function isEol(string $kind, string $version, ?\DateTimeImmutable $now = null): bool
    {
        $eol = self::versions($kind)[$version] ?? null;

        return $eol !== null && self::eolStatus($eol, $now) === 'eol';
    }

    /** @return array{runtimes: list<array<string, mixed>>} */
    public static function toArray(?\DateTimeImmutable $now = null): array
    {
        $versions = static function (string $kind) use ($now): array {
            $list = [];
            foreach (self::versions($kind) as $version => $eol) {
                $version = (string) $version; // numeric keys are integers in PHP
                $status = self::eolStatus($eol, $now);
                $list[] = ['version' => $version, 'eolDate' => $eol, 'eolStatus' => $status, 'default' => $version === self::defaultVersion($kind), 'selectable' => $status !== 'eol'];
            }

            return $list;
        };
        $php = static fn (string $id): array => ['id' => $id, 'versions' => $versions('php'), 'engines' => self::PHP_ENGINES[$id], 'extensionsAllowlist' => self::PHP_EXTENSIONS, 'iniKeys' => self::INI_KEYS];

        return ['runtimes' => [
            ['id' => 'static', 'versions' => []],
            $php('php'),
            $php('php-legacy'),
            ['id' => 'node', 'versions' => $versions('node'), 'packageManagers' => self::PACKAGE_MANAGERS],
        ]];
    }

    /**
     * `ServiceRuntimeInfo` of a service spec: resolved runtime with version and end of life (null for databases).
     *
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>|null
     */
    public static function info(string $kind, array $spec, ?\DateTimeImmutable $now = null): ?array
    {
        $runtime = match ($kind) {
            'website' => $spec['runtime'] ?? 'static',
            'app' => match ($spec['runtime'] ?? 'container') {
                'node' => 'node',
                'binary' => 'binary',
                default => 'container',
            },
            'catalog' => isset($spec['binary']) ? 'binary' : 'container',
            default => null,
        };
        if ($runtime === null) {
            return null;
        }
        $version = match ($runtime) {
            'php', 'php-legacy' => $spec['php']['version'] ?? null,
            'node' => $spec['node']['version'] ?? null,
            default => null,
        };
        $eol = $version === null ? null : (self::versions($runtime === 'node' ? 'node' : 'php')[$version] ?? null);

        $info = ['kind' => $runtime, 'version' => $version, 'eolDate' => $eol, 'eolStatus' => $eol === null ? 'supported' : self::eolStatus($eol, $now), 'updateAvailable' => null];
        if (in_array($runtime, ['php', 'php-legacy'], true) && $version !== null && isset(self::PHP_VERSIONS[$version])) {
            // exact patch level (the platform always installs the newest patch of a minor version; older ones stay until they are upgraded)
            $patch = $spec['phpState']['patch'] ?? PhpFeed::latest($version);
            $latest = PhpFeed::latest($version);
            $info['patchVersion'] = $patch;
            $info['securityStatus'] = PhpFeed::status($patch, $now);
            $info['updateAvailable'] = version_compare($patch, $latest, '<') ? $latest : null;
        }

        return $info;
    }
}
