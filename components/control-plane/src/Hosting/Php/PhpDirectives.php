<?php

declare(strict_types=1);

namespace App\Hosting\Php;

use App\Api\ProblemException;

/**
 * The php.ini directives a service may set: the ONE table behind validation, the form schema (`GET /services/{id}/php`) and the
 * ini keys nexusd receives (`php.config.set`). Same keys and ranges as the allowlist of nexusd (`ops/php.go`).
 *
 * Never settable: `open_basedir` (fixed to the web root of the environment), `disable_functions` (own append-only list, the base list of
 * the operator is always added), `auto_prepend_file`, `extension`, `include_path` and everything else not listed here.
 */
final class PhpDirectives
{
    /** Directives with their own field in `PhpSettings`: id => [ini key, type, constraint, group] */
    public const BASIC = [
        'memoryLimit' => ['memory_limit', 'size', [16, 4096], 'basic'],
        'uploadMaxFilesize' => ['upload_max_filesize', 'size', [1, 4096], 'basic'],
        'postMaxSize' => ['post_max_size', 'size', [1, 4096], 'basic'],
        'maxExecutionTime' => ['max_execution_time', 'int', [1, 600], 'basic'],
        'maxInputVars' => ['max_input_vars', 'int', [100, 100000], 'basic'],
        'displayErrors' => ['display_errors', 'bool', null, 'basic'],
        'errorReporting' => ['error_reporting', 'enum', ['recommended', 'all', 'errors_only'], 'basic'],
        'dateTimezone' => ['date.timezone', 'timezone', null, 'basic'],
        'opcache.enabled' => ['opcache.enable', 'bool', null, 'basic'],
        'opcache.validateTimestamps' => ['opcache.validate_timestamps', 'bool', null, 'basic'],
        'opcacheMemoryConsumption' => ['opcache.memory_consumption', 'int', [32, 1024], 'basic'],
        'sessionGcMaxlifetime' => ['session.gc_maxlifetime', 'int', [60, 604800], 'basic'],
        'allowUrlFopen' => ['allow_url_fopen', 'bool', null, 'basic'],
    ];

    /** The "Erweitert" allowlist (free-form, but only these keys): ini key => [type, constraint, default] */
    public const ADVANCED = [
        'max_input_time' => ['int', [-1, 600], '60'],
        'max_file_uploads' => ['int', [1, 1000], '20'],
        'log_errors' => ['bool', null, '1'],
        'session.cookie_samesite' => ['enum', ['Lax', 'Strict', 'None'], 'Lax'],
        'session.use_strict_mode' => ['bool', null, '1'],
        'short_open_tag' => ['bool', null, '0'],
        'default_charset' => ['regex', '/^[A-Za-z0-9-]{1,30}$/', 'UTF-8'],
        'realpath_cache_size' => ['regex', '/^[0-9]{1,4}[KM]$/', '4096K'],
        'realpath_cache_ttl' => ['int', [0, 86400], '120'],
        'output_buffering' => ['int', [0, 65536], '4096'],
        'zlib.output_compression' => ['bool', null, '0'],
    ];

    /** error_reporting levels as bitmask (E_ALL without deprecations/strict, E_ALL, E_ERROR|E_WARNING|E_PARSE) */
    public const ERROR_LEVELS = ['recommended' => 22527, 'all' => 32767, 'errors_only' => 7];

    /** Functions that are always disabled (the operator can extend this list); customers can only add */
    public const BASE_DISABLED = ['exec', 'passthru', 'shell_exec', 'system', 'proc_open', 'popen', 'pcntl_exec', 'dl'];

    /** Not an ini key: the lockable areas next to the directives */
    public const LOCKABLE_AREAS = ['version', 'extensions', 'fpm', 'disableFunctions', 'advanced'];

    /** @return list<string> every id a plan may lock */
    public static function lockable(): array
    {
        return [...array_keys(self::BASIC), ...self::LOCKABLE_AREAS, ...array_map(static fn (string $k) => 'advanced.'.$k, array_keys(self::ADVANCED))];
    }

    /** @param list<string> $names @return list<string> sorted, unique, valid function names */
    public static function functions(array $names, string $field): array
    {
        $out = [];
        foreach ($names as $n) {
            is_string($n) && preg_match('/^[a-z_][a-z0-9_]{1,63}$/', $n) === 1 || throw ProblemException::invalid($field, 'function names like exec');
            $out[$n] = $n;
        }
        count($out) <= 200 || throw ProblemException::invalid($field, 'at most 200');
        $list = array_values($out);
        sort($list);

        return $list;
    }

    /**
     * Validates the free-form "Erweitert" map against the allowlist.
     *
     * @param array<string, mixed> $raw
     *
     * @return array<string, string> ini key => value as string
     *
     * @throws ProblemException 422 php.directive_forbidden (not on the allowlist) | validation.failed (bad value)
     */
    public static function advanced(array $raw, string $field = 'website.php.advanced'): array
    {
        $out = [];
        foreach ($raw as $key => $value) {
            $spec = self::ADVANCED[$key] ?? throw new ProblemException(422, 'php.directive_forbidden', ['directive' => mb_substr((string) $key, 0, 60)]);
            $string = is_bool($value) ? ($value ? '1' : '0') : (is_int($value) || is_string($value) ? (string) $value : throw ProblemException::invalid("{$field}.{$key}", 'string, number or boolean'));
            self::check($spec[0], $spec[1], $string) || throw ProblemException::invalid("{$field}.{$key}", self::describe($spec[0], $spec[1]));
            $out[(string) $key] = $string;
        }
        ksort($out);

        return $out;
    }

    /** @param mixed $constraint */
    public static function check(string $type, mixed $constraint, string $value): bool
    {
        return match ($type) {
            'int' => preg_match('/^-?[0-9]{1,6}$/', $value) === 1 && (int) $value >= $constraint[0] && (int) $value <= $constraint[1],
            'bool' => in_array($value, ['0', '1'], true),
            'enum' => in_array($value, $constraint, true),
            'regex' => preg_match($constraint, $value) === 1,
            default => false,
        };
    }

    public static function describe(string $type, mixed $constraint): string
    {
        return match ($type) {
            'int' => "integer {$constraint[0]} to {$constraint[1]}",
            'bool' => 'true or false',
            'enum' => 'one of: '.implode(', ', $constraint),
            default => 'valid value',
        };
    }

    /**
     * The ini keys nexusd receives.
     *
     * @param array<string, mixed> $php normalized `PhpSettings`
     *
     * @return array<string, string>
     */
    public static function ini(array $php): array
    {
        $bool = static fn (mixed $v): string => $v ? '1' : '0';

        return [
            'memory_limit' => $php['memoryLimit'], 'upload_max_filesize' => $php['uploadMaxFilesize'], 'post_max_size' => $php['postMaxSize'],
            'max_execution_time' => (string) $php['maxExecutionTime'], 'max_input_vars' => (string) $php['maxInputVars'],
            'display_errors' => $bool($php['displayErrors']), 'error_reporting' => (string) self::ERROR_LEVELS[$php['errorReporting']], 'date.timezone' => $php['dateTimezone'],
            'opcache.enable' => $bool($php['opcache']['enabled']), 'opcache.validate_timestamps' => $bool($php['opcache']['validateTimestamps']),
            'opcache.memory_consumption' => (string) $php['opcacheMemoryConsumption'], 'session.gc_maxlifetime' => (string) $php['sessionGcMaxlifetime'],
            'allow_url_fopen' => $bool($php['allowUrlFopen']),
        ] + $php['advanced'];
    }

    /**
     * Value of a directive id in a normalized `PhpSettings` (for the form and for lock checks).
     *
     * @param array<string, mixed> $php
     */
    public static function value(array $php, string $id): mixed
    {
        if (str_starts_with($id, 'advanced.')) {
            $key = substr($id, 9);

            return $php['advanced'][$key] ?? null;
        }

        return match ($id) {
            'opcache.enabled' => $php['opcache']['enabled'],
            'opcache.validateTimestamps' => $php['opcache']['validateTimestamps'],
            default => $php[$id] ?? null,
        };
    }

    /**
     * Ids of the directives and areas whose value differs between two normalized `PhpSettings`.
     *
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     *
     * @return list<string>
     */
    public static function changed(array $old, array $new): array
    {
        $changed = [];
        foreach (array_keys(self::BASIC) as $id) {
            self::value($old, $id) === self::value($new, $id) || $changed[] = $id;
        }
        foreach (array_keys(self::ADVANCED) as $key) {
            ($old['advanced'][$key] ?? null) === ($new['advanced'][$key] ?? null) || $changed[] = 'advanced.'.$key;
        }
        $old['version'] === $new['version'] || $changed[] = 'version';
        $old['extensions'] === $new['extensions'] || $changed[] = 'extensions';
        $old['fpm'] === $new['fpm'] || $changed[] = 'fpm';
        $old['disableFunctions'] === $new['disableFunctions'] || $changed[] = 'disableFunctions';

        return $changed;
    }
}
