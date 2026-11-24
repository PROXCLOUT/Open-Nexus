<?php

declare(strict_types=1);

namespace App\Integration;

/**
 * The templating of integrations (contracts/integrations.md, section 2): logic-free. `{{ root.path | filter }}` looks data up and applies one of
 * four closed filters (`json`, `urlencode`, `default:"x"`, `truncate:N`); `{{secret:NAME}}` is substituted by a closure the caller provides. Nothing is evaluated,
 * there are no conditions or loops, and data that is substituted is never parsed again (a payload containing `{{` stays text).
 */
final class Render
{
    private const FIND = '/\{\{(.*?)\}\}/s';
    private const PLACEHOLDER = '/^\s*(secret:[a-z][a-z0-9_]{0,31}|[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z0-9_-]+)*)\s*((?:\|\s*[a-z]+(?::(?:"[^"]*"|\d{1,6}))?\s*)*)$/';
    private const FILTERS = ['json', 'urlencode', 'default', 'truncate'];
    private const MAX_TEXT = 20000;

    /**
     * Problems of the placeholders in a value: `placeholder_invalid` (syntax, unknown filter, unknown root), `secret_not_allowed`.
     *
     * @param list<string> $roots allowed first path segments
     *
     * @return list<string>
     */
    public static function problems(mixed $value, array $roots, bool $secrets = false): array
    {
        if (is_array($value)) {
            return array_values(array_unique(array_merge([], ...array_values(array_map(static fn (mixed $v) => self::problems($v, $roots, $secrets), $value)))));
        }
        if (!is_string($value) || !str_contains($value, '{{')) {
            return [];
        }
        $out = [];
        preg_match_all(self::FIND, $value, $all);
        foreach ($all[1] as $inner) {
            $parsed = self::parse($inner);
            if ($parsed === null) {
                $out[] = 'placeholder_invalid';
            } elseif (str_starts_with($parsed['path'], 'secret:')) {
                $secrets || $out[] = 'secret_not_allowed';
            } elseif (!in_array(explode('.', $parsed['path'])[0], $roots, true)) {
                $out[] = 'placeholder_invalid';
            }
        }

        return array_values(array_unique($out));
    }

    /** Names of the secrets a value references */
    public static function secretNames(mixed $value): array
    {
        if (is_array($value)) {
            return array_values(array_unique(array_merge([], ...array_values(array_map(self::secretNames(...), $value)))));
        }
        if (!is_string($value) || !str_contains($value, '{{secret:')) {
            return [];
        }
        preg_match_all('/\{\{\s*secret:([a-z][a-z0-9_]{0,31})\s*\}\}/', $value, $m);

        return array_values(array_unique($m[1]));
    }

    /**
     * @param array<string, mixed>      $context
     * @param \Closure(string):string|null $secret returns the text for `{{secret:NAME}}` (the value or `***`); null refuses secrets
     * @param bool                      $encode  URL-encodes every substituted value (paths) unless the placeholder does it itself
     */
    public static function value(mixed $value, array $context, ?\Closure $secret = null, bool $encode = false): mixed
    {
        if (is_array($value)) {
            return array_map(static fn (mixed $v) => self::value($v, $context, $secret, $encode), $value);
        }
        if (!is_string($value) || !str_contains($value, '{{')) {
            return $value;
        }
        if (preg_match('/^\s*\{\{(.*?)\}\}\s*$/s', $value, $whole) === 1 && substr_count($value, '{{') === 1 && !$encode) {
            $parsed = self::parse($whole[1]);
            if ($parsed !== null && !str_starts_with($parsed['path'], 'secret:') && $parsed['filters'] === []) {
                return self::lookup($parsed['path'], $context); // keeps the type
            }
        }

        return mb_substr((string) preg_replace_callback(self::FIND, static function (array $m) use ($context, $secret, $encode): string {
            $parsed = self::parse($m[1]);
            if ($parsed === null) {
                return '';
            }
            if (str_starts_with($parsed['path'], 'secret:')) {
                return $secret === null ? '' : $secret(substr($parsed['path'], 7));
            }
            $v = self::lookup($parsed['path'], $context);
            $encoded = false;
            foreach ($parsed['filters'] as [$name, $arg]) {
                [$v, $done] = self::filter($name, $arg, $v);
                $encoded = $encoded || $done;
            }
            $text = match (true) {
                $v === null => '',
                is_bool($v) => $v ? 'true' : 'false',
                is_scalar($v) => (string) $v,
                default => (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            };

            return $encode && !$encoded ? rawurlencode($text) : $text;
        }, $value), 0, self::MAX_TEXT);
    }

    /** @param array<string, mixed> $context */
    public static function lookup(string $path, array $context): mixed
    {
        $node = $context;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($node) || !array_key_exists($segment, $node)) {
                return null;
            }
            $node = $node[$segment];
        }

        return $node;
    }

    /** @return array{path: string, filters: list<array{string, string|null}>}|null */
    private static function parse(string $inner): ?array
    {
        if (preg_match(self::PLACEHOLDER, $inner, $m) !== 1) {
            return null;
        }
        $filters = [];
        if (trim($m[2]) !== '') {
            foreach (explode('|', ltrim(trim($m[2]), '|')) as $f) {
                preg_match('/^\s*([a-z]+)(?::(.+?))?\s*$/', $f, $fm);
                if (!in_array($fm[1] ?? '', self::FILTERS, true) || (($fm[1] === 'default' || $fm[1] === 'truncate') && !isset($fm[2]))) {
                    return null;
                }
                $filters[] = [$fm[1], isset($fm[2]) ? trim($fm[2], '"') : null];
            }
        }

        return ['path' => $m[1], 'filters' => $filters];
    }

    /** @return array{mixed, bool} value and whether the result is already URL-encoded */
    private static function filter(string $name, ?string $arg, mixed $v): array
    {
        return match ($name) {
            'json' => [json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), false],
            'urlencode' => [rawurlencode(is_scalar($v) ? (string) $v : (string) json_encode($v)), true],
            'default' => [$v === null || $v === '' ? $arg : $v, false],
            default => [is_scalar($v) ? mb_substr((string) $v, 0, (int) $arg) : $v, false],
        };
    }
}
