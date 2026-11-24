<?php

declare(strict_types=1);

namespace App\Integration;

/**
 * A read-only subset of JSONPath (RFC 9535): `$`, member names (`.name`, `['name']`), array indexes (`[0]`, `[-1]`) and wildcards (`.*`, `[*]`).
 * No recursive descent, no filters, no script expressions, no functions: a path only walks into data and can never run anything.
 */
final class JsonPath
{
    private const MAX_LENGTH = 200;

    /** @return list<array{string, string|int|null}> segments: `['key', name]`, `['index', n]`, `['all', null]`, or null when the path is not valid */
    public static function parse(string $path): ?array
    {
        if ($path === '$') {
            return [];
        }
        if (strlen($path) > self::MAX_LENGTH || !str_starts_with($path, '$')) {
            return null;
        }
        $segments = [];
        $i = 1;
        $n = strlen($path);
        while ($i < $n) {
            if ($path[$i] === '.') {
                ++$i;
                if ($i < $n && $path[$i] === '*') {
                    $segments[] = ['all', null];
                    ++$i;
                } elseif (preg_match('/\G[A-Za-z_][A-Za-z0-9_-]*/', $path, $m, 0, $i) === 1) {
                    $segments[] = ['key', $m[0]];
                    $i += strlen($m[0]);
                } else {
                    return null; // `..` (recursive descent) and everything else
                }
            } elseif ($path[$i] === '[') {
                if (preg_match('/\G\[(\*|-?\d{1,6}|\'([^\'\\\\]{1,100})\'|"([^"\\\\]{1,100})")\]/', $path, $m, 0, $i) !== 1) {
                    return null; // filters `[?()]`, slices, unions, expressions
                }
                $segments[] = match (true) {
                    $m[1] === '*' => ['all', null],
                    ctype_digit(ltrim($m[1], '-')) && !str_starts_with($m[1], "'") && !str_starts_with($m[1], '"') => ['index', (int) $m[1]],
                    default => ['key', ($m[3] ?? '') !== '' ? $m[3] : $m[2]],
                };
                $i += strlen($m[0]);
            } else {
                return null;
            }
        }

        return $segments;
    }

    public static function valid(string $path): bool
    {
        return self::parse($path) !== null;
    }

    /** True when the path can match more than one value (a wildcard) */
    public static function multiple(string $path): bool
    {
        foreach (self::parse($path) ?? [] as [$kind]) {
            if ($kind === 'all') {
                return true;
            }
        }

        return false;
    }

    /** @return list<mixed> all matches (empty: nothing found or an invalid path) */
    public static function all(string $path, mixed $data): array
    {
        $segments = self::parse($path);
        if ($segments === null) {
            return [];
        }
        $nodes = [$data];
        foreach ($segments as [$kind, $arg]) {
            $next = [];
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    continue;
                }
                if ($kind === 'key') {
                    array_key_exists((string) $arg, $node) && $next[] = $node[(string) $arg];
                } elseif ($kind === 'index') {
                    if (array_is_list($node)) {
                        $at = $arg < 0 ? count($node) + $arg : $arg;
                        array_key_exists($at, $node) && $next[] = $node[$at];
                    }
                } else {
                    array_push($next, ...array_values($node));
                }
            }
            $nodes = $next;
        }

        return $nodes;
    }

    /** The first match, or null; `$found` tells a JSON null from nothing */
    public static function first(string $path, mixed $data, ?bool &$found = null): mixed
    {
        $all = self::all($path, $data);
        $found = $all !== [];

        return $all[0] ?? null;
    }

    /**
     * Field name => value for a mapping `{name: path}`: a path with a wildcard gives the list of matches, others the first match (missing = null).
     *
     * @param array<string, string> $mapping
     *
     * @return array<string, mixed>
     */
    public static function map(array $mapping, mixed $data): array
    {
        $out = [];
        foreach ($mapping as $name => $path) {
            $out[$name] = is_string($path) ? (self::multiple($path) ? self::all($path, $data) : self::first($path, $data)) : null;
        }

        return $out;
    }
}
