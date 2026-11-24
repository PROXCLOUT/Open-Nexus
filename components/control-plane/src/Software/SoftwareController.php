<?php

declare(strict_types=1);

namespace App\Software;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Bulk\BulkOperations;
use App\Entity\Project;
use App\Entity\Subscription;
use App\Entity\User;
use App\Security\Access;
use App\Update\UpdateChecker;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Software update centre: the inventory (operators), available updates, applying many at once (plan, confirm), update policies. */
final class SoftwareController extends ApiController
{
    public function __construct(
        private readonly SoftwareInventory $inventory,
        private readonly UpdateCenter $center,
        private readonly UpdatePolicies $policies,
        private readonly UpdateChecker $checker,
        private readonly BulkOperations $bulk,
        private readonly Access $access,
        private readonly Audit $audit,
    ) {
    }

    #[Op('GET', '/system/software', 'listSoftwareInventory', 'system.read')]
    public function inventory(Request $request): JsonResponse
    {
        $page = Page::from($request);
        $sort = $page->sortField(['name', 'eolDate', 'affectedServices'], 'name');
        $items = $this->inventory->components();
        if (is_string($kind = $request->query->get('kind')) && $kind !== '') {
            $items = array_filter($items, static fn (array $c) => $c['kind'] === $kind);
        }
        if (($security = self::flag($request, 'security')) !== null) {
            $items = array_filter($items, static fn (array $c) => $c['security'] === $security);
        }
        if (($updates = self::flag($request, 'updatesAvailable')) !== null) {
            $items = array_filter($items, static fn (array $c) => ($c['updatesAvailable'] > 0) === $updates);
        }
        if (is_string($eol = $request->query->get('eol')) && $eol !== '') {
            in_array($eol, ['soon', 'passed'], true) || throw ProblemException::invalid('eol', 'soon or passed');
            $items = array_filter($items, static fn (array $c) => $c['eolStatus'] === ($eol === 'soon' ? 'eol_soon' : 'eol'));
        }

        return $this->json($page->slice(self::sorted(array_values($items), $sort, ['name' => 'name', 'eolDate' => 'eolDate', 'affectedServices' => 'affectedServices']), static fn (array $c) => $c['name'].' '.$c['id']));
    }

    #[Op('POST', '/system/software/check', 'checkSoftwareUpdates', 'system.update')]
    public function check(#[CurrentUser] User $user): JsonResponse
    {
        $keys = static fn (array $items) => array_map(static fn (array $u) => $u['targetId'].'|'.$u['toVersion'], $items);
        $before = $keys($this->center->available($user));
        $this->checker->check();
        $after = $this->center->available($user);
        $new = array_values(array_diff($keys($after), $before));
        $security = count(array_filter($after, static fn (array $u) => $u['security'] && in_array($u['targetId'].'|'.$u['toVersion'], $new, true)));
        $this->audit->record($user->getEmail(), 'software.check', 'software', ['new' => count($new)]);

        return $this->json(['checkedAt' => gmdate('Y-m-d\TH:i:s\Z'), 'newUpdates' => count($new), 'newSecurityUpdates' => $security, 'feedValid' => $this->checker->status()['feedValid']]);
    }

    #[Op('GET', '/software/updates', 'listSoftwareUpdates', 'software.read')]
    public function updates(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $page = Page::from($request);
        $sort = $page->sortField(['security', 'eolDate', 'publishedAt', 'name'], '-security');
        $items = $this->center->available($user);
        foreach (['customerId', 'subscriptionId', 'projectId', 'environmentId', 'serviceId'] as $scope) {
            if (is_string($v = $request->query->get($scope)) && $v !== '') {
                $items = array_filter($items, static fn (array $u) => ($u['scope'][$scope] ?? null) === $v);
            }
        }
        if (is_string($kind = $request->query->get('kind')) && $kind !== '') {
            $items = array_filter($items, static fn (array $u) => $u['componentKind'] === $kind);
        }
        foreach (['security' => 'security', 'breaking' => 'breaking', 'applicable' => 'applicable'] as $param => $field) {
            if (($flag = self::flag($request, $param)) !== null) {
                $items = array_filter($items, static fn (array $u) => $u[$field] === $flag);
            }
        }

        return $this->json($page->slice(self::sorted(array_values($items), $sort, ['security' => 'security', 'eolDate' => 'eolDate', 'publishedAt' => 'publishedAt', 'name' => 'name']), static fn (array $u) => $u['name'].' '.$u['componentId']));
    }

    /** Plan without `confirm` (`BulkPlan`), `202` with the parent job and one child job per target with `confirm` and `planHash` */
    #[Op('POST', '/software/updates/apply', 'applySoftwareUpdates', 'software.update')]
    public function apply(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $body = Body::from($request);
        $list = $body->optionalList('items', 1, BulkOperations::MAX_ITEMS) ?? throw ProblemException::invalid('items', 'required');
        $ids = $versions = $acknowledge = [];
        foreach ($list as $item) {
            is_array($item) && is_string($item['targetId'] ?? null) && is_string($item['toVersion'] ?? null) || throw ProblemException::invalid('items', 'targetId and toVersion');
            $ids[] = $item['targetId'];
            $versions[$item['targetId']] = $item['toVersion'];
            ($item['acknowledgeBreaking'] ?? false) === true && $acknowledge[] = $item['targetId'];
        }
        $ids = array_values(array_unique($ids));
        in_array('platform', $ids, true) && count($ids) > 1 && throw new ProblemException(422, 'software.platform_not_batchable');
        $when = $body->optionalString('when', 1, 20) ?? 'maintenance_window';
        in_array($when, ['maintenance_window', 'now'], true) || throw ProblemException::invalid('when', 'maintenance_window or now');
        $when === 'now' && $ids === ['platform'] && throw ProblemException::invalid('when', 'not for the platform');

        $data = array_intersect_key($body->all(), array_flip(['confirm', 'planHash', 'onError', 'concurrency', 'idempotencyKey']))
            + ['action' => 'apply', 'ids' => $ids, 'params' => ['acknowledge' => $acknowledge, 'overridePins' => $body->optionalBool('overridePins') ?? false, 'toVersions' => $versions, 'trialInStaging' => $body->optionalBool('trialInStaging') ?? false, 'when' => $when]];
        $inner = Request::create($request->getPathInfo(), 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
        $inner->attributes->add($request->attributes->all());

        return $body->confirmed() ? $this->accepted($this->bulk->start($user, 'software', $inner)) : $this->json($this->bulk->plan($user, 'software', $inner));
    }

    #[Op('GET', '/subscriptions/{subscriptionId}/update-policy', 'getSubscriptionUpdatePolicy', 'software.read')]
    public function subscriptionPolicy(string $subscriptionId): JsonResponse
    {
        return $this->json($this->policies->view($this->access->load(Subscription::class, $subscriptionId)));
    }

    #[Op('PUT', '/subscriptions/{subscriptionId}/update-policy', 'setSubscriptionUpdatePolicy', 'software.policy.manage')]
    public function setSubscriptionPolicy(string $subscriptionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $saved = $this->policies->save($subscription, Body::from($request)->all());
        $this->audit->record($user->getEmail(), 'software.policy.changed', $subscription->getName(), ['auto' => $saved['auto'], 'pins' => count($saved['pins'])], $subscription);

        return $this->json($this->policies->view($subscription));
    }

    #[Op('GET', '/projects/{projectId}/update-policy', 'getProjectUpdatePolicy', 'software.read')]
    public function projectPolicy(string $projectId): JsonResponse
    {
        return $this->json($this->policies->view($this->access->load(Project::class, $projectId)));
    }

    #[Op('PUT', '/projects/{projectId}/update-policy', 'setProjectUpdatePolicy', 'software.policy.manage')]
    public function setProjectPolicy(string $projectId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $project = $this->access->load(Project::class, $projectId);
        $saved = $this->policies->save($project, Body::from($request)->all());
        $this->audit->record($user->getEmail(), 'software.policy.changed', $project->getName(), ['auto' => $saved['auto'], 'pins' => count($saved['pins'])], $project->getSubscription());

        return $this->json($this->policies->view($project));
    }

    private static function flag(Request $request, string $name): ?bool
    {
        $raw = $request->query->get($name);
        if ($raw === null || $raw === '') {
            return null;
        }

        return filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? throw ProblemException::invalid($name, 'true or false');
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param array<string, string>      $fields sort name => field
     *
     * @return list<array<string, mixed>>
     */
    private static function sorted(array $items, string $sort, array $fields): array
    {
        $field = $fields[ltrim($sort, '-')];
        $desc = str_starts_with($sort, '-');
        usort($items, static function (array $a, array $b) use ($field, $desc): int {
            $x = $a[$field] ?? null;
            $y = $b[$field] ?? null;
            $r = is_bool($x) || is_bool($y) ? (int) $x <=> (int) $y : ($x === null ? ($y === null ? 0 : 1) : ($y === null ? -1 : $x <=> $y));

            return ($desc ? -$r : $r) ?: strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
        });

        return $items;
    }
}
