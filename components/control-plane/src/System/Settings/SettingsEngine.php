<?php

declare(strict_types=1);

namespace App\System\Settings;

use App\Api\ProblemException;
use App\Security\Secrets;
use App\System\Settings as Store;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Generic settings sections (`/system/settings*`): defaults from the field definitions, one JSON tree per section with `version`
 * (optimistic locking), validation per field type, secrets encrypted at rest and write-only (`<name>Set` on read).
 * Sections come from `SettingsSectionProvider`s, so other areas store their settings here without own endpoints.
 */
final class SettingsEngine
{
    public const CAPABILITY = 'settings.manage';
    private const TIME = '/^([01]\d|2[0-3]):[0-5]\d$/';
    private const HOST = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/';

    /** @var array<string, array{key: string, fields: list<array<string, mixed>>, capability?: string}>|null */
    private ?array $sections = null;

    /** @param iterable<SettingsSectionProvider> $providers */
    public function __construct(#[AutowireIterator('app.settings_section')] private readonly iterable $providers, private readonly Store $store, private readonly Secrets $secrets)
    {
    }

    /** @return array<string, array{key: string, fields: list<array<string, mixed>>, capability?: string}> */
    public function sections(): array
    {
        if ($this->sections === null) {
            $this->sections = [];
            foreach ($this->providers as $provider) {
                $this->sections = [...$this->sections, ...$provider->sections()];
            }
        }

        return $this->sections;
    }

    public function has(string $section): bool
    {
        return isset($this->sections()[$section]);
    }

    /** @return array<string, mixed> `SettingsSection` of the API: defaults merged with stored values, secrets as `…Set` */
    public function read(string $section): array
    {
        $def = $this->definition($section);
        $stored = $this->stored($def);
        $tree = ['version' => (int) ($stored['version'] ?? 0)];
        foreach ($def['fields'] as $field) {
            $raw = self::get($stored, $field['path']);
            if (!empty($field['secret'])) {
                $parts = explode('.', $field['path']);
                $last = array_pop($parts);
                self::put($tree, implode('.', [...$parts, $last.'Set']), $raw !== null && $raw !== '');
                continue;
            }
            self::put($tree, $field['path'], $raw ?? $field['default'] ?? null);
        }

        return $tree;
    }

    /** One value for the code that uses a setting; secrets decrypted; the default when unset. */
    public function value(string $section, string $path): mixed
    {
        $def = $this->definition($section);
        foreach ($def['fields'] as $field) {
            if ($field['path'] === $path) {
                $raw = self::get($this->stored($def), $path);
                if (!empty($field['secret'])) {
                    return $raw === null || $raw === '' ? null : $this->secrets->decrypt((string) $raw);
                }

                return $raw ?? $field['default'] ?? null;
            }
        }
        throw new \LogicException("Unknown setting {$section}.{$path}");
    }

    /**
     * JSON merge patch of the leaf fields. `null` = default. An empty string on a secret deletes it.
     *
     * @param array<string, mixed> $changes
     *
     * @return array{section: array<string, mixed>, fields: list<string>, before: array<string, mixed>, after: array<string, mixed>}
     *
     * @throws ProblemException 404, 409 settings.version_conflict, 422 settings.invalid
     */
    public function patch(string $section, int $version, array $changes): array
    {
        $def = $this->definition($section);
        $stored = $this->stored($def);
        $current = (int) ($stored['version'] ?? 0);
        $version === $current || throw ProblemException::conflict('settings.version_conflict');
        $byPath = array_column($def['fields'], null, 'path');
        $flat = [];
        $this->flatten($changes, '', $byPath, $flat);

        $before = [];
        $after = [];
        $fields = [];
        foreach ($flat as $path => $value) {
            $field = $byPath[$path];
            $old = self::get($stored, $path);
            if (!empty($field['secret'])) {
                $new = $value === null || $value === '' ? null : $this->secrets->encrypt($this->checked($field, $value));
                $same = $new === null && ($old === null || $old === '');
                $shown = [$old !== null && $old !== '' ? '***' : null, $new !== null ? '***' : null];
            } else {
                $new = $value === null ? null : $this->checked($field, $value);
                $same = json_encode($new ?? $field['default'] ?? null) === json_encode($old ?? $field['default'] ?? null);
                $shown = [$old ?? $field['default'] ?? null, $new ?? $field['default'] ?? null];
            }
            self::put($stored, $path, $new);
            if (!$same) {
                $fields[] = $path;
                [$before[$path], $after[$path]] = $shown;
            }
        }
        $stored = self::prune($stored);
        $stored['version'] = $current + 1;
        $this->store->setJson($def['key'], $stored);

        return ['section' => $this->read($section), 'fields' => $fields, 'before' => $before, 'after' => $after];
    }

    /**
     * Description of all sections for generic forms (`SettingsSchema`).
     *
     * @return array<string, mixed>
     */
    public function schema(): array
    {
        $sections = [];
        foreach ($this->sections() as $id => $def) {
            $fields = [];
            foreach ($def['fields'] as $f) {
                $base = "settings.{$id}.{$f['path']}";
                $field = ['path' => $f['path'], 'type' => $f['type'], 'labelKey' => "{$base}.label", 'hintKey' => "{$base}.hint", 'helpKey' => "{$base}.help", 'exampleKey' => "{$base}.example"];
                foreach (['secret', 'reauth'] as $flag) {
                    !empty($f[$flag]) && $field[$flag] = true;
                }
                isset($f['appliesTo']) && $field['appliesTo'] = $f['appliesTo'];
                isset($f['dependsOn']) && $field['dependsOn'] = $f['dependsOn'];
                ($f['default'] ?? null) !== null && $field['default'] = $f['default'];
                isset($f['min']) && $field['min'] = $f['min'];
                isset($f['max']) && $field['max'] = $f['max'];
                isset($f['pattern']) && $field['pattern'] = $f['pattern'];
                if ($f['type'] === 'enum') {
                    $field['options'] = array_map(static fn (string $o) => ['value' => $o, 'labelKey' => "{$base}.option.{$o}"], $f['options'] ?? []);
                }
                $fields[] = $field;
            }
            $sections[] = [
                'id' => $id, 'titleKey' => "settings.{$id}.title", 'hintKey' => "settings.{$id}.hint", 'helpKey' => "settings.{$id}.help",
                'capability' => $def['capability'] ?? self::CAPABILITY, 'sensitive' => array_any($def['fields'], static fn (array $f) => !empty($f['reauth'])), 'fields' => $fields,
            ];
        }

        return ['sections' => $sections];
    }

    /** @return array{key: string, fields: list<array<string, mixed>>, capability?: string} */
    private function definition(string $section): array
    {
        return $this->sections()[$section] ?? throw ProblemException::notFound('settings.section_not_found');
    }

    /**
     * @param array{key: string} $def
     *
     * @return array<string, mixed>
     */
    private function stored(array $def): array
    {
        try {
            return $this->store->getJson($def['key']) ?? [];
        } catch (\JsonException) {
            return [];
        }
    }

    /**
     * @param array<string, mixed>                $changes
     * @param array<string, array<string, mixed>> $byPath
     * @param array<string, mixed>                $flat
     */
    private function flatten(array $changes, string $prefix, array $byPath, array &$flat): void
    {
        foreach ($changes as $key => $value) {
            $path = $prefix.$key;
            if ($path === 'version') {
                continue; // read-only, ignored
            }
            $isGroup = array_any(array_keys($byPath), static fn (string $p) => str_starts_with($p, $path.'.'));
            if (isset($byPath[$path])) {
                $flat[$path] = $value;
            } elseif ($isGroup && is_array($value) && !array_is_list($value)) {
                $this->flatten($value, $path.'.', $byPath, $flat);
            } elseif ($isGroup && $value === null) {
                foreach (array_keys($byPath) as $p) {
                    str_starts_with($p, $path.'.') && $flat[$p] = null;
                }
            } else {
                throw $this->invalid($path, 'unknown');
            }
        }
    }

    /** @param array<string, mixed> $field */
    private function checked(array $field, mixed $value): mixed
    {
        $path = (string) $field['path'];
        switch ($field['type']) {
            case 'boolean':
                is_bool($value) || throw $this->invalid($path, 'boolean');
                break;
            case 'integer':
                is_int($value) || throw $this->invalid($path, 'integer');
                break;
            case 'number':
                is_int($value) || is_float($value) || throw $this->invalid($path, 'number');
                break;
            case 'enum':
            case 'locale':
                is_string($value) && in_array($value, $field['options'] ?? [], true) || throw $this->invalid($path, 'one of: '.implode(', ', $field['options'] ?? []));
                break;
            case 'time':
                is_string($value) && preg_match(self::TIME, $value) === 1 || throw $this->invalid($path, 'HH:MM');
                break;
            case 'timezone':
                is_string($value) && in_array($value, \DateTimeZone::listIdentifiers(), true) || throw $this->invalid($path, 'IANA timezone');
                break;
            case 'email':
                is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false || throw $this->invalid($path, 'email');
                break;
            case 'url':
                is_string($value) && preg_match('#^https://\S+$#i', $value) === 1 || throw $this->invalid($path, 'https URL');
                break;
            case 'color':
                is_string($value) && preg_match('/^#[0-9A-Fa-f]{6}$/', $value) === 1 || throw $this->invalid($path, 'color #RRGGBB');
                self::contrast($value) >= 3.0 || throw $this->invalid($path, 'contrast');
                break;
            case 'hostname':
                is_string($value) && strlen($value) <= 253 && preg_match(self::HOST, $value) === 1 || throw $this->invalid($path, 'hostname');
                break;
            case 'list':
                is_array($value) && array_is_list($value) && !array_any($value, static fn ($v) => !is_string($v)) || throw $this->invalid($path, 'list of strings');
                break;
            case 'cidr_list':
                is_array($value) && array_is_list($value) || throw $this->invalid($path, 'list of IP addresses or CIDR ranges');
                foreach ($value as $entry) {
                    is_string($entry) && self::cidr($entry) || throw $this->invalid($path, 'IP address or CIDR range');
                }
                break;
            case 'object_list':
                is_array($value) && array_is_list($value) && !array_any($value, static fn ($v) => !is_array($v)) || throw $this->invalid($path, 'list of objects');
                break;
            case 'secret':
            case 'string':
            case 'text':
                is_string($value) || throw $this->invalid($path, 'string');
                break;
            default:
                throw $this->invalid($path, 'unsupported');
        }
        if (is_int($value) || is_float($value)) {
            $min = $field['min'] ?? null;
            $max = $field['max'] ?? null;
            ($min === null || $value >= $min) && ($max === null || $value <= $max) || throw $this->invalid($path, 'range '.($min ?? '…').'..'.($max ?? '…'));
        }
        if (is_string($value)) {
            isset($field['maxLength']) && mb_strlen($value) > $field['maxLength'] && throw $this->invalid($path, 'max length '.$field['maxLength']);
            isset($field['minLength']) && mb_strlen($value) < $field['minLength'] && throw $this->invalid($path, 'min length '.$field['minLength']);
            if (isset($field['pattern']) && in_array($field['type'], ['string', 'text'], true) && preg_match('~'.str_replace('~', '\~', $field['pattern']).'~', $value) !== 1) {
                throw $this->invalid($path, 'format');
            }
        }
        if (is_array($value) && isset($field['maxItems']) && count($value) > $field['maxItems']) {
            throw $this->invalid($path, 'max items '.$field['maxItems']);
        }

        return $value;
    }

    private static function cidr(string $entry): bool
    {
        [$ip, $bits] = array_pad(explode('/', $entry, 2), 2, null);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        return $bits === null || (ctype_digit($bits) && (int) $bits <= (str_contains($ip, ':') ? 128 : 32));
    }

    /** WCAG contrast of the colour against white; 3:1 is the floor for large text and interface parts. */
    private static function contrast(string $hex): float
    {
        $lin = static fn (int $c): float => ($c / 255) <= 0.03928 ? ($c / 255) / 12.92 : ((($c / 255) + 0.055) / 1.055) ** 2.4;
        $l = 0.2126 * $lin((int) hexdec(substr($hex, 1, 2))) + 0.7152 * $lin((int) hexdec(substr($hex, 3, 2))) + 0.0722 * $lin((int) hexdec(substr($hex, 5, 2)));

        return 1.05 / ($l + 0.05);
    }

    private function invalid(string $field, string $reason): ProblemException
    {
        return new ProblemException(422, 'settings.invalid', ['field' => $field, 'reason' => $reason]);
    }

    /** @param array<string, mixed> $tree */
    private static function get(array $tree, string $path): mixed
    {
        $cur = $tree;
        foreach (explode('.', $path) as $part) {
            if (!is_array($cur) || !array_key_exists($part, $cur)) {
                return null;
            }
            $cur = $cur[$part];
        }

        return $cur;
    }

    /** @param array<string, mixed> $tree */
    private static function put(array &$tree, string $path, mixed $value): void
    {
        $parts = explode('.', $path);
        $last = array_pop($parts);
        $cur = &$tree;
        foreach ($parts as $part) {
            isset($cur[$part]) && is_array($cur[$part]) || $cur[$part] = [];
            $cur = &$cur[$part];
        }
        $cur[$last] = $value;
    }

    /**
     * @param array<string, mixed> $tree
     *
     * @return array<string, mixed> without nulls and empty groups (null = "use the default")
     */
    private static function prune(array $tree): array
    {
        foreach ($tree as $key => $value) {
            if (is_array($value) && !array_is_list($value)) {
                $tree[$key] = self::prune($value) ?: null;
            }
        }

        return array_filter($tree, static fn ($v) => $v !== null);
    }
}
