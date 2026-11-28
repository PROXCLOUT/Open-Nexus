<?php

declare(strict_types=1);

namespace App\Hosting\Php;

use App\Entity\Service;
use App\Hosting\Runtime\RuntimeCatalog;
use App\Hosting\Runtime\RuntimeSpecs;

/** The answers of the PHP pages: the version catalog for operators and the settings of one service. */
final readonly class PhpView
{
    private const SERVICE_ROWS = 50;

    public function __construct(private PhpStore $store, private PhpInventory $inventory, private PhpPolicy $policy)
    {
    }

    /** @return array<string, mixed> `PhpCatalog` */
    public function catalog(?\DateTimeImmutable $now = null): array
    {
        $settings = $this->store->get();
        $rows = array_map(fn (Service $s) => $this->inventory->describe($s, $now), $this->inventory->services());
        $versions = [];
        foreach (PhpFeed::minors() as $minor) {
            $release = PhpFeed::release($minor);
            $eolDate = RuntimeCatalog::PHP_VERSIONS[$minor];
            $eolStatus = RuntimeCatalog::eolStatus($eolDate, $now);
            $mine = array_values(array_filter($rows, static fn (array $r) => $r['version'] === $minor));
            $advisories = [];
            foreach ($mine as $r) {
                foreach ($r['security']['advisories'] as $a) {
                    $advisories[$a['id']] = $a;
                }
            }
            $advisories = array_values($advisories);
            $vulnerable = count(array_filter($mine, static fn (array $r) => $r['security']['status'] === 'vulnerable'));
            $versions[] = [
                'version' => $minor,
                'imageTag' => 'php:'.$minor,
                'patchVersion' => $release['latest'],
                'releasedAt' => $release['first'],
                'patchReleasedAt' => $release['latestAt'],
                'eolDate' => $eolDate,
                'eolStatus' => $eolStatus,
                'enabled' => $settings['enabledVersions'][$minor],
                'default' => $settings['defaultVersion'] === $minor,
                'handler' => 'php-fpm',
                'security' => ['status' => $vulnerable > 0 ? 'vulnerable' : ($eolStatus === 'eol' ? 'eol' : 'ok'), 'worstSeverity' => PhpFeed::worstSeverity($advisories), 'advisories' => $advisories],
                'services' => [
                    'count' => count($mine),
                    'vulnerable' => $vulnerable,
                    'items' => array_map(self::row(...), array_slice($mine, 0, self::SERVICE_ROWS)),
                ],
            ];
        }
        $vulnerableAll = count(array_filter($rows, static fn (array $r) => $r['security']['status'] === 'vulnerable'));

        return [
            'feedAsOf' => PhpFeed::AS_OF,
            'handler' => 'php-fpm',
            'cgiAvailable' => false,
            'settings' => PhpStore::out($settings),
            'directives' => $this->systemDirectives(),
            'extensionsAllowed' => RuntimeCatalog::PHP_EXTENSIONS,
            'summary' => [
                'services' => count($rows),
                'vulnerable' => $vulnerableAll,
                'eol' => count(array_filter($rows, static fn (array $r) => $r['eolStatus'] === 'eol')),
                'patchAvailable' => count(array_filter($rows, static fn (array $r) => $r['upgrade']['patch'] !== null)),
            ],
            'versions' => $versions,
        ];
    }

    /**
     * Every allowlisted directive with its system default (`value` = `default`): the rows of the operator's defaults table.
     *
     * @return list<array<string, mixed>> `PhpDirective`
     */
    private function systemDirectives(): array
    {
        $rows = [];
        foreach (PhpDirectives::BASIC as $id => [$ini, $type, $constraint, $group]) {
            $default = $this->store->directiveDefault($id);
            $rows[] = $this->directive($id, $ini, $type, $constraint, $group, $default, $default, PhpDirectives::builtin($id), false, null, true);
        }
        foreach (PhpDirectives::ADVANCED as $key => [$type, $constraint]) {
            $id = 'advanced.'.$key;
            $default = $this->store->directiveDefault($id);
            $rows[] = $this->directive($id, $key, $type, $constraint, 'advanced', $default, $default, PhpDirectives::builtin($id), false, null, true);
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $r a row of `PhpInventory::describe`
     *
     * @return array<string, mixed> `PhpServiceRow`
     */
    public static function row(array $r): array
    {
        return [
            'serviceId' => $r['serviceId'], 'name' => $r['name'], 'subscriptionId' => $r['subscriptionId'], 'projectId' => $r['projectId'], 'environmentId' => $r['environmentId'],
            'version' => $r['version'], 'patchVersion' => $r['patchVersion'], 'patchKnown' => $r['patchKnown'], 'security' => $r['security'], 'eolStatus' => $r['eolStatus'],
            'upgradePatch' => $r['upgrade']['patch'], 'autoPatch' => $r['upgrade']['autoPatch'],
        ];
    }

    /**
     * @return array<string, mixed> `ServicePhp`
     *
     * @param bool $operator an operator sees no plan locks as barriers (and may set everything)
     */
    public function service(Service $service, bool $operator, ?\DateTimeImmutable $now = null): array
    {
        $spec = $service->getSpec();
        $stored = RuntimeSpecs::phpFilled($spec['php'] ?? []);
        $php = $this->policy->resolve($stored); // what runs (or will run after the next apply): own value > system default > built-in
        $row = $this->inventory->describe($service, $now);
        $locks = array_column($this->policy->locks($service), 'reason', 'key');
        $settings = $this->store->get();
        $current = $php['version'];
        $follow = $stored['inherit'];

        $directives = [];
        foreach (PhpDirectives::BASIC as $id => [$ini, $type, $constraint, $group]) {
            $directives[] = $this->directive($id, $ini, $type, $constraint, $group, PhpDirectives::value($php, $id), $this->store->directiveDefault($id), PhpDirectives::builtin($id), in_array($id, $follow, true), $locks[$id] ?? null, $operator);
        }
        foreach (PhpDirectives::ADVANCED as $key => [$type, $constraint, $default]) {
            $id = 'advanced.'.$key;
            $value = $php['advanced'][$key] ?? $default;
            $directives[] = $this->directive($id, $key, $type, $constraint, 'advanced', $value, $this->store->directiveDefault($id), PhpDirectives::builtin($id), in_array($id, $follow, true), $locks[$id] ?? $locks['advanced'] ?? null, $operator);
        }
        $disabled = $this->policy->effectiveDisabledFunctions($php);

        $versions = [];
        foreach (PhpFeed::minors() as $minor) {
            $isCurrent = $minor === $current;
            $enabled = $settings['enabledVersions'][$minor];
            if (!$enabled && !$isCurrent) {
                continue; // customers only see what the operator enabled (and what they run now)
            }
            $eolStatus = RuntimeCatalog::eolStatus(RuntimeCatalog::PHP_VERSIONS[$minor], $now);
            $versions[] = [
                'version' => $minor, 'patchVersion' => PhpFeed::latest($minor), 'eolDate' => RuntimeCatalog::PHP_VERSIONS[$minor], 'eolStatus' => $eolStatus, 'current' => $isCurrent,
                'selectable' => $isCurrent || ($enabled && $eolStatus !== 'eol'),
                'warning' => $eolStatus === 'eol' ? 'eol' : ($eolStatus === 'eol_soon' ? 'eol_soon' : null),
                'compatibility' => $isCurrent ? null : (version_compare($minor, $current, '>') ? 'upgrade' : 'downgrade'),
            ];
        }

        $memory = $service->getEnvironment()->cellLimits()['memoryMB'];

        return [
            'serviceId' => $service->getId(),
            'runtime' => $spec['runtime'],
            'handler' => 'php-fpm',
            'engine' => $php['engine'],
            'version' => $current,
            'patchVersion' => $row['patchVersion'],
            'patchKnown' => $row['patchKnown'],
            'eolDate' => RuntimeCatalog::PHP_VERSIONS[$current] ?? null,
            'eolStatus' => $row['eolStatus'],
            'security' => $row['security'],
            'upgrade' => ['patch' => $row['upgrade']['patch'], 'autoPatch' => $row['upgrade']['autoPatch']],
            'settings' => $stored,
            'versions' => $versions,
            'iniSnippet' => PhpDirectives::snippet($php, $disabled),
            'pendingDefaults' => $this->policy->pendingDefaults($service),
            'directives' => $directives,
            'extensions' => ['allowed' => RuntimeCatalog::PHP_EXTENSIONS, 'enabled' => $php['extensions'], 'systemDefault' => $settings['defaultExtensions'], 'inherited' => in_array('extensions', $follow, true), 'locked' => $locks['extensions'] ?? null],
            'disableFunctions' => ['base' => $settings['baseDisabledFunctions'], 'own' => $php['disableFunctions'], 'effective' => $disabled, 'locked' => $locks['disableFunctions'] ?? null],
            'fpm' => ['values' => $php['fpm'], 'maxChildrenAllowed' => max(1, intdiv($memory, PhpPolicy::MB_PER_WORKER)), 'memoryMB' => $memory, 'mbPerWorker' => PhpPolicy::MB_PER_WORKER, 'locked' => $locks['fpm'] ?? null],
            'openBasedir' => ['fixed' => true],
            'locked' => $operator ? [] : array_map(static fn (string $key, string $reason) => ['key' => $key, 'reason' => $reason], array_keys($locks), array_values($locks)),
        ];
    }

    /**
     * @param mixed $constraint
     *
     * @return array<string, mixed> `PhpDirective`
     */
    private function directive(string $id, string $ini, string $type, mixed $constraint, string $group, mixed $value, mixed $default, mixed $builtin, bool $inherited, ?string $locked, bool $operator): array
    {
        $norm = static fn (mixed $v): mixed => match (true) {
            $type === 'bool' => $v === true || $v === '1',
            $type === 'int' && is_string($v) && is_numeric($v) => (int) $v,
            default => $v,
        };
        $value = $norm($value);
        $default = $norm($default);
        $d = ['id' => $id, 'ini' => $ini, 'group' => $group, 'type' => $type, 'value' => $value, 'default' => $default, 'builtin' => $norm($builtin), 'inherited' => $inherited, 'locked' => $operator ? null : $locked, 'lockedByPlan' => $locked];
        if (in_array($type, ['int', 'size'], true) && is_array($constraint)) {
            $d += ['min' => $constraint[0], 'max' => $constraint[1]];
        }
        if ($type === 'enum') {
            $d['options'] = $constraint;
        }

        return $d;
    }
}
