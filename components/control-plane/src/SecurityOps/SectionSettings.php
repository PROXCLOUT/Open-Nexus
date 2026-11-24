<?php

declare(strict_types=1);

namespace App\SecurityOps;

use App\Api\ProblemException;
use App\System\Settings;

/**
 * One settings section of the security stack (`waf`, `intrusionPrevention`, `malware`), stored as one JSON value `settings.<section>`
 * (`{version, ...overrides}`; defaults come from the contract schema and are never stored). The same data the settings hub shows under
 * `/system/settings/<section>`. Merge patch: `null` resets a field to its default, unknown fields are `422 settings.invalid`.
 *
 * Rules per dotted path: `['int', min, max]`, `['number', min, max]`, `['bool']`, `['enum', [..]]`, `['string', maxLength]` (nullable), `['list', Closure(mixed): bool, maxItems]`
 * and `['readonly']` (accepted and ignored, like `version`). Paths of a nested object are listed individually (`anomalyThreshold.inbound`).
 */
final class SectionSettings
{
    /**
     * @param array<string, mixed>                $defaults nested defaults (also fix the object structure)
     * @param array<string, list<mixed>>          $rules
     * @param list<string>                        $writeOnly paths that are stored but never returned (their `…Set` flag is the caller's job)
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly string $section,
        private readonly array $defaults,
        private readonly array $rules,
        private readonly array $writeOnly = [],
        private readonly ?\App\Security\Secrets $secrets = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function get(): array
    {
        $stored = $this->stored();
        $merged = self::merge($this->defaults, $stored);
        $merged['version'] = (int) ($stored['version'] ?? 0);
        foreach ($this->writeOnly as $path) {
            self::unsetPath($merged, $path);
        }

        return $merged;
    }

    /** Stored value including write-only fields (for the engine configuration, never for responses). */
    public function raw(string $path, mixed $default = null): mixed
    {
        $value = self::merge($this->defaults, $this->stored());
        foreach (explode('.', $path) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }

        return $this->reveal($path, $value);
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed> the section after the change
     *
     * @throws ProblemException 409 settings.version_conflict, 422 settings.invalid
     */
    public function patch(int $version, array $changes): array
    {
        $stored = $this->stored();
        $version === (int) ($stored['version'] ?? 0) || throw ProblemException::conflict('settings.version_conflict');
        foreach (self::flatten($changes) as $path => $value) {
            $rule = $this->rules[$path] ?? throw $this->invalid($path, 'unknown');
            if ($rule[0] === 'readonly') {
                continue;
            }
            if ($value === null) {
                self::unsetPath($stored, $path);
                continue;
            }
            self::setPath($stored, $path, $this->conceal($path, $this->check($path, $rule, $value)));
        }
        $stored['version'] = (int) ($stored['version'] ?? 0) + 1;
        $this->settings->setJson('settings.'.$this->section, $stored);

        return $this->get();
    }

    /** Store a value outside the contract fields (e.g. internal state of a section) without a version change. */
    public function put(string $path, mixed $value): void
    {
        $stored = $this->stored();
        self::setPath($stored, $path, $value);
        $this->settings->setJson('settings.'.$this->section, $stored);
    }

    /** Write-only values are stored encrypted (same format as the settings engine), never in plain text. */
    private function conceal(string $path, mixed $value): mixed
    {
        return $this->secrets !== null && in_array($path, $this->writeOnly, true) && is_string($value) && $value !== '' ? $this->secrets->encrypt($value) : $value;
    }

    private function reveal(string $path, mixed $value): mixed
    {
        if ($this->secrets === null || !in_array($path, $this->writeOnly, true) || !is_string($value) || $value === '') {
            return $value;
        }
        try {
            return $this->secrets->decrypt($value);
        } catch (\RuntimeException) {
            return ''; // undecryptable (APP_SECRET changed or legacy plain text): treat as unset, never hand out ciphertext
        }
    }

    /** @return array<string, mixed> */
    private function stored(): array
    {
        try {
            return $this->settings->getJson('settings.'.$this->section) ?? [];
        } catch (\JsonException) {
            return [];
        }
    }

    /** @param list<mixed> $rule */
    private function check(string $path, array $rule, mixed $value): mixed
    {
        switch ($rule[0]) {
            case 'int':
                is_int($value) && $value >= $rule[1] && $value <= $rule[2] || throw $this->invalid($path, "integer {$rule[1]}..{$rule[2]}");

                return $value;
            case 'number':
                (is_int($value) || is_float($value)) && $value >= $rule[1] && $value <= $rule[2] || throw $this->invalid($path, "number {$rule[1]}..{$rule[2]}");

                return $value;
            case 'bool':
                is_bool($value) || throw $this->invalid($path, 'boolean');

                return $value;
            case 'enum':
                in_array($value, $rule[1], true) || throw $this->invalid($path, 'one of '.implode(', ', $rule[1]));

                return $value;
            case 'string':
                is_string($value) && mb_strlen($value) <= $rule[1] || throw $this->invalid($path, "string up to {$rule[1]}");

                return $value;
            case 'list':
                is_array($value) && array_is_list($value) && count($value) <= $rule[2] || throw $this->invalid($path, "list up to {$rule[2]}");
                foreach ($value as $item) {
                    $rule[1]($item) || throw $this->invalid($path, 'invalid item');
                }

                return $value;
        }
        throw $this->invalid($path, 'unknown');
    }

    private function invalid(string $field, string $reason): ProblemException
    {
        return new ProblemException(422, 'settings.invalid', ['field' => $field, 'reason' => $reason]);
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed> dotted path => value; arrays that are lists or empty are leaves
     */
    private function flatten(array $changes, string $prefix = ''): array
    {
        $out = [];
        foreach ($changes as $key => $value) {
            $path = $prefix.$key;
            if (is_array($value) && $value !== [] && !array_is_list($value) && !isset($this->rules[$path])) {
                $out += $this->flatten($value, $path.'.');
            } else {
                $out[$path] = $value;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $over
     *
     * @return array<string, mixed>
     */
    private static function merge(array $base, array $over): array
    {
        foreach ($over as $key => $value) {
            $base[$key] = is_array($value) && !array_is_list($value) && isset($base[$key]) && is_array($base[$key]) ? self::merge($base[$key], $value) : $value;
        }

        return $base;
    }

    /** @param array<string, mixed> $into */
    private static function setPath(array &$into, string $path, mixed $value): void
    {
        $parts = explode('.', $path);
        $last = array_pop($parts);
        $node = &$into;
        foreach ($parts as $part) {
            if (!isset($node[$part]) || !is_array($node[$part])) {
                $node[$part] = [];
            }
            $node = &$node[$part];
        }
        $node[$last] = $value;
    }

    /** @param array<string, mixed> $from */
    private static function unsetPath(array &$from, string $path): void
    {
        $parts = explode('.', $path);
        $last = array_pop($parts);
        $node = &$from;
        foreach ($parts as $part) {
            if (!isset($node[$part]) || !is_array($node[$part])) {
                return;
            }
            $node = &$node[$part];
        }
        unset($node[$last]);
    }
}
