<?php

declare(strict_types=1);

namespace App\Automation;

/**
 * The only templating of automations: `{{ trigger.params.serviceId }}` and `{{ steps.<id>.output.<path> }}` are looked up in the data of
 * the run, nothing is evaluated. A value that is only one placeholder keeps its type, otherwise text is substituted (arrays as JSON).
 * Unknown paths give null (empty text). `{{secret:NAME}}` is not available (no secret store yet) and is refused when saving.
 */
final class Template
{
    public const ROOTS = ['trigger', 'steps', 'automation', 'run'];
    private const PLACEHOLDER = '/\{\{\s*([A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z0-9_-]+)*)\s*\}\}/';
    private const MAX_TEXT = 5000;

    /** @param array<string, mixed> $context roots: trigger, steps, automation, run */
    public static function resolve(mixed $value, array $context): mixed
    {
        if (is_array($value)) {
            return array_map(static fn (mixed $v) => self::resolve($v, $context), $value);
        }
        if (!is_string($value) || !str_contains($value, '{{')) {
            return $value;
        }
        if (preg_match('/^\s*\{\{\s*([A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z0-9_-]+)*)\s*\}\}\s*$/', $value, $m) === 1) {
            return self::lookup($m[1], $context);
        }

        return (string) preg_replace_callback(self::PLACEHOLDER, static function (array $m) use ($context): string {
            $v = self::lookup($m[1], $context);

            return match (true) {
                $v === null => '',
                is_bool($v) => $v ? 'true' : 'false',
                is_scalar($v) => mb_substr((string) $v, 0, self::MAX_TEXT),
                default => mb_substr((string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, self::MAX_TEXT),
            };
        }, $value);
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

    /**
     * Problems with the placeholders of a value, for the validator: unknown roots and secret references.
     *
     * @return list<string> reasons: `secret_unsupported`, `placeholder_unknown`
     */
    public static function problems(mixed $value): array
    {
        if (is_array($value)) {
            return array_values(array_unique(array_merge([], ...array_values(array_map(self::problems(...), $value)))));
        }
        if (!is_string($value) || !str_contains($value, '{{')) {
            return [];
        }
        $out = [];
        preg_match_all('/\{\{(.*?)\}\}/s', $value, $all);
        foreach ($all[1] as $inner) {
            $inner = trim($inner);
            if (str_starts_with($inner, 'secret:')) {
                $out[] = 'secret_unsupported';
            } elseif (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)(?:\.[A-Za-z0-9_-]+)*$/', $inner, $m) !== 1 || !in_array($m[1], self::ROOTS, true)) {
                $out[] = 'placeholder_unknown';
            }
        }

        return array_values(array_unique($out));
    }
}
