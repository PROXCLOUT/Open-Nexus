<?php

declare(strict_types=1);

namespace App\Hosting\Runtime;

use App\Api\Body;
use App\Api\ProblemException;

/** Validates the runtime parts of a service (`PhpSettings`, `NodeSettings`) and turns them into what is stored and what nexusd receives. */
final class RuntimeSpecs
{
    private const NODE_ENV = ['production', 'development'];

    /**
     * @param array<string, mixed>|null $raw     `website.php`; null = defaults
     * @param string                    $runtime `php` or `php-legacy`
     *
     * @return array<string, mixed> normalized `PhpSettings` (all keys set)
     *
     * @throws ProblemException 422 validation.failed|runtime.version_eol|runtime.extension_forbidden
     */
    public static function php(?array $raw, string $runtime, ?\DateTimeImmutable $now = null): array
    {
        $b = Body::of($raw ?? []);
        $version = $b->optionalString('version', 1, 10) ?? RuntimeCatalog::PHP_DEFAULT;
        isset(RuntimeCatalog::PHP_VERSIONS[$version]) || throw ProblemException::invalid('website.php.version', 'one of: '.implode(', ', array_keys(RuntimeCatalog::PHP_VERSIONS)));
        RuntimeCatalog::isEol('php', $version, $now) && throw new ProblemException(422, 'runtime.version_eol', ['version' => $version]);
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
        ];
    }

    /**
     * Plain defaults (nothing chosen): the node needs no runtime installation and no `php` block. Keeps nexusd builds without the
     * runtime operations working for the common case.
     *
     * @param array<string, mixed> $php
     */
    public static function isDefaultPhp(array $php, string $runtime): bool
    {
        return $php === self::php(null, $runtime);
    }

    /**
     * @param array<string, mixed> $raw `app.node`
     *
     * @return array<string, mixed> normalized `NodeSettings`
     *
     * @throws ProblemException 422 validation.failed|runtime.version_eol|runtime.command_invalid
     */
    public static function node(array $raw, ?\DateTimeImmutable $now = null): array
    {
        $b = Body::of($raw);
        $version = $b->optionalString('version', 1, 10) ?? RuntimeCatalog::NODE_DEFAULT;
        isset(RuntimeCatalog::NODE_VERSIONS[$version]) || throw ProblemException::invalid('app.node.version', 'one of: '.implode(', ', array_keys(RuntimeCatalog::NODE_VERSIONS)));
        RuntimeCatalog::isEol('node', $version, $now) && throw new ProblemException(422, 'runtime.version_eol', ['version' => $version]);
        $manager = $b->optionalString('packageManager', 1, 10) ?? 'npm';
        in_array($manager, RuntimeCatalog::PACKAGE_MANAGERS, true) || throw ProblemException::invalid('app.node.packageManager', 'one of: '.implode(', ', RuntimeCatalog::PACKAGE_MANAGERS));
        $env = $b->optionalString('nodeEnv', 1, 20) ?? 'production';
        in_array($env, self::NODE_ENV, true) || throw ProblemException::invalid('app.node.nodeEnv', 'production or development');
        $directory = $b->optionalString('workingDirectory', 1, 255) ?? '.';
        preg_match('#^[A-Za-z0-9._/-]+$#', $directory) === 1 && !str_contains($directory, '..') && $directory[0] !== '/' || throw ProblemException::invalid('app.node.workingDirectory', 'relative path');
        $install = $b->optionalString('installCommand', 1, 200) ?? ['npm' => 'npm ci', 'pnpm' => 'pnpm install --frozen-lockfile', 'yarn' => 'yarn install --frozen-lockfile'][$manager];
        $build = $b->optionalString('buildCommand', 1, 200);
        $start = $b->string('startCommand', 1, 200);
        CommandLine::parse($install, 'installCommand');
        $build === null || CommandLine::parse($build, 'buildCommand');
        CommandLine::parse($start, 'startCommand');

        return [
            'version' => $version, 'packageManager' => $manager, 'installCommand' => $install, 'buildCommand' => $build, 'startCommand' => $start,
            'requireLockfile' => $b->optionalBool('requireLockfile') ?? true, 'workingDirectory' => $directory, 'nodeEnv' => $env,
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
            'installCommand' => CommandLine::parse($node['installCommand'], 'installCommand'),
            'buildCommand' => $node['buildCommand'] === null ? null : CommandLine::parse($node['buildCommand'], 'buildCommand'),
            'startCommand' => CommandLine::parse($node['startCommand'], 'startCommand'),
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
