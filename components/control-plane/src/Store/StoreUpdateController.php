<?php

declare(strict_types=1);

namespace App\Store;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Entity\Service;
use App\Entity\User;
use App\Job\JobQueue;
use App\Project\Environments;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Updating installed store templates (ADR-0018, addendum "Updates"): the overview of the operator and "Aktualisieren" of a service, plan then confirm.
 * What cannot be done in place (the stack changed, the new version has no `update` script) is named in the plan; the plan then offers the guided
 * migration (`reinstallStoreService`, see `ServiceController`) instead of failing late.
 */
final class StoreUpdateController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly StoreUpdates $updates,
        private readonly LocalStore $local,
        private readonly TemplateRuns $runs,
        private readonly StoreScripts $scripts,
        private readonly JobQueue $jobs,
    ) {
    }

    /** Every service of a template with a newer published version (operators). */
    #[Op('GET', '/system/store/updates', 'listStoreUpdates', 'store.read')]
    public function list(): JsonResponse
    {
        $items = $this->updates->all();

        return $this->json(['items' => $items, 'total' => count($items)]);
    }

    #[Op('POST', '/services/{serviceId}/store-update', 'updateStoreService', 'service.manage')]
    public function update(string $serviceId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $service = $this->access->load(Service::class, $serviceId);
        $info = $this->updates->info($service, true) ?? throw ProblemException::conflict('store.not_updatable');
        $info['updateAvailable'] === true || throw ProblemException::conflict('store.up_to_date');
        Environments::assertUsable($service->getEnvironment());
        $service->getStatus() === 'online' || throw ProblemException::conflict('service.not_running');
        $body = Body::from($request);

        $item = $this->local->find($info['itemId']);
        $from = $info['installedVersion'];
        $to = (string) $info['latestVersion'];
        $old = $this->local->version($item, $from)->getContent();
        $new = $this->local->version($item, $to)->getContent();
        $steps = [['plan.store_update_versions', ['name' => $service->getName(), 'item' => $info['itemName'], 'from' => $from, 'to' => $to]]];
        foreach ($info['releaseNotes'] as $note) {
            $steps[] = ['plan.store_update_notes', ['version' => $note['version'], 'text' => mb_substr($note['changelog'], 0, 1500)]];
        }

        if ($info['blocked'] !== null) {
            $steps[] = $info['blocked'] === StoreUpdates::STACK_CHANGED
                ? ['plan.store_update_blocked_stack', ['from' => self::stackLabel($old['stack'] ?? null), 'to' => self::stackLabel($new['stack'] ?? null)]]
                : ['plan.store_update_blocked_script', []];
            $steps[] = ['plan.store_update_reinstall', ['name' => $service->getName()]];
            $body->confirmed() && throw ProblemException::conflict('store.update_requires_reinstall', ['reason' => $info['blocked'], 'item' => $info['itemId'], 'to' => $to]);

            return $this->json((new Plan('service.store_update', $steps))->toArray() + ['askFor' => $info['askFor'], 'blocked' => ['code' => 'store.update_requires_reinstall', 'reason' => $info['blocked'], 'reinstall' => ['serviceId' => $service->getId(), 'version' => $to]]]);
        }

        $steps[] = 'plan.store_update_snapshot';
        $steps[] = ['plan.store_update_script', ['version' => $to]];
        ($new['scripts']['healthcheck'] ?? null) !== null && $steps[] = 'plan.store_update_healthcheck';
        if ($info['askFor'] !== []) {
            $steps[] = ['plan.store_update_inputs', ['keys' => implode(', ', array_column($info['askFor'], 'key'))]];
        }
        $addedPermissions = array_values(array_diff($new['permissions'], $old['permissions']));
        $addedEgress = array_values(array_diff($new['egress'], $old['egress']));
        $addedPermissions === [] && $addedEgress === [] || $steps[] = ['plan.extension_permissions_added', ['count' => count($addedPermissions) + count($addedEgress)]];
        $steps[] = 'plan.store_update_rollback';
        $plan = (new Plan('service.store_update', $steps))->toArray();
        if (!$body->confirmed()) {
            return $this->json($plan + ['askFor' => $info['askFor'], 'added' => ['permissions' => $addedPermissions, 'egress' => $addedEgress]]);
        }

        // more rights are never granted silently (ADR-0018 nr. 2)
        if ($addedPermissions !== [] || $addedEgress !== []) {
            array_diff($addedPermissions, $this->strings($body, 'acceptPermissions')) === [] && array_diff($addedEgress, $this->strings($body, 'acceptEgress')) === []
                || throw ProblemException::conflict('extension.permission_change_requires_consent', ['addedPermissions' => implode(',', $addedPermissions), 'addedEgress' => implode(',', $addedEgress)]);
        }
        $given = $body->optionalObject('inputs') ?? [];
        $this->runs->resolve($service, $new['inputs'], $given); // 422 now, not in the job: unknown or missing inputs, wrong types
        $typed = [];
        foreach ($given as $key => $value) {
            $typed[(string) $key] = ['v' => is_bool($value) ? ($value ? 'true' : 'false') : (string) $value, 's' => false];
        }

        $service->setStatus('deploying'); // nothing else changes this service while the update runs
        $this->em->flush();

        return $this->accepted($this->jobs->enqueue(
            'service.store_update', $user, $service->getEnvironment()->cellId().'/'.$service->getWorkload(),
            ['serviceId' => $service->getId(), 'fromVersion' => $from, 'toVersion' => $to, 'inputs' => $this->scripts->pack($typed)],
            $service->getEnvironment(), ['type' => 'service', 'id' => $service->getId()],
        ));
    }

    /** @return list<string> */
    private function strings(Body $body, string $key): array
    {
        return array_values(array_map(static fn ($v) => is_string($v) ? $v : throw ProblemException::invalid($key, 'list of text'), $body->optionalList($key, 0, 200) ?? []));
    }

    /** @param array<string, mixed>|null $stack @return string short description for the plan: `–` or e.g. `mariadb 11.8 + php 8.4` */
    public static function stackLabel(?array $stack): string
    {
        if ($stack === null) {
            return '–';
        }
        $parts = [];
        foreach ($stack['requires'] ?? [] as $require) {
            $parts[] = $require['engine'].' '.\App\Store\Stack\StackSpec::databaseVersion($require);
        }
        ($stack['website'] ?? null) !== null && $parts[] = 'php '.$stack['website']['php']['version'];

        return implode(' + ', $parts);
    }
}
