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
     * @return array{enabledVersions: array<string, bool>, defaultVersion: string, autoPatch: bool, baseDisabledFunctions: list<string>, upgradeStaggerSeconds: int}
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
        ];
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
        ];
        $this->settings->setJson(self::KEY, $next);

        return $next;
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
