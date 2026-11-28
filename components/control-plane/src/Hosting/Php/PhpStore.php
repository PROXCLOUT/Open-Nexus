<?php

declare(strict_types=1);

namespace App\Hosting\Php;

use App\Api\Body;
use App\Api\ProblemException;
use App\Hosting\Runtime\RuntimeCatalog;
use App\System\Settings;

/** Operator settings for PHP: which versions customers may choose, the default, the base list of disabled functions, per-plan policy (default version, automatic patch updates, locked directives). */
final readonly class PhpStore
{
    private const KEY = 'php.settings';
    private const PLANS = 'php.plans';

    public function __construct(private Settings $settings)
    {
    }

    /**
     * @return array{enabledVersions: array<string, bool>, defaultVersion: string, autoPatch: bool, baseDisabledFunctions: list<string>, upgradeStaggerSeconds: int, directiveDefaults: array<string, string|int|bool>, defaultExtensions: list<string>}
     */
    public function get(): array
    {
        $stored = $this->settings->getJson(self::KEY) ?? [];
        $enabled = [];
        foreach (RuntimeCatalog::PHP_VERSIONS as $version => $eol) {
            $version = (string) $version;
            $enabled[$version] = $stored['enabledVersions'][$version] ?? !RuntimeCatalog::isEol('php', $version);
        }

        return [
            'enabledVersions' => $enabled,
            'defaultVersion' => $stored['defaultVersion'] ?? RuntimeCatalog::PHP_DEFAULT,
            'autoPatch' => $stored['autoPatch'] ?? true,
            'baseDisabledFunctions' => $stored['baseDisabledFunctions'] ?? PhpDirectives::BASE_DISABLED,
            'upgradeStaggerSeconds' => $stored['upgradeStaggerSeconds'] ?? 30,
            'directiveDefaults' => $stored['directiveDefaults'] ?? [],
            'defaultExtensions' => $stored['defaultExtensions'] ?? [],
        ];
    }

    /** The settings as the API returns them (`directiveDefaults` is always a JSON object) */
    public static function out(array $settings): array
    {
        $settings['directiveDefaults'] = (object) ($settings['directiveDefaults'] ?? []);

        return $settings;
    }

    /** System default of a directive: what the operator set, else the built-in value (precedence: service > system default > built-in) */
    public function directiveDefault(string $id): string|int|bool
    {
        return $this->get()['directiveDefaults'][$id] ?? PhpDirectives::builtin($id);
    }

    /**
     * @param array<string, mixed> $input the changeable fields (`PhpGlobalSettings`)
     *
     * @return array<string, mixed>
     */
    public function save(array $input): array
    {
        $b = Body::of($input);
        $current = $this->get();
        $default = $b->optionalString('defaultVersion', 1, 10) ?? $current['defaultVersion'];
        isset(RuntimeCatalog::PHP_VERSIONS[$default]) || throw ProblemException::invalid('defaultVersion', 'one of: '.implode(', ', array_keys(RuntimeCatalog::PHP_VERSIONS)));
        RuntimeCatalog::isEol('php', $default) && throw new ProblemException(422, 'runtime.version_eol', ['version' => $default]);
        ($current['enabledVersions'][$default] ?? false) || throw new ProblemException(422, 'php.version_disabled', ['version' => $default]);
        $functions = $b->optionalList('baseDisabledFunctions', 0, 200);
        $next = [
            'enabledVersions' => $current['enabledVersions'],
            'defaultVersion' => $default,
            'autoPatch' => $b->optionalBool('autoPatch') ?? $current['autoPatch'],
            'baseDisabledFunctions' => $functions === null ? $current['baseDisabledFunctions'] : PhpDirectives::functions($functions, 'baseDisabledFunctions'),
            'upgradeStaggerSeconds' => $b->optionalInt('upgradeStaggerSeconds', 0, 600) ?? $current['upgradeStaggerSeconds'],
            'directiveDefaults' => $b->has('directiveDefaults') ? $this->directiveDefaults($b->optionalObject('directiveDefaults') ?? []) : $current['directiveDefaults'],
            'defaultExtensions' => $b->has('defaultExtensions') ? $this->extensions($b->optionalList('defaultExtensions', 0, 64) ?? []) : $current['defaultExtensions'],
        ];
        $this->settings->setJson(self::KEY, $next);

        return $next;
    }

    /**
     * @param array<string, mixed> $raw directive id => value; only ids of the allowlist, a value equal to the built-in one is not stored
     *
     * @return array<string, string|int|bool>
     */
    private function directiveDefaults(array $raw): array
    {
        $out = [];
        foreach ($raw as $id => $value) {
            in_array($id, PhpDirectives::ids(), true) || throw new ProblemException(422, 'php.directive_forbidden', ['directive' => mb_substr((string) $id, 0, 60)]);
            $normalized = PhpDirectives::normalizeDefault($id, $value, 'directiveDefaults.'.$id);
            $normalized === PhpDirectives::builtin($id) || $out[$id] = $normalized;
        }
        ksort($out);

        return $out;
    }

    /**
     * @param list<mixed> $raw
     *
     * @return list<string>
     */
    private function extensions(array $raw): array
    {
        $out = [];
        foreach ($raw as $extension) {
            is_string($extension) && in_array($extension, RuntimeCatalog::PHP_EXTENSIONS, true) || throw new ProblemException(422, 'runtime.extension_forbidden', ['extension' => is_string($extension) ? mb_substr($extension, 0, 40) : '']);
            $out[$extension] = $extension;
        }
        $list = array_values($out);
        sort($list);

        return $list;
    }

    public function isEnabled(string $version): bool
    {
        return $this->get()['enabledVersions'][$version] ?? false;
    }

    public function setEnabled(string $version, bool $enabled): void
    {
        isset(RuntimeCatalog::PHP_VERSIONS[$version]) || throw ProblemException::notFound('runtime.version_unavailable');
        $current = $this->get();
        $enabled || $current['defaultVersion'] !== $version || throw ProblemException::conflict('php.default_cannot_be_disabled', ['version' => $version]);
        $enabled && RuntimeCatalog::isEol('php', $version) && throw new ProblemException(422, 'runtime.version_eol', ['version' => $version]);
        $current['enabledVersions'][$version] = $enabled;
        $this->settings->setJson(self::KEY, $current);
    }

    /**
     * @return array{planId: string, defaultVersion: string|null, autoPatch: bool|null, locked: list<array{key: string, reason: string}>}
     */
    public function plan(string $planId): array
    {
        $stored = ($this->settings->getJson(self::PLANS) ?? [])[$planId] ?? [];

        return ['planId' => $planId, 'defaultVersion' => $stored['defaultVersion'] ?? null, 'autoPatch' => $stored['autoPatch'] ?? null, 'locked' => $stored['locked'] ?? []];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{planId: string, defaultVersion: string|null, autoPatch: bool|null, locked: list<array{key: string, reason: string}>}
     */
    public function savePlan(string $planId, array $input): array
    {
        $b = Body::of($input);
        $default = $b->has('defaultVersion') ? $b->optionalString('defaultVersion', 1, 10) : null;
        if ($default !== null) {
            isset(RuntimeCatalog::PHP_VERSIONS[$default]) || throw ProblemException::invalid('defaultVersion', 'one of: '.implode(', ', array_keys(RuntimeCatalog::PHP_VERSIONS)));
            $this->isEnabled($default) || throw new ProblemException(422, 'php.version_disabled', ['version' => $default]);
        }
        $locked = [];
        foreach ($b->optionalList('locked', 0, 100) ?? [] as $i => $item) {
            $row = is_array($item) ? Body::of($item) : throw ProblemException::invalid("locked.{$i}", 'object');
            $key = $row->string('key', 1, 60);
            in_array($key, PhpDirectives::lockable(), true) || throw ProblemException::invalid("locked.{$i}.key", 'a directive of the PHP settings');
            $locked[$key] = ['key' => $key, 'reason' => $row->string('reason', 3, 200)];
        }
        $plans = $this->settings->getJson(self::PLANS) ?? [];
        $plans[$planId] = ['defaultVersion' => $default, 'autoPatch' => $b->has('autoPatch') ? $b->optionalBool('autoPatch') : null, 'locked' => array_values($locked)];
        $this->settings->setJson(self::PLANS, $plans);

        return $this->plan($planId);
    }

    /** Automatic patch updates for a plan: the plan's own switch, else the server's (default on) */
    public function autoPatch(string $planId): bool
    {
        return $this->plan($planId)['autoPatch'] ?? $this->get()['autoPatch'];
    }

    public function defaultVersion(string $planId): string
    {
        return $this->plan($planId)['defaultVersion'] ?? $this->get()['defaultVersion'];
    }
}
