<?php

declare(strict_types=1);

namespace App\Bulk;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Auth\Approvals;
use App\Entity\User;
use App\Security\Access;
use App\Security\DeletionPolicy;
use App\Security\PurgeNow;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Deleting several services, environments, projects, subscriptions and customers at once (`bulkDeleteItems`). One plan for the whole selection (what goes, what is
 * skipped and why, the signatures nexusd wants: one per server, 64 cells at most each), one reason, one re-authentication; the execution is the bulk operation of
 * `deletions` (parent job, one child job per item, partial failures per item). Capabilities are checked per item on the server, never from the list.
 */
final class BulkDeleteController extends ApiController
{
    public const MAX_ITEMS = BulkOperations::MAX_ITEMS;

    public function __construct(
        private readonly BulkOperations $bulk,
        private readonly DeleteBulk $handler,
        private readonly Approvals $approvals,
        private readonly Access $access,
        private readonly DeletionPolicy $policy,
    ) {
    }

    #[Op('POST', '/system/bulk-delete', 'bulkDeleteItems', 'authenticated')]
    public function __invoke(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $body = Body::from($request);
        $mode = $body->string('mode', 1, 20);
        in_array($mode, ['delete', 'purge_now'], true) || throw ProblemException::invalid('mode', 'delete or purge_now');
        $mode === 'purge_now' && $this->access->require(null, PurgeNow::CAPABILITY);
        $keys = $this->keys($body);
        $reason = $body->optionalString('reason', 1, DeleteBulk::MAX_REASON);
        $reason = $reason === null ? '' : trim($reason);
        if ($body->confirmed()) {
            $reason = trim((string) $this->policy->reason($body, $user)); // required when the policy of the operator says so (422 validation.failed)
        }

        $plan = $this->plan($user, $request, $mode, $keys, $reason);
        if (!$body->confirmed()) {
            return $this->json($plan);
        }

        $wouldChange = $plan['totals']['wouldChange'];
        $wouldChange === 0 && throw ProblemException::conflict('bulk.nothing_to_do');
        if ($mode === 'purge_now') {
            $body->optionalInt('confirmCount', 0, self::MAX_ITEMS) === $wouldChange || throw ProblemException::invalid('confirmCount', 'the number of items that are deleted');
            $cells = array_merge([], ...array_map(static fn (array $b) => $b['cells'], $plan['deletion']['approvals']['batches']));
            $cells === [] || $this->approvals->assertCovered($body, $cells);
        }

        return $this->accepted($this->bulk->start($user, 'deletions', $this->inner($request, $mode, $keys, $reason, true, $body)));
    }

    /** @return list<string> */
    private function keys(Body $body): array
    {
        $items = $body->optionalList('items', 1, self::MAX_ITEMS) ?? throw ProblemException::invalid('items', 'a list of 1 to '.self::MAX_ITEMS.' items');
        $keys = [];
        foreach ($items as $item) {
            is_array($item) && is_string($item['type'] ?? null) && is_string($item['id'] ?? null) && $item['id'] !== '' && strlen($item['id']) <= 64 || throw ProblemException::invalid('items', 'type and id');
            DeleteBulk::split($item['type'].':'.$item['id']);
            $keys[$item['type'].':'.$item['id']] = true;
        }

        return array_map('strval', array_keys($keys));
    }

    /** @param list<string> $keys */
    private function inner(Request $request, string $mode, array $keys, string $reason, bool $confirm, ?Body $outer = null): Request
    {
        $data = ['action' => $mode, 'ids' => $keys, 'params' => ['reason' => $reason, 'selection' => $keys], 'confirm' => $confirm];
        if ($confirm && $outer !== null) {
            $data += array_filter(['planHash' => $outer->optionalString('planHash', 64, 64), 'idempotencyKey' => $outer->optionalString('idempotencyKey', 1, 64), 'onError' => $outer->optionalString('onError', 1, 10)], static fn ($v) => $v !== null);
            isset($outer->all()['approvals']) && $data['approvals'] = $outer->all()['approvals'];
            isset($outer->all()['approval']) && $data['approvals'] ??= [$outer->all()['approval']];
        }
        $inner = Request::create($request->getPathInfo(), 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
        $inner->attributes->add($request->attributes->all());

        return $inner;
    }

    /**
     * The plan of the whole selection: the bulk plan (items with outcome and reason), our steps (what goes, how long it stays recoverable, which signatures)
     * and `deletion` with the totals and the signature batches.
     *
     * @param list<string> $keys
     *
     * @return array<string, mixed>
     */
    private function plan(User $user, Request $request, string $mode, array $keys, string $reason): array
    {
        $plan = $this->bulk->plan($user, 'deletions', $this->inner($request, $mode, $keys, $reason, false));
        $totals = ['items' => 0, 'cells' => 0, 'services' => 0, 'databases' => 0, 'domains' => 0, 'backups' => 0];
        $cells = [];
        foreach ($plan['items'] as &$item) {
            [$type, $ref] = DeleteBulk::split($item['id']);
            $item['type'] = $type;
            $item['refId'] = $ref;
            if ($item['outcome'] !== 'would_change') {
                $item['name'] = $this->handler->nameOf($user, $item['id']) ?? $ref; // never the name of something the person cannot see
                continue;
            }
            $preview = (array) $item['preview'];
            ++$totals['items'];
            foreach (['services', 'databases', 'domains', 'backups'] as $k) {
                $totals[$k] += (int) ($preview[$k] ?? 0);
            }
            foreach ($preview['cells'] ?? [] as $cell) {
                $cells[$cell['id']] = $cell;
            }
        }
        unset($item);
        $totals['cells'] = count($cells);
        $batches = $mode === 'purge_now' ? self::batches(array_values($cells)) : [];

        $plan['steps'] = (new Plan('bulk.deletions.'.$mode, $this->steps($mode, $reason, $totals, $plan['totals'], $batches), true))->toArray()['steps'];
        $plan['destructive'] = true;
        $plan['deletion'] = [
            'mode' => $mode,
            'reason' => $reason,
            'totals' => $totals,
            'retentionDays' => \App\Entity\Project::GRACE_DAYS,
            'approvals' => ['op' => 'cell.purge_now', 'batches' => $batches],
        ];

        return $plan;
    }

    /**
     * One signature per server for all its cells; more than 64 cells of a server are split into batches of 64 (the limit of nexusd). Numbered across servers
     * for "Unterschrift n von m".
     *
     * @param list<array{id: string, name: string, nodeId: string, nodeName: string}> $cells
     *
     * @return list<array{index: int, of: int, nodeId: string, nodeName: string, cells: list<string>, targets: list<array{type: string, id: string}>}>
     */
    public static function batches(array $cells): array
    {
        $byNode = [];
        foreach ($cells as $cell) {
            $byNode[$cell['nodeId']][] = $cell;
        }
        uasort($byNode, static fn (array $a, array $b) => [$a[0]['nodeName'], $a[0]['nodeId']] <=> [$b[0]['nodeName'], $b[0]['nodeId']]);
        $batches = [];
        foreach ($byNode as $nodeId => $list) {
            usort($list, static fn (array $a, array $b) => strcmp($a['name'], $b['name']));
            foreach (array_chunk($list, Approvals::MAX_PER_BATCH) as $chunk) {
                $batches[] = [
                    'index' => count($batches) + 1, 'of' => 0, 'nodeId' => (string) $nodeId, 'nodeName' => $chunk[0]['nodeName'],
                    'cells' => array_column($chunk, 'name'),
                    'targets' => array_map(static fn (array $c) => ['type' => 'environment', 'id' => $c['id']], $chunk),
                ];
            }
        }

        return array_map(static fn (array $b) => ['of' => count($batches)] + $b, $batches);
    }

    /**
     * @param array<string, int>                       $totals
     * @param array<string, int>                       $outcomes
     * @param list<array<string, mixed>>               $batches
     *
     * @return list<array{string, array<string, mixed>}|string>
     */
    private function steps(string $mode, string $reason, array $totals, array $outcomes, array $batches): array
    {
        $steps = [['plan.bulk_delete_'.$mode, $totals + ['skipped' => $outcomes['skipped'], 'forbidden' => $outcomes['forbidden']]]];
        $mode === 'delete' && $steps[] = ['plan.bulk_delete_retention', ['days' => \App\Entity\Project::GRACE_DAYS]];
        $reason !== '' && $steps[] = ['plan.purge_now_reason', ['reason' => $reason]];
        if ($mode === 'purge_now') {
            $steps[] = 'plan.purge_now_irreversible';
            $batches !== [] && $steps[] = ['plan.bulk_delete_signatures', ['signatures' => count($batches), 'servers' => count(array_unique(array_column($batches, 'nodeId'))), 'cells' => $totals['cells']]];
        }
        $steps[] = 'plan.bulk_delete_each_checked';

        return $steps;
    }
}
