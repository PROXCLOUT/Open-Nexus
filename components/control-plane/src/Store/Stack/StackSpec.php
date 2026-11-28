<?php

declare(strict_types=1);

namespace App\Store\Stack;

use App\Api\ProblemException;
use App\Hosting\Runtime\RuntimeCatalog;
use App\Service\DocumentRoot;

/**
 * The `stack` of a store template (ADR-0018, addendum "Stack"): the services the installation creates next to the template's own service and
 * how they are linked. Pure validation and small helpers, no database access.
 *
 * Shape (`StoreItemStack`): `{website: {documentRoot, php: {version, extensions}, node?, urlAs}|null, requires: [{kind: database, engine, minVersion, version, as, format}]}`
 */
final class StackSpec
{
    public const MAX_REQUIRES = 3;
    /** Placeholders of a `format` (all values are URL-encoded) */
    /**
     * Host of the linked database in the connection string. The database and the website of a stack always share one cell and the engine
     * listens on the loopback address only (ADR-0024); the service name `database.create` returns is no DNS name inside the cell
     * (real host 2026-11-28: "Datenbank nicht erreichbar"), so the website reaches the engine on the loopback address.
     */
    public const LOCAL_HOST = '127.0.0.1';
    public const PLACEHOLDERS = ['user', 'password', 'host', 'port', 'db', 'version', 'serverversion'];
    /** Version of a new database service when the entry names none (the Debian 13 package of the cell is MariaDB 11.8, PostgreSQL 17) */
    public const DEFAULT_VERSION = ['mariadb' => '11.8', 'postgres' => '17'];
    /** Node.js majors nexusd offers for build scripts of the website (`php.node` of `workload.deploy`, pinned releases) */
    public const NODE_VERSIONS = ['22', '24'];
    private const ENGINES = ['mariadb', 'postgres'];
    private const RESERVED = ['PATH', 'HOME', 'IFS', 'ENV', 'BASH_ENV', 'SHELL', 'USER', 'LOGNAME', 'PWD', 'OLDPWD', 'SHELLOPTS', 'PS4', 'CDPATH', 'GLOBIGNORE', 'LANG', 'LC_ALL'];

    /**
     * @param array<string, mixed>|null $raw
     *
     * @return array{website: array<string, mixed>|null, requires: list<array<string, mixed>>}|null null: no stack
     *
     * @throws ProblemException 422 validation.failed
     */
    public static function parse(?array $raw): ?array
    {
        if ($raw === null) {
            return null;
        }
        array_diff(array_keys($raw), ['website', 'requires']) === [] || throw ProblemException::invalid('stack', 'only website and requires');
        $website = isset($raw['website']) ? self::website(is_array($raw['website']) ? $raw['website'] : throw ProblemException::invalid('stack.website', 'object')) : null;
        $list = $raw['requires'] ?? [];
        is_array($list) && array_is_list($list) && count($list) <= self::MAX_REQUIRES || throw ProblemException::invalid('stack.requires', 'list of at most '.self::MAX_REQUIRES.' entries');
        $requires = [];
        $keys = [];
        foreach ($list as $i => $entry) {
            $require = self::requirement(is_array($entry) ? $entry : throw ProblemException::invalid("stack.requires.{$i}", 'object'), $i);
            in_array($require['as'], $keys, true) && throw ProblemException::invalid("stack.requires.{$i}.as", 'unique');
            $keys[] = $require['as'];
            $requires[] = $require;
        }
        $website === null && $requires === [] && throw ProblemException::invalid('stack', 'a website or at least one required service');
        isset($website['urlAs']) && in_array($website['urlAs'], $keys, true) && throw ProblemException::invalid('stack.website.urlAs', 'different from the variables of the required services');

        return ['website' => $website, 'requires' => $requires];
    }

    /** @param array<string, mixed> $w @return array<string, mixed> */
    private static function website(array $w): array
    {
        $root = DocumentRoot::normalize(is_string($w['documentRoot'] ?? null) ? $w['documentRoot'] : '.', 'stack.website.documentRoot');
        $php = is_array($w['php'] ?? null) ? $w['php'] : [];
        $version = $php['version'] ?? RuntimeCatalog::PHP_DEFAULT;
        is_string($version) && isset(RuntimeCatalog::PHP_VERSIONS[$version]) || throw ProblemException::invalid('stack.website.php.version', 'one of: '.implode(', ', array_keys(RuntimeCatalog::PHP_VERSIONS)));
        $extensions = [];
        foreach (is_array($php['extensions'] ?? null) ? $php['extensions'] : [] as $extension) {
            is_string($extension) && in_array($extension, RuntimeCatalog::PHP_EXTENSIONS, true) || throw new ProblemException(422, 'runtime.extension_forbidden', ['extension' => is_string($extension) ? mb_substr($extension, 0, 40) : '']);
            $extensions[$extension] = $extension;
        }
        $urlAs = $w['urlAs'] ?? null;
        $urlAs === null || self::envName($urlAs) || throw ProblemException::invalid('stack.website.urlAs', 'environment variable name, upper case');

        $node = $w['node'] ?? null;
        $node === null || (is_string($node) && in_array($node, self::NODE_VERSIONS, true)) || throw ProblemException::invalid('stack.website.node', 'one of: '.implode(', ', self::NODE_VERSIONS));

        return ['documentRoot' => $root, 'php' => ['version' => $version, 'extensions' => array_values($extensions)], 'urlAs' => $urlAs] + ($node === null ? [] : ['node' => $node]);
    }

    /** @param array<string, mixed> $e @return array<string, mixed> */
    private static function requirement(array $e, int $i): array
    {
        ($e['kind'] ?? null) === 'database' || throw ProblemException::invalid("stack.requires.{$i}.kind", 'database');
        $engine = $e['engine'] ?? null;
        is_string($engine) && in_array($engine, self::ENGINES, true) || throw ProblemException::invalid("stack.requires.{$i}.engine", 'one of: '.implode(', ', self::ENGINES));
        $as = $e['as'] ?? null;
        self::envName($as) || throw ProblemException::invalid("stack.requires.{$i}.as", 'environment variable name, upper case');
        $format = $e['format'] ?? null;
        is_string($format) && $format !== '' && strlen($format) <= 300 && preg_match('/[\x00-\x1f]/', $format) !== 1 || throw ProblemException::invalid("stack.requires.{$i}.format", 'text up to 300 characters');
        preg_match_all('/\{([A-Za-z_]*)\}/', $format, $found);
        array_diff($found[1], self::PLACEHOLDERS) === [] || throw ProblemException::invalid("stack.requires.{$i}.format", 'only the placeholders {'.implode('} {', self::PLACEHOLDERS).'}');
        in_array('password', $found[1], true) || throw ProblemException::invalid("stack.requires.{$i}.format", 'with {password}');
        $out = ['kind' => 'database', 'engine' => $engine, 'minVersion' => null, 'version' => null, 'as' => $as, 'format' => $format];
        foreach (['minVersion', 'version'] as $field) {
            $v = $e[$field] ?? null;
            $v === null || is_string($v) && preg_match('/^[0-9]{1,3}(\.[0-9]{1,3}){0,2}$/', $v) === 1 || throw ProblemException::invalid("stack.requires.{$i}.{$field}", 'version like 10.11');
            $out[$field] = $v;
        }
        $out['version'] !== null && $out['minVersion'] !== null && version_compare($out['version'], $out['minVersion'], '<') && throw ProblemException::invalid("stack.requires.{$i}.version", 'not below minVersion');

        return $out;
    }

    private static function envName(mixed $name): bool
    {
        return is_string($name) && preg_match('/^[A-Z][A-Z0-9_]{0,63}$/', $name) === 1 && !in_array($name, self::RESERVED, true) && !str_starts_with($name, 'LD_') && !str_starts_with($name, 'NEXUS_');
    }

    /**
     * Names of the connection strings the stack writes into the script environment (they must not be inputs of the template: the customer never types them;
     * the website address `urlAs` is the opposite, usually an optional input that the address only defaults).
     *
     * @param array<string, mixed>|null $stack
     *
     * @return list<string>
     */
    public static function writtenKeys(?array $stack): array
    {
        return array_map(static fn (array $r) => (string) $r['as'], $stack['requires'] ?? []);
    }

    /** Version of a new database service of a requirement. @param array<string, mixed> $require */
    public static function databaseVersion(array $require): string
    {
        $default = self::DEFAULT_VERSION[$require['engine']];

        return $require['version'] ?? ($require['minVersion'] !== null && version_compare($require['minVersion'], $default, '>') ? $require['minVersion'] : $default);
    }

    /**
     * The value of a requirement from the connection data of the database service (every value URL-encoded, so a password can never break the URL).
     *
     * @param array<string, mixed>                                                      $require
     * @param array{host: string, port: int|string, database: string, username: string} $connection
     */
    /**
     * `serverVersion` the way Doctrine DBAL 4 wants it: three parts, MariaDB prefixed (`mariadb-11.8.0`). Found on the first
     * real host: "11.8-MariaDB" made doctrine:database:create fail with "Invalid platform version".
     */
    public static function doctrineServerVersion(string $engine, string $version): string
    {
        $parts = array_slice(array_pad(explode('.', preg_replace('/[^0-9.]/', '', $version) ?: '0'), 3, '0'), 0, 3);
        $v = implode('.', array_map(static fn (string $p) => $p === '' ? '0' : $p, $parts));

        return match ($engine) { 'mariadb' => 'mariadb-'.$v, default => $v };
    }

    public static function render(array $require, array $connection, string $password, string $version): string
    {
        $values = ['user' => $connection['username'], 'password' => $password, 'host' => $connection['host'], 'port' => (string) $connection['port'], 'db' => $connection['database'], 'version' => $version, 'serverversion' => self::doctrineServerVersion((string) ($require['engine'] ?? ''), $version)];

        return (string) preg_replace_callback('/\{([a-z]+)\}/', static fn (array $m) => rawurlencode($values[$m[1]] ?? $m[0]), (string) $require['format']);
    }
}
