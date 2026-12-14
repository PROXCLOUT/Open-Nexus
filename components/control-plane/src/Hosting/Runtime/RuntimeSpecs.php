<?php

declare(strict_types=1);

namespace App\Hosting\Runtime;

use App\Api\Body;
use App\Api\ProblemException;
use App\Hosting\Php\PhpDirectives;

/** Validates the runtime parts of a service (`PhpSettings`, `NodeSettings`) and turns them into what is stored and what nexusd receives. */
final class RuntimeSpecs
{
    private const NODE_ENV = ['production', 'development'];
    /** Node.js majors of an uploaded app: 20 is the Debian package of the cell, 22 and 24 the pinned releases of nodejs.org (nexusd `ops.NodeToolsReleases`) */
    public const UPLOAD_NODE_VERSIONS = ['20', '22', '24'];
    public const UPLOAD_NODE_DEFAULT = '22';

    /**
     * @param array<string, mixed>|null $raw     `website.php`; null = defaults
     * @param string                    $runtime `php` or `php-legacy`
     * @param string|null               $keepVersion the version already in use: it stays valid even after its end of life (only choosing it anew is refused)
     *
     * @return array<string, mixed> normalized `PhpSettings` (all keys set)
     *
     * @throws ProblemException 422 validation.failed|runtime.version_eol|runtime.extension_forbidden
     */
    public static function php(?array $raw, string $runtime, ?\DateTimeImmutable $now = null, ?string $keepVersion = null): array
    {
        $b = Body::of($raw ?? []);
        $version = $b->optionalString('version', 1, 10) ?? RuntimeCatalog::PHP_DEFAULT;
        isset(RuntimeCatalog::PHP_VERSIONS[$version]) || throw ProblemException::invalid('website.php.version', 'one of: '.implode(', ', array_keys(RuntimeCatalog::PHP_VERSIONS)));
        $version !== $keepVersion && RuntimeCatalog::isEol('php', $version, $now) && throw new ProblemException(422, 'runtime.version_eol', ['version' => $version]);
        $engines = RuntimeCatalog::PHP_ENGINES[$runtime];
        $engine = $b->optionalString('engine', 1, 20) ?? $engines[0];
        in_array($engine, $engines, true) || throw ProblemException::invalid('website.php.engine', 'one of: '.implode(', ', $engines));
        $worker = $b->optionalBool('workerMode') ?? false;
        $worker && $engine !== 'frankenphp' && throw ProblemException::invalid('website.php.workerMode', 'only with frankenphp');
        $opcache = Body::of($b->optionalObject('opcache') ?? []);
        $extensions = [];
        foreach ($b->optionalList('extensions', 0, 64) ?? [] as $extension) {
            is_string($extension) && in_array($extension, RuntimeCatalog::PHP_EXTENSIONS, true) || throw new ProblemException(422, 'runtime.extension_forbidden', ['extension' => is_string($extension) ? mb_substr($extension, 0, 40) : '']);
            $extensions[$extension] = $extension;
        }

        return [
            'version' => $version,
            'engine' => $engine,
            'workerMode' => $worker,
            'memoryLimit' => self::size($b, 'memoryLimit', '256M', 5),
            'uploadMaxFilesize' => self::size($b, 'uploadMaxFilesize', '64M', 4),
            'postMaxSize' => self::size($b, 'postMaxSize', '64M', 4),
            'maxExecutionTime' => $b->optionalInt('maxExecutionTime', 1, 600) ?? 30,
            'maxInputVars' => $b->optionalInt('maxInputVars', 100, 100000) ?? 1000,
            'opcache' => ['enabled' => $opcache->optionalBool('enabled') ?? true, 'validateTimestamps' => $opcache->optionalBool('validateTimestamps') ?? true],
            'extensions' => array_values($extensions),
        ] + self::phpExtended($b);
    }

    /**
     * The directives added with the PHP settings page: errors, time zone, OPcache memory, sessions, URL wrappers, own disabled functions,
     * the FPM pool and the "Erweitert" allowlist. Every key has a default, so older stored specs stay valid.
     *
     * @return array<string, mixed>
     */
    private static function phpExtended(Body $b): array
    {
        $level = $b->optionalString('errorReporting', 1, 20) ?? 'recommended';
        isset(PhpDirectives::ERROR_LEVELS[$level]) || throw ProblemException::invalid('website.php.errorReporting', 'one of: '.implode(', ', array_keys(PhpDirectives::ERROR_LEVELS)));
        $zone = $b->optionalString('dateTimezone', 1, 64) ?? 'UTC';
        in_array($zone, \DateTimeZone::listIdentifiers(), true) || throw ProblemException::invalid('website.php.dateTimezone', 'IANA time zone like Europe/Berlin');
        $fpm = Body::of($b->optionalObject('fpm') ?? []);
        $pm = $fpm->optionalString('pm', 1, 20) ?? 'dynamic';
        in_array($pm, ['dynamic', 'ondemand', 'static'], true) || throw ProblemException::invalid('website.php.fpm.pm', 'dynamic, ondemand or static');

        return [
            'displayErrors' => $b->optionalBool('displayErrors') ?? false,
            'errorReporting' => $level,
            'dateTimezone' => $zone,
            'opcacheMemoryConsumption' => $b->optionalInt('opcacheMemoryConsumption', 32, 1024) ?? 128,
            'sessionGcMaxlifetime' => $b->optionalInt('sessionGcMaxlifetime', 60, 604800) ?? 1440,
            'allowUrlFopen' => $b->optionalBool('allowUrlFopen') ?? true,
            'disableFunctions' => PhpDirectives::functions($b->optionalList('disableFunctions', 0, 200) ?? [], 'website.php.disableFunctions'),
            'fpm' => ['pm' => $pm, 'maxChildren' => $fpm->optionalInt('maxChildren', 1, 200) ?? 5, 'maxRequests' => $fpm->optionalInt('maxRequests', 0, 10000) ?? 500],
            'advanced' => PhpDirectives::advanced($b->optionalObject('advanced') ?? []),
            'inherit' => self::inherit($b->optionalList('inherit', 0, 64) ?? []),
        ];
    }

    /**
     * A stored `PhpSettings` with every key present (specs stored before the PHP settings page lack the newer keys). Never throws: a stored EOL
     * version is not rejected here, only when somebody chooses it.
     *
     * @param array<string, mixed> $stored
     *
     * @return array<string, mixed>
     */
    public static function phpFilled(array $stored): array
    {
        return array_replace(self::php(null, 'php'), $stored);
    }

    /**
     * Plain defaults (nothing chosen): the node needs no runtime installation and no `php` block. Keeps nexusd builds without the
     * runtime operations working for the common case.
     *
     * @param array<string, mixed> $php
     */
    public static function isDefaultPhp(array $php, string $runtime): bool
    {
        return array_diff_key($php, ['inherit' => 1]) === array_diff_key(self::php(null, $runtime), ['inherit' => 1]);
    }

    /**
     * The directives (and `extensions`) that follow the system default instead of an own value ("Standard verwenden").
     *
     * @param list<mixed> $ids
     *
     * @return list<string> sorted, unique
     */
    private static function inherit(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            is_string($id) && in_array($id, PhpDirectives::inheritable(), true) || throw ProblemException::invalid('website.php.inherit', 'directive ids like memoryLimit, advanced.log_errors or extensions');
            $out[$id] = $id;
        }
        $list = array_values($out);
        sort($list);

        return $list;
    }

    /**
     * @param array<string, mixed> $raw `app.node`
     *
     * @return array<string, mixed> normalized `NodeSettings`
     *
     * @throws ProblemException 422 validation.failed|runtime.version_eol|runtime.command_invalid
     */
    public static function node(array $raw, ?\DateTimeImmutable $now = null, bool $upload = false): array
    {
        $b = Body::of($raw);
        // an uploaded app is prebuilt: the start command may be left empty (nexusd detects it in the archive), install and build are not asked
        $version = $b->optionalString('version', 1, 10) ?? ($upload ? self::UPLOAD_NODE_DEFAULT : RuntimeCatalog::NODE_DEFAULT);
        $upload && !in_array($version, self::UPLOAD_NODE_VERSIONS, true) && throw ProblemException::invalid('app.node.version', 'one of: '.implode(', ', self::UPLOAD_NODE_VERSIONS));
        isset(RuntimeCatalog::NODE_VERSIONS[$version]) || throw ProblemException::invalid('app.node.version', 'one of: '.implode(', ', array_keys(RuntimeCatalog::NODE_VERSIONS)));
        RuntimeCatalog::isEol('node', $version, $now) && throw new ProblemException(422, 'runtime.version_eol', ['version' => $version]);
        $manager = $b->optionalString('packageManager', 1, 10) ?? 'npm';
        in_array($manager, RuntimeCatalog::PACKAGE_MANAGERS, true) || throw ProblemException::invalid('app.node.packageManager', 'one of: '.implode(', ', RuntimeCatalog::PACKAGE_MANAGERS));
        $env = $b->optionalString('nodeEnv', 1, 20) ?? 'production';
        in_array($env, self::NODE_ENV, true) || throw ProblemException::invalid('app.node.nodeEnv', 'production or development');
        $directory = $b->optionalString('workingDirectory', 1, 255) ?? '.';
        preg_match('#^[A-Za-z0-9._/-]+$#', $directory) === 1 && !str_contains($directory, '..') && $directory[0] !== '/' || throw ProblemException::invalid('app.node.workingDirectory', 'relative path');
        $install = $b->optionalString('installCommand', 1, 200) ?? ($upload ? null : ['npm' => 'npm ci', 'pnpm' => 'pnpm install --frozen-lockfile', 'yarn' => 'yarn install --frozen-lockfile'][$manager]);
        $build = $b->optionalString('buildCommand', 1, 200);
        $start = $upload ? $b->optionalString('startCommand', 1, 200) : $b->string('startCommand', 1, 200);
        $upload && ($install !== null || $build !== null) && throw ProblemException::invalid('app.node.installCommand', 'not allowed for an uploaded app (prebuilt)');
        $install === null || CommandLine::parse($install, 'installCommand');
        $build === null || CommandLine::parse($build, 'buildCommand');
        $start === null || CommandLine::parse($start, 'startCommand');

        return [
            'version' => $version, 'packageManager' => $manager, 'installCommand' => $install, 'buildCommand' => $build, 'startCommand' => $start,
            'requireLockfile' => $b->optionalBool('requireLockfile') ?? !$upload, 'workingDirectory' => $directory, 'nodeEnv' => $env,
        ];
    }

    /**
     * `php` field of `workload.deploy` and the settings of `runtime.install`.
     *
     * @param array<string, mixed> $php
     *
     * @return array<string, mixed>
     */
    public static function phpPayload(array $php): array
    {
        return [
            'version' => $php['version'], 'engine' => $php['engine'], 'workerMode' => $php['workerMode'],
            'settings' => [
                'memoryLimit' => $php['memoryLimit'], 'uploadMaxFilesize' => $php['uploadMaxFilesize'], 'postMaxSize' => $php['postMaxSize'],
                'maxExecutionTime' => $php['maxExecutionTime'], 'maxInputVars' => $php['maxInputVars'], 'opcache' => $php['opcache'],
            ],
            'extensions' => $php['extensions'],
        ];
    }

    /**
     * `node` field of `workload.deploy`: the commands as argument lists.
     *
     * @param array<string, mixed> $node
     *
     * @return array<string, mixed>
     */
    public static function nodePayload(array $node): array
    {
        return [
            'version' => $node['version'], 'packageManager' => $node['packageManager'],
            'installCommand' => ($node['installCommand'] ?? null) === null ? [] : CommandLine::parse($node['installCommand'], 'installCommand'),
            'buildCommand' => $node['buildCommand'] === null ? null : CommandLine::parse($node['buildCommand'], 'buildCommand'),
            'startCommand' => ($node['startCommand'] ?? null) === null ? [] : CommandLine::parse($node['startCommand'], 'startCommand'),
            'requireLockfile' => $node['requireLockfile'], 'workingDirectory' => $node['workingDirectory'], 'nodeEnv' => $node['nodeEnv'],
        ];
    }

    private static function size(Body $b, string $key, string $default, int $digits): string
    {
        $value = $b->optionalString($key, 2, 8) ?? $default;
        preg_match('/^[0-9]{1,'.$digits.'}M$/', $value) === 1 || throw ProblemException::invalid('website.php.'.$key, 'size like 256M');

        return $value;
    }
}
