<?php

declare(strict_types=1);

namespace App\Integration;

/**
 * A small, safe JSON Schema checker for payloads and action inputs: `type`, `required`, `properties`, `additionalProperties: false`, `enum`, `const`,
 * `minLength`/`maxLength`, `pattern` (bounded), `minimum`/`maximum`, `items`, `minItems`/`maxItems`, `oneOf`/`anyOf`. `$ref` and anything else is rejected when saving
 * (`supported()`), so a schema can never pull in a document from outside.
 */
final class Schema
{
    private const KEYWORDS = ['type', 'required', 'properties', 'additionalProperties', 'enum', 'const', 'minLength', 'maxLength', 'pattern', 'minimum', 'maximum', 'items', 'minItems', 'maxItems', 'oneOf', 'anyOf', 'description', 'title', 'default', 'examples', '$schema', 'format'];
    private const MAX_DEPTH = 8;

    /** @param array<string, mixed> $schema */
    public static function supported(array $schema, int $depth = 0): bool
    {
        if ($depth > self::MAX_DEPTH) {
            return false;
        }
        foreach ($schema as $keyword => $v) {
            if (!in_array($keyword, self::KEYWORDS, true)) {
                return false;
            }
            if ($keyword === 'properties' && (!is_array($v) || array_filter($v, static fn ($s) => !is_array($s) || !self::supported($s, $depth + 1)) !== [])) {
                return false;
            }
            if ($keyword === 'items' && (!is_array($v) || !self::supported($v, $depth + 1))) {
                return false;
            }
            if (in_array($keyword, ['oneOf', 'anyOf'], true) && (!is_array($v) || array_filter($v, static fn ($s) => !is_array($s) || !self::supported($s, $depth + 1)) !== [])) {
                return false;
            }
            if ($keyword === 'pattern' && (!is_string($v) || strlen($v) > 200 || @preg_match('/'.str_replace('/', '\/', $v).'/u', '') === false)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return list<string> JSON pointers of the violations (empty: valid)
     */
    public static function violations(array $schema, mixed $data, string $at = ''): array
    {
        $out = [];
        if (isset($schema['type']) && !self::typeMatches($schema['type'], $data)) {
            return [$at === '' ? '/' : $at];
        }
        if (isset($schema['enum']) && is_array($schema['enum']) && !in_array($data, $schema['enum'], true)) {
            $out[] = $at === '' ? '/' : $at;
        }
        if (array_key_exists('const', $schema) && $data !== $schema['const']) {
            $out[] = $at === '' ? '/' : $at;
        }
        if (is_string($data)) {
            isset($schema['minLength']) && mb_strlen($data) < (int) $schema['minLength'] && $out[] = $at === '' ? '/' : $at;
            isset($schema['maxLength']) && mb_strlen($data) > (int) $schema['maxLength'] && $out[] = $at === '' ? '/' : $at;
            isset($schema['pattern']) && is_string($schema['pattern']) && @preg_match('/'.str_replace('/', '\/', $schema['pattern']).'/u', mb_substr($data, 0, 2000)) !== 1 && $out[] = $at === '' ? '/' : $at;
        }
        if (is_int($data) || is_float($data)) {
            isset($schema['minimum']) && $data < $schema['minimum'] && $out[] = $at === '' ? '/' : $at;
            isset($schema['maximum']) && $data > $schema['maximum'] && $out[] = $at === '' ? '/' : $at;
        }
        $emptyObject = $data === [] && (isset($schema['required']) || isset($schema['properties']) || ($schema['type'] ?? null) === 'object');
        if (is_array($data) && array_is_list($data) && !$emptyObject) {
            isset($schema['minItems']) && count($data) < (int) $schema['minItems'] && $out[] = $at === '' ? '/' : $at;
            isset($schema['maxItems']) && count($data) > (int) $schema['maxItems'] && $out[] = $at === '' ? '/' : $at;
            if (isset($schema['items']) && is_array($schema['items'])) {
                foreach (array_slice($data, 0, 200) as $i => $item) {
                    array_push($out, ...self::violations($schema['items'], $item, $at.'/'.$i));
                }
            }
        } elseif (is_array($data)) {
            foreach ((array) ($schema['required'] ?? []) as $name) {
                is_string($name) && !array_key_exists($name, $data) && $out[] = $at.'/'.$name;
            }
            $props = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
            foreach ($props as $name => $sub) {
                array_key_exists($name, $data) && is_array($sub) && array_push($out, ...self::violations($sub, $data[$name], $at.'/'.$name));
            }
            if (($schema['additionalProperties'] ?? true) === false) {
                foreach (array_diff(array_keys($data), array_keys($props)) as $extra) {
                    $out[] = $at.'/'.$extra;
                }
            }
        }
        foreach (['anyOf', 'oneOf'] as $combo) {
            if (isset($schema[$combo]) && is_array($schema[$combo])) {
                $matches = count(array_filter($schema[$combo], static fn ($s) => is_array($s) && self::violations($s, $data, $at) === []));
                ($combo === 'anyOf' ? $matches < 1 : $matches !== 1) && $out[] = $at === '' ? '/' : $at;
            }
        }

        return array_values(array_unique($out));
    }

    private static function typeMatches(mixed $type, mixed $data): bool
    {
        foreach ((array) $type as $t) {
            $ok = match ($t) {
                'object' => is_array($data) && !array_is_list($data) || $data === [],
                'array' => is_array($data) && array_is_list($data),
                'string' => is_string($data),
                'integer' => is_int($data),
                'number' => is_int($data) || is_float($data),
                'boolean' => is_bool($data),
                'null' => $data === null,
                default => false,
            };
            if ($ok) {
                return true;
            }
        }

        return false;
    }
}
