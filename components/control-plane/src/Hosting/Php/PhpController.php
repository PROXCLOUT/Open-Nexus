<?php

declare(strict_types=1);

namespace App\Hosting\Php;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Service;
use App\Entity\ServicePlan;
use App\Entity\User;
use App\Hosting\Runtime\RuntimeCatalog;
use App\Hosting\Runtime\RuntimeSpecs;
use App\Job\JobQueue;
use App\Project\Environments;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * PHP settings and patch levels: the version catalog and policies for operators, the settings of one service for everybody who manages it,
 * and the upgrades (one service, or many with a preview, staggered, with automatic rollback).
 */
final class PhpController extends ApiController
{
    /** Fields of `PhpSettingsInput` (the same names as `PhpSettings`) */
    private const FIELDS = ['version', 'engine', 'workerMode', 'memoryLimit', 'uploadMaxFilesize', 'postMaxSize', 'maxExecutionTime', 'maxInputVars', 'displayErrors', 'errorReporting', 'dateTimezone', 'opcacheMemoryConsumption', 'sessionGcMaxlifetime', 'allowUrlFopen', 'extensions', 'disableFunctions', 'advanced', 'opcache', 'fpm', 'inherit', 'confirm'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly PhpStore $store,
        private readonly PhpView $view,
        private readonly PhpPolicy $policy,
        private readonly PhpInventory $inventory,
        private readonly PhpMaintenance $maintenance,
        private readonly JobQueue $jobs,
        private readonly Audit $audit,
    ) {
    }

    // ───────── operator ─────────

    #[Op('GET', '/system/php', 'getPhpCatalog', 'php.system.read')]
    public function catalog(): JsonResponse
    {
        return $this->json($this->view->catalog());
    }

    #[Op('PUT', '/system/php/settings', 'updatePhpSettings', 'php.system.manage')]
    public function settings(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $saved = $this->store->save(Body::from($request)->all());
        $this->audit->record($user->getEmail(), 'php.settings.changed', 'php', ['defaultVersion' => $saved['defaultVersion'], 'autoPatch' => $saved['autoPatch'], 'baseDisabledFunctions' => count($saved['baseDisabledFunctions']), 'directiveDefaults' => count($saved['directiveDefaults']), 'defaultExtensions' => count($saved['defaultExtensions'])]);

        return $this->json(PhpStore::out($saved));
    }

    #[Op('PATCH', '/system/php/versions/{version}', 'setPhpVersionEnabled', 'php.system.manage')]
    public function version(string $version, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $enabled = Body::from($request)->optionalBool('enabled') ?? throw ProblemException::invalid('enabled', 'required');
        $this->store->setEnabled($version, $enabled);
        $this->audit->record($user->getEmail(), $enabled ? 'php.version.enabled' : 'php.version.disabled', $version);
        foreach ($this->view->catalog()['versions'] as $v) {
            if ($v['version'] === $version) {
                return $this->json($v);
            }
        }
        throw ProblemException::notFound('runtime.version_unavailable');
    }

    #[Op('GET', '/system/php/plans', 'listPhpPlanPolicies', 'php.system.read')]
    public function plans(): JsonResponse
    {
        $plans = $this->em->getRepository(ServicePlan::class)->findBy([], ['name' => 'ASC']);

        return $this->json(['items' => array_map(fn (ServicePlan $p) => $this->planView($p), $plans)]);
    }

    #[Op('PUT', '/system/php/plans/{planId}', 'setPhpPlanPolicy', 'php.system.manage')]
    public function plan(string $planId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $plan = $this->em->find(ServicePlan::class, $planId) ?? throw ProblemException::notFound('serviceplan.not_found');
        $this->store->savePlan($planId, Body::from($request)->all());
        $this->audit->record($user->getEmail(), 'php.plan.updated', $planId, ['name' => $plan->getName()]);

        return $this->json($this->planView($plan));
    }

    #[Op('POST', '/system/php/check', 'checkPhpSecurity', 'php.system.manage')]
    public function check(): JsonResponse
    {
        return $this->json($this->maintenance->alert());
    }

    /** Preview and start of "update all affected": the plan lists every service, the confirmation is bound to it with `planHash`. */
    #[Op('POST', '/system/php/upgrades', 'upgradePhpServices', 'php.system.manage')]
    public function upgrades(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $b = Body::from($request);
        $scope = $b->optionalString('scope', 1, 20) ?? 'vulnerable';
        in_array($scope, ['vulnerable', 'patches'], true) || throw ProblemException::invalid('scope', 'vulnerable or patches');
        $ids = $b->optionalList('serviceIds', 1, 200);
        $items = $this->bulkItems($scope, $ids === null ? null : array_map(static fn ($i) => is_string($i) ? $i : throw ProblemException::invalid('serviceIds', 'list of ids'), $ids));
        $change = array_values(array_filter($items, static fn (array $i) => $i['status'] === 'would_change'));
        $hash = hash('sha256', json_encode(array_map(static fn (array $i) => [$i['serviceId'], $i['from'], $i['to']], $change), JSON_THROW_ON_ERROR));
        $stagger = $b->optionalInt('staggerSeconds', 0, 600) ?? $this->store->get()['upgradeStaggerSeconds'];

        if (!$b->confirmed()) {
            $plan = new Plan('php.upgrade_bulk', [
                ['plan.php_bulk_upgrade', ['count' => count($change)]], 'plan.php_bulk_staggered', 'plan.php_health_check_rollback',
            ]);

            return $this->json($plan->toArray() + ['items' => $items, 'planHash' => $hash, 'staggerSeconds' => $stagger, 'counts' => ['would_change' => count($change), 'skipped' => count($items) - count($change)]]);
        }
        $given = $b->optionalString('planHash', 64, 64) ?? throw ProblemException::invalid('planHash', 'required with confirm');
        hash_equals($hash, $given) || throw ProblemException::conflict('bulk.plan_changed');
        $change === [] && throw ProblemException::conflict('php.nothing_to_upgrade');
        $this->audit->record($user->getEmail(), 'php.upgrade_bulk.started', 'php', ['count' => count($change), 'scope' => $scope]);

        return $this->accepted($this->jobs->enqueue('php.upgrade_bulk', $user, 'php', ['serviceIds' => array_column($change, 'serviceId'), 'staggerSeconds' => $stagger, 'scope' => $scope], null, ['type' => 'system', 'id' => 'php']));
    }

    /**
     * "Apply to all existing services that use the default": the plan lists every service that follows the system default (`would_change` when
     * its cell still runs older values), the confirmation is bound to it with `planHash`; the job `php.defaults_apply` applies `php.config.set` per service.
     */
    #[Op('POST', '/system/php/defaults/apply', 'applyPhpDefaults', 'php.system.manage')]
    public function applyDefaults(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $b = Body::from($request);
        $items = [];
        foreach ($this->inventory->services() as $service) {
            $php = RuntimeSpecs::phpFilled($service->getSpec()['php'] ?? []);
            if ($php['inherit'] === []) {
                continue; // own values only: the system default does not concern this service
            }
            $change = $service->getStatus() === 'online' && $this->policy->pendingDefaults($service);
            $items[] = [
                'serviceId' => $service->getId(), 'name' => $service->getName(), 'subscriptionId' => $service->subscriptionId(), 'status' => $change ? 'would_change' : 'skipped',
                'reason' => $change ? null : ($service->getStatus() === 'online' ? 'php.defaults_up_to_date' : 'service.not_running'),
                'directives' => count(array_filter($php['inherit'], static fn (string $id) => $id !== 'extensions')), 'extensions' => in_array('extensions', $php['inherit'], true),
            ];
        }
        usort($items, static fn (array $a, array $c) => [$a['status'] === 'would_change' ? 0 : 1, $a['name']] <=> [$c['status'] === 'would_change' ? 0 : 1, $c['name']]);
        $change = array_values(array_filter($items, static fn (array $i) => $i['status'] === 'would_change'));
        $ini = $this->store->get();
        $hash = hash('sha256', json_encode([array_column($change, 'serviceId'), $ini['directiveDefaults'], $ini['defaultExtensions']], JSON_THROW_ON_ERROR));
        $stagger = $b->optionalInt('staggerSeconds', 0, 600) ?? $ini['upgradeStaggerSeconds'];

        if (!$b->confirmed()) {
            $plan = new Plan('php.defaults_apply', [['plan.php_defaults_apply', ['count' => count($change)]], 'plan.php_bulk_staggered', 'plan.php_graceful_reload', 'plan.php_health_check_rollback']);

            return $this->json($plan->toArray() + ['items' => $items, 'planHash' => $hash, 'staggerSeconds' => $stagger, 'counts' => ['would_change' => count($change), 'skipped' => count($items) - count($change)]]);
        }
        $given = $b->optionalString('planHash', 64, 64) ?? throw ProblemException::invalid('planHash', 'required with confirm');
        hash_equals($hash, $given) || throw ProblemException::conflict('bulk.plan_changed');
        $change === [] && throw ProblemException::conflict('php.nothing_to_upgrade');
        $this->audit->record($user->getEmail(), 'php.defaults.apply_started', 'php', ['count' => count($change)]);

        return $this->accepted($this->jobs->enqueue('php.defaults_apply', $user, 'php', ['serviceIds' => array_column($change, 'serviceId'), 'staggerSeconds' => $stagger], null, ['type' => 'system', 'id' => 'php']));
    }

    // ───────── one service ─────────

    #[Op('GET', '/services/{serviceId}/php', 'getServicePhp', 'php.read')]
    public function show(string $serviceId, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json($this->view->service($this->php($serviceId), $user->operatorCan('php.system.read')));
    }

    #[Op('PUT', '/services/{serviceId}/php', 'updateServicePhp', 'php.manage')]
    public function update(string $serviceId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->change($this->php($serviceId), Body::from($request), $user, false);
    }

    /** `target`: `patch` (newest patch of the same minor version) or a minor version like `8.4` */
    #[Op('POST', '/services/{serviceId}/php/upgrade', 'upgradeServicePhp', 'php.manage')]
    public function upgrade(string $serviceId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $service = $this->php($serviceId);
        $b = Body::from($request);
        $target = $b->string('target', 1, 10);
        if ($target === 'patch') {
            return $this->change($service, Body::of(['confirm' => $b->confirmed()]), $user, true);
        }
        isset(RuntimeCatalog::PHP_VERSIONS[$target]) || throw ProblemException::invalid('target', 'patch or one of: '.implode(', ', array_keys(RuntimeCatalog::PHP_VERSIONS)));

        return $this->change($service, Body::of(['version' => $target, 'confirm' => $b->confirmed()]), $user, false);
    }

    // ───────── internals ─────────

    private function php(string $serviceId): Service
    {
        $service = $this->access->load(Service::class, $serviceId);
        PhpInventory::isPhp($service) || throw ProblemException::conflict('service.kind_invalid');

        return $service;
    }

    /** @param bool $patchOnly the newest patch of the current minor version, settings unchanged */
    private function change(Service $service, Body $body, User $user, bool $patchOnly): JsonResponse
    {
        Environments::assertUsable($service->getEnvironment());
        $service->getStatus() === 'online' || throw ProblemException::conflict('service.not_running');
        $spec = $service->getSpec();
        $current = RuntimeSpecs::phpFilled($spec['php'] ?? []);
        $row = $this->inventory->describe($service);

        $input = $body->all();
        array_diff(array_keys($input), self::FIELDS) === [] || throw ProblemException::invalid((string) array_values(array_diff(array_keys($input), self::FIELDS))[0], 'unknown field');
        $base = $this->policy->resolve($current); // what runs now; the request is applied on top of it
        $new = RuntimeSpecs::php(self::merge($base, $input), $spec['runtime'], null, $current['version']);
        $operator = $user->operatorCan('php.system.manage');
        $changed = $this->policy->assertChange($service, $base, $this->policy->resolve($new), $operator);
        if ($patchOnly) {
            $row['upgrade']['patch'] === null && throw ProblemException::conflict('php.already_current');
        } elseif ($changed === []) {
            throw ProblemException::conflict('php.no_change');
        }

        if (!$body->confirmed()) {
            $steps = [];
            $versionChange = $new['version'] !== $current['version'];
            $versionChange && $steps[] = 'plan.backup_before';
            $steps[] = ['plan.php_apply', ['name' => $service->getName(), 'count' => count($changed)]];
            $versionChange && $steps[] = ['plan.php_version_change', ['from' => $current['version'], 'to' => $new['version']]];
            $patchOnly && $steps[] = ['plan.php_patch_update', ['from' => $row['patchVersion'], 'to' => (string) $row['upgrade']['patch']]];
            array_push($steps, 'plan.php_graceful_reload', 'plan.php_health_check_rollback');

            $warnings = $this->warnings($service, $row, $base, $this->policy->resolve($new), $patchOnly);
            foreach ($warnings as $w) {
                $steps[] = [$w['key'], $w['params']]; // shown in the confirmation dialog like the other steps
            }

            return $this->json((new Plan('php.apply', $steps))->toArray() + ['changed' => $changed, 'warnings' => $warnings]);
        }

        $payload = ['serviceId' => $service->getId(), 'php' => $new, 'reason' => $patchOnly ? 'patch' : ($new['version'] !== $current['version'] ? 'upgrade' : 'settings')];

        return $this->accepted($this->jobs->enqueue('php.apply', $user, $service->getEnvironment()->cellId().'/'.$service->getWorkload(), $payload, $service, ['type' => 'service', 'id' => $service->getId()]));
    }

    /**
     * Fields of the request replace the current ones; `opcache` and `fpm` merge per field; lists and `advanced` are replaced as a whole.
     * A directive that follows the system default keeps doing so unless the request gives it another value or lists `inherit` itself
     * (setting a value is an override, "Standard verwenden" is `inherit`).
     *
     * @param array<string, mixed> $current the settings that run now (system defaults resolved)
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private static function merge(array $current, array $input): array
    {
        unset($input['confirm']);
        $out = array_replace($current, array_diff_key($input, ['opcache' => 1, 'fpm' => 1]));
        foreach (['opcache', 'fpm'] as $key) {
            if (isset($input[$key])) {
                is_array($input[$key]) && ($input[$key] === [] || !array_is_list($input[$key])) || throw ProblemException::invalid($key, 'object');
                $out[$key] = array_replace($current[$key], $input[$key]);
            }
        }

        if (!array_key_exists('inherit', $input)) {
            $out['inherit'] = array_values(array_filter($current['inherit'], static function (string $id) use ($out, $current, $input): bool {
                if ($id === 'extensions') {
                    return !isset($input['extensions']) || $out['extensions'] === $current['extensions'];
                }
                if (str_starts_with($id, 'advanced.')) {
                    $key = substr($id, 9);

                    return !is_array($input['advanced'] ?? null) || !array_key_exists($key, $input['advanced']) || (string) $input['advanced'][$key] === (string) ($current['advanced'][$key] ?? '');
                }

                return PhpDirectives::value($out, $id) === PhpDirectives::value($current, $id);
            }));
        }

        return $out;
    }

    /**
     * What the person should know before confirming (no blocker: those are errors).
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $current
     * @param array<string, mixed> $new
     *
     * @return list<array{key: string, params: array<string, scalar|null>}>
     */
    private function warnings(Service $service, array $row, array $current, array $new, bool $patchOnly): array
    {
        $w = [];
        if ($new['version'] !== $current['version']) {
            $up = version_compare($new['version'], $current['version'], '>');
            $w[] = ['key' => $up ? 'php.warning.minor_upgrade' : 'php.warning.downgrade', 'params' => ['from' => $current['version'], 'to' => $new['version']]];
            RuntimeCatalog::eolStatus(RuntimeCatalog::PHP_VERSIONS[$new['version']]) === 'eol_soon' && $w[] = ['key' => 'php.warning.target_eol_soon', 'params' => ['version' => $new['version'], 'eolDate' => RuntimeCatalog::PHP_VERSIONS[$new['version']]]];
        } elseif (!$patchOnly && $row['security']['status'] !== 'ok') {
            $w[] = ['key' => $row['security']['status'] === 'vulnerable' ? 'php.warning.still_vulnerable' : 'php.warning.still_eol', 'params' => ['version' => $row['patchVersion']]];
        }
        $new['displayErrors'] && !$current['displayErrors'] && $w[] = ['key' => 'php.warning.display_errors', 'params' => []];
        $new['allowUrlFopen'] && !$current['allowUrlFopen'] && $w[] = ['key' => 'php.warning.allow_url_fopen', 'params' => []];
        $memory = $service->getEnvironment()->cellLimits()['memoryMB'];
        $mb = (int) $new['memoryLimit'] * $new['fpm']['maxChildren'];
        $mb > $memory && $w[] = ['key' => 'php.warning.memory_pressure', 'params' => ['worstCaseMB' => $mb, 'memoryMB' => $memory]];

        return $w;
    }

    /**
     * @param list<string>|null $ids
     *
     * @return list<array<string, mixed>>
     */
    private function bulkItems(string $scope, ?array $ids): array
    {
        $items = [];
        if ($ids !== null) {
            foreach ($ids as $id) {
                $service = $this->em->find(Service::class, $id);
                $items[] = $service === null || !PhpInventory::isPhp($service) ? ['serviceId' => $id, 'name' => null, 'status' => 'skipped', 'reason' => 'service.not_found', 'from' => null, 'to' => null] : $this->bulkItem($this->inventory->describe($service));
            }

            return $items;
        }
        foreach ($this->inventory->affected() as $row) {
            if ($scope === 'vulnerable' && $row['security']['status'] !== 'vulnerable') {
                continue;
            }
            $items[] = $this->bulkItem($row);
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function bulkItem(array $row): array
    {
        $to = $row['upgrade']['patch'];

        return [
            'serviceId' => $row['serviceId'], 'name' => $row['name'], 'subscriptionId' => $row['subscriptionId'], 'status' => $to === null ? 'skipped' : 'would_change',
            'reason' => $to === null ? ($row['eolStatus'] === 'eol' ? 'php.minor_upgrade_required' : 'php.already_current') : null,
            'from' => $row['patchVersion'], 'to' => $to, 'security' => $row['security']['status'], 'severity' => $row['security']['worstSeverity'],
        ];
    }

    /** @return array<string, mixed> `PhpPlanPolicy` */
    private function planView(ServicePlan $plan): array
    {
        $policy = $this->store->plan($plan->getId());

        return ['planId' => $plan->getId(), 'name' => $plan->getName()] + array_diff_key($policy, ['planId' => 1]) + ['effective' => ['defaultVersion' => $this->store->defaultVersion($plan->getId()), 'autoPatch' => $this->store->autoPatch($plan->getId())]];
    }
}
