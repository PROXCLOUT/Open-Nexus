<?php

declare(strict_types=1);

namespace App\Module;

use App\Api\ProblemException;
use App\System\Settings;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Module switches (HP-10, operator decision 2026-12-06): one simple mechanism to switch whole areas off, enforced on the server.
 *
 * A disabled module answers its API routes with `404 module.disabled` (`ModuleGate`), its background jobs and tick commands do nothing, and
 * where an operation family belongs to exactly one module (`wp.*`, `ai.*`) the nexusd client refuses it. Switching a module off never deletes
 * data; switching it on again finds everything as it was. The state is one JSON object in `system_settings` (`modules`: id => bool); a module
 * without an entry has its default. Existing installations: the migration `Version20270101000100` stores `true` for a default-off module
 * that already holds data, so nothing that is in use disappears on update.
 */
final class Modules
{
    public const MAIL = 'mail';
    public const CONTAINERS = 'containers';
    public const MONITORING = 'monitoring';
    public const AI = 'ai';
    public const INTEGRATIONS = 'integrations';
    public const BILLING = 'billing';
    public const WORDPRESS = 'wordpress';
    public const DNS = 'dns';
    public const STACKS = 'stacks';

    /** id => default of a NEW installation. On: the everyday core. Off: billing, WordPress management and the own name server (explicit operator action). */
    public const DEFAULTS = [
        self::MAIL => true,
        self::CONTAINERS => true,
        self::MONITORING => true,
        self::AI => true,
        self::INTEGRATIONS => true,
        self::BILLING => false,
        self::WORDPRESS => false,
        self::DNS => false,
        self::STACKS => false, // ADR-0030: own compose stacks of the operator, an explicit decision
    ];

    /** Namespace prefix of the controllers => module (the API routes of the module) */
    private const CONTROLLERS = [
        'App\\Hosting\\Mail\\' => self::MAIL,
        'App\\Hosting\\Ports\\' => self::CONTAINERS,
        'App\\Store\\Image\\' => self::CONTAINERS,
        'App\\Monitoring\\' => self::MONITORING,
        'App\\Ai\\' => self::AI,
        'App\\Integration\\' => self::INTEGRATIONS,
        'App\\Automation\\' => self::INTEGRATIONS,
        'App\\Billing\\' => self::BILLING,
        'App\\Wordpress\\' => self::WORDPRESS,
        'App\\Hosting\\Dns\\' => self::DNS,
        'App\\Stack\\' => self::STACKS,
    ];

    /** Job type prefix => module (the jobs of a disabled module fail with `module.disabled`, they never run) */
    private const JOBS = [
        'mail.' => self::MAIL,
        'monitor.' => self::MONITORING,
        'ai.' => self::AI,
        'integration.' => self::INTEGRATIONS,
        'automation.' => self::INTEGRATIONS,
        'service_account.' => self::INTEGRATIONS,
        'billing.' => self::BILLING,
        'wordpress.' => self::WORDPRESS,
        'dns.' => self::DNS,
        'stacks.' => self::STACKS, // not `stack.`: the install jobs of store stacks (`stack.install`) belong to the store
    ];

    /** nexusd operation prefix => module, only for families that belong to exactly one module */
    private const OPS = [
        'wp.' => self::WORDPRESS,
        'ai.' => self::AI,
        'stack.' => self::STACKS,
    ];

    public function __construct(
        private readonly Settings $settings,
        /** Tests and development: every module on unless stored otherwise */
        #[Autowire('%nexus.modules.all_on%')]
        private readonly bool $allOn = false,
    ) {
    }

    /** @return list<string> */
    public static function ids(): array
    {
        return array_keys(self::DEFAULTS);
    }

    public static function exists(string $id): bool
    {
        return array_key_exists($id, self::DEFAULTS);
    }

    public function enabled(string $id): bool
    {
        return ($this->stored()[$id] ?? ($this->allOn || (self::DEFAULTS[$id] ?? false))) === true;
    }

    /** @return array<string, bool> id => enabled, in the order of {@see self::DEFAULTS} */
    public function states(): array
    {
        $states = [];
        foreach (self::ids() as $id) {
            $states[$id] = $this->enabled($id);
        }

        return $states;
    }

    /** @throws ProblemException 404 module.disabled */
    public function require(string $id): void
    {
        $this->enabled($id) || throw self::disabled($id);
    }

    public static function disabled(string $id): ProblemException
    {
        return new ProblemException(404, 'module.disabled', ['module' => $id]);
    }

    /** @return bool the new value differs from the effective one (nothing to audit otherwise) */
    public function set(string $id, bool $enabled): bool
    {
        self::exists($id) || throw ProblemException::notFound('module.not_found');
        $changed = $this->enabled($id) !== $enabled;
        $stored = $this->stored();
        $stored[$id] = $enabled;
        $this->settings->setJson('modules', $stored);

        return $changed;
    }

    public function forController(string $class): ?string
    {
        foreach (self::CONTROLLERS as $prefix => $module) {
            if (str_starts_with($class, $prefix)) {
                return $module;
            }
        }

        return null;
    }

    public function forJob(string $type): ?string
    {
        foreach (self::JOBS as $prefix => $module) {
            if (str_starts_with($type, $prefix)) {
                return $module;
            }
        }

        return null;
    }

    public function jobAllowed(string $type): bool
    {
        $module = $this->forJob($type);

        return $module === null || $this->enabled($module);
    }

    /** @throws ProblemException 404 module.disabled: a nexusd operation of a switched-off module */
    public function guardOp(string $op): void
    {
        foreach (self::OPS as $prefix => $module) {
            if (str_starts_with($op, $prefix)) {
                $this->require($module);

                return;
            }
        }
    }

    /** @return array<string, bool> read every time: a long-running worker must see a switch that was flipped meanwhile (the entity manager keeps it per message) */
    private function stored(): array
    {
        try {
            $raw = $this->settings->getJson('modules') ?? [];
        } catch (\JsonException) {
            $raw = [];
        }

        return array_filter($raw, static fn ($v, $k) => is_bool($v) && self::exists((string) $k), ARRAY_FILTER_USE_BOTH);
    }
}
