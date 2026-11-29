<?php

declare(strict_types=1);

namespace App\Tests\Bulk;

use App\Bulk\BulkDeleteController;
use App\Entity\AuditEvent;
use App\Entity\Environment;
use App\Entity\Node;
use App\Entity\Project;
use App\Entity\User;
use App\Security\Role;
use App\Tests\ApiTestCase;

/** `POST /system/bulk-delete`: one plan, one reason, one signature per server, a child job per item, rights per item. */
final class BulkDeleteTest extends ApiTestCase
{
    private const REASON = 'Aufräumen nach Vertragsende';
    private const PATH = '/system/bulk-delete';

    private User $owner;
    private User $admin;
    private Environment $production;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('owner@example.test');
        $this->admin = $this->user('admin@example.test', operator: true);
        $this->production = $this->environment($this->customer('Demo', $this->owner), 'demo', $this->plan('P', limits: ['maxProjects' => 5, 'maxEnvironmentsPerProject' => 5, 'maxServices' => 8, 'maxDatabases' => 2]));
        $this->project = $this->production->getProject();
    }

    /** @return array<string, mixed> */
    private function staging(?Project $project = null, string $name = 'Staging'): array
    {
        $project ??= $this->project;
        $job = $this->api('POST', "/projects/{$project->getId()}/environments", $this->owner, ['name' => $name, 'kind' => 'staging', 'confirm' => true]);
        self::assertSame('succeeded', $this->api('GET', '/jobs/'.$job['id'], $this->owner)['status'], json_encode($job));

        return $this->api('GET', '/environments/'.$job['resource']['id'], $this->owner);
    }

    /**
     * @param list<string> $keys `type:id`
     *
     * @return list<array{type: string, id: string}>
     */
    private function refs(array $keys): array
    {
        return array_map(static fn (string $k) => ['type' => explode(':', $k)[0], 'id' => explode(':', $k, 2)[1]], $keys);
    }

    /** @return array<string, array<string, mixed>> plan items by key */
    private function byKey(array $plan): array
    {
        return array_column($plan['items'], null, 'id');
    }

    /** One signature over all given cells (batch challenge, as the panel asks for it) */
    private function batchApproval(User $as, array $environmentIds): array
    {
        $key = $this->authenticator($as); // registers the passkey of the approver first
        $challenge = $this->api('POST', '/auth/approval-challenge', $as, ['op' => 'cell.purge_now', 'targets' => array_map(static fn (string $id) => ['type' => 'environment', 'id' => $id], $environmentIds)]);
        self::assertSame(200, $this->statusCode(), json_encode($challenge));

        return ['optionsId' => $challenge['optionsId'], 'credential' => $key->assertion($challenge['publicKey']['challenge'])];
    }

    /** @return list<string> */
    private function auditActions(): array
    {
        return array_map(static fn (AuditEvent $e) => $e->toArray()['action'] ?? '', $this->em->getRepository(AuditEvent::class)->findAll());
    }

    /** @return list<array<string, mixed>> */
    private function listed(string $path, User $as): array
    {
        return $this->api('GET', $path, $as)['items'] ?? [];
    }

    public function testMixedSelectionIsPlannedPerItemWithReasonsForWhatIsSkipped(): void
    {
        $staging = $this->staging();
        $svc = $this->api('POST', "/environments/{$staging['id']}/services", $this->owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $other = $this->project($this->subscription($this->project->getSubscription()->getCustomer(), 'second'), 'second');
        $otherProduction = $this->production($other);

        $keys = ['environment:'.$staging['id'], 'environment:'.$otherProduction->getId(), 'service:'.$svc['resource']['id'], 'project:'.$other->getId()];
        $plan = $this->api('POST', self::PATH, $this->admin, ['mode' => 'delete', 'items' => $this->refs($keys)]);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        $items = $this->byKey($plan);
        self::assertSame('would_change', $items['environment:'.$staging['id']]['outcome']);
        self::assertSame('would_change', $items['project:'.$other->getId()]['outcome']);
        self::assertSame(['skipped', 'bulk.covered_by_selection'], [$items['service:'.$svc['resource']['id']]['outcome'], $items['service:'.$svc['resource']['id']]['reason']['code']], 'the environment takes its service along');
        self::assertSame(['skipped', 'bulk.covered_by_selection'], [$items['environment:'.$otherProduction->getId()]['outcome'], $items['environment:'.$otherProduction->getId()]['reason']['code']]);
        self::assertSame([2, 2, 1, []], [$plan['deletion']['totals']['items'], $plan['deletion']['totals']['cells'], $plan['deletion']['totals']['services'], $plan['deletion']['approvals']['batches']]);
        self::assertSame('plan.bulk_delete_delete', $plan['steps'][0]['key']);

        // the production environment on its own: explained, not deleted
        $alone = $this->api('POST', self::PATH, $this->admin, ['mode' => 'delete', 'items' => $this->refs(['environment:'.$this->production->getId()])]);
        self::assertSame(['skipped', 'environment.production_protected'], [$alone['items'][0]['outcome'], $alone['items'][0]['reason']['code']]);
        self::assertArrayHasKey($staging['cellId'], $this->nexusd->cells, 'a plan changes nothing');
    }

    public function testCapabilityIsCheckedPerItemAndForeignItemsLookLikeMissingOnes(): void
    {
        $staging = $this->staging();
        $viewer = $this->user('viewer@example.test');
        $this->member($viewer, $this->project->getSubscription(), Role::Readonly);
        $plan = $this->api('POST', self::PATH, $viewer, ['mode' => 'delete', 'items' => $this->refs(['environment:'.$staging['id'], 'project:'.$this->project->getId()])]);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['forbidden', 'forbidden'], array_column($plan['items'], 'outcome'));
        $this->api('POST', self::PATH, $viewer, ['mode' => 'delete', 'confirm' => true, 'planHash' => $plan['planHash'], 'items' => $this->refs(['project:'.$this->project->getId()])]);
        self::assertContains($this->statusCode(), [409, 422], 'nothing to do: a forbidden item is never executed');
        self::assertArrayHasKey($staging['cellId'], $this->nexusd->cells);

        // "Endgültig löschen" is for system.purge only: customers and support operators get 403 before anything is looked at
        foreach ([$this->owner, $this->user('support@example.test', true, operatorRole: 'support')] as $who) {
            $this->api('POST', self::PATH, $who, ['mode' => 'purge_now', 'items' => $this->refs(['environment:'.$staging['id']])]);
            self::assertSame(403, $this->statusCode(), $who->getEmail());
        }

        // a stranger: an item of somebody else answers exactly like one that does not exist
        $stranger = $this->user('stranger@example.test');
        $this->customer('Fremd', $stranger);
        $plan = $this->api('POST', self::PATH, $stranger, ['mode' => 'delete', 'items' => $this->refs(['project:'.$this->project->getId(), 'project:01ZZZZZZZZZZZZZZZZZZZZZZZZ'])]);
        self::assertSame(200, $this->statusCode());
        [$foreign, $missing] = $plan['items'];
        self::assertSame(['skipped', 'project.not_found'], [$foreign['outcome'], $foreign['reason']['code']]);
        self::assertSame($missing['reason'], $foreign['reason']);
        self::assertStringNotContainsString($this->project->getName(), json_encode($plan), 'the name of a foreign project never shows');
    }

    public function testBatchesGroupCellsPerServerAndSplitAt64(): void
    {
        $cells = [];
        foreach (['b-node' => 70, 'a-node' => 2] as $node => $n) {
            for ($i = 0; $i < $n; ++$i) {
                $cells[] = ['id' => sprintf('%s-%03d', $node, $i), 'name' => sprintf('c-%s-%03d', $node, $i), 'nodeId' => $node.'-id', 'nodeName' => $node];
            }
        }
        $batches = BulkDeleteController::batches($cells);
        self::assertSame([2, 64, 6], array_map(static fn (array $b) => count($b['cells']), $batches), 'servers in name order, 64 per batch');
        self::assertSame([[1, 3], [2, 3], [3, 3]], array_map(static fn (array $b) => [$b['index'], $b['of']], $batches));
        self::assertSame(['a-node', 'b-node', 'b-node'], array_column($batches, 'nodeName'));
        self::assertSame(['type' => 'environment', 'id' => 'a-node-000'], $batches[0]['targets'][0]);

        // through the API: cells on two servers give one batch (= one signature) each
        $worker = new Node('worker', ['web'], 'http://10.77.0.2:7701', false, null, null, '10.77.0.2', 'online');
        $this->em->persist($worker);
        $this->em->flush();
        $this->fleet->for($worker);
        $remote = $this->project($this->subscription($this->project->getSubscription()->getCustomer(), 'remote'), 'remote', $worker);
        $staging = $this->staging();
        $plan = $this->api('POST', self::PATH, $this->admin, ['mode' => 'purge_now', 'reason' => self::REASON, 'items' => $this->refs(['project:'.$remote->getId(), 'project:'.$this->project->getId()])]);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame(3, $plan['deletion']['totals']['cells']);
        $api = $plan['deletion']['approvals']['batches'];
        self::assertCount(2, $api);
        self::assertSame([[1, 2], [2, 2]], array_map(static fn (array $b) => [$b['index'], $b['of']], $api));
        self::assertSame([2, 1], array_map(static fn (array $b) => count($b['cells']), $api), 'the local server first (2 cells), the worker second');
        self::assertContains('plan.bulk_delete_signatures', array_column($plan['steps'], 'key'));
        self::assertContains($staging['cellId'], array_merge(...array_column($api, 'cells')));
    }

    public function testPurgeNowNeedsOneSignatureForManyCellsAndEveryItemIsAuditedForTheCustomer(): void
    {
        $staging = $this->staging();
        $second = $this->project($this->subscription($this->project->getSubscription()->getCustomer(), 'second'), 'second');
        $keys = ['project:'.$this->project->getId(), 'project:'.$second->getId()];
        $cellIds = [$this->production->getId(), $staging['id'], $this->production($second)->getId()];
        $body = ['mode' => 'purge_now', 'reason' => self::REASON, 'items' => $this->refs($keys)];

        $plan = $this->api('POST', self::PATH, $this->admin, $body);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertCount(1, $plan['deletion']['approvals']['batches'], 'one server, one signature for three cells');
        self::assertSame(3, $plan['deletion']['totals']['cells']);
        $confirm = $body + ['confirm' => true, 'planHash' => $plan['planHash'], 'confirmCount' => 2];

        $this->api('POST', self::PATH, $this->admin, ['confirmCount' => 3] + $confirm);
        $this->assertProblem(422, 'validation.failed');
        $this->api('POST', self::PATH, $this->admin, $confirm);
        $this->assertProblem(403, 'approval.required');
        $this->api('POST', self::PATH, $this->admin, ['approvals' => [$this->batchApproval($this->admin, array_slice($cellIds, 0, 2))]] + $confirm);
        $this->assertProblem(403, 'approval.required'); // one cell is not covered
        self::assertCount(3, $this->nexusd->cells, 'nothing happened yet');

        $withoutReason = $this->api('POST', self::PATH, $this->admin, ['reason' => '', 'approvals' => [$this->batchApproval($this->admin, $cellIds)]] + $confirm);
        $this->assertProblem(422, 'validation.failed'); // the deletion policy asks the operator for a reason
        unset($withoutReason);
        self::assertCount(3, $this->nexusd->cells);

        $job = $this->api('POST', self::PATH, $this->admin, ['approvals' => [$this->batchApproval($this->admin, $cellIds)]] + $confirm);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        $op = $this->api('GET', '/bulk/operations/'.$job['id'], $this->admin);
        self::assertSame(['succeeded', 'deletions', 'purge_now', 2], [$op['status'], $op['resource'], $op['action'], $op['totals']['succeeded']], json_encode($op));
        self::assertSame([], $this->nexusd->cells);
        self::assertNull($this->em->find(Project::class, $this->project->getId()));
        self::assertSame(3, count(array_keys($this->nexusd->log, 'cell.purge_now', true)), 'nexusd gets the one signature once per cell');
        self::assertSame(2, count(array_filter($this->auditActions(), static fn (string $a) => $a === 'project.purged')), 'an audit entry per item');
        self::assertCount(2, $this->api('GET', '/jobs/'.$job['id'].'/log', $this->admin)['entries'], 'step log of the parent: one step per item');

        $seen = array_values(array_filter($this->listed("/subscriptions/{$this->project->getSubscription()->getId()}/audit?action=project.purged", $this->owner), static fn (array $e) => $e['action'] === 'project.purged'));
        self::assertCount(1, $seen);
        self::assertSame(self::REASON, $seen[0]['metadata']['purge_reason']);
    }

    public function testOneFailingItemDoesNotStopTheOthersAndIsReportedPerItem(): void
    {
        $a = $this->staging(null, 'Alpha');
        $b = $this->staging(null, 'Beta');
        $c = $this->staging(null, 'Gamma');
        $body = ['mode' => 'purge_now', 'reason' => self::REASON, 'items' => $this->refs(['environment:'.$a['id'], 'environment:'.$b['id'], 'environment:'.$c['id']])];
        $plan = $this->api('POST', self::PATH, $this->admin, $body);
        $confirm = $body + ['confirm' => true, 'planHash' => $plan['planHash'], 'confirmCount' => 3, 'approvals' => [$this->batchApproval($this->admin, [$a['id'], $b['id'], $c['id']])]];
        $this->nexusd->failuresOnce['cell.purge_now'] = new \App\Nexusd\NexusdException('cell.busy', 400); // nexusd refuses the first cell, the others go through

        $job = $this->api('POST', self::PATH, $this->admin, $confirm);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        $op = $this->api('GET', '/bulk/operations/'.$job['id'], $this->admin);
        $statuses = array_column($op['items'], 'status');
        sort($statuses);
        self::assertSame(['failed', 'succeeded', 'succeeded'], $statuses, json_encode($op));
        self::assertSame('partial', $op['status']);
        $failed = array_values(array_filter($op['items'], static fn (array $i) => $i['status'] === 'failed'))[0];
        self::assertNotNull($failed['error']['code'], 'the reason is reported for that item');
        self::assertCount(1, array_filter([$a, $b, $c], fn (array $e) => isset($this->nexusd->cells[$e['cellId']])), 'exactly the failed item is still there');
        self::assertContains('failed', array_column($this->api('GET', '/jobs/'.$job['id'].'/log', $this->admin)['entries'], 'status'), 'the step log of the parent names it');
    }

    public function testNormalDeleteKeepsTheRetentionAuditsPerItemAndDemandsAReasonOfOperators(): void
    {
        $a = $this->staging(null, 'Alpha');
        $b = $this->staging(null, 'Beta');
        $body = ['mode' => 'delete', 'items' => $this->refs(['environment:'.$a['id'], 'environment:'.$b['id']])];
        $plan = $this->api('POST', self::PATH, $this->admin, $body);
        self::assertSame([2, 0], [$plan['totals']['wouldChange'], count($plan['deletion']['approvals']['batches'])], 'no signature for the retention path');

        $this->api('POST', self::PATH, $this->admin, $body + ['confirm' => true, 'planHash' => $plan['planHash']]);
        $this->assertProblem(422, 'validation.failed'); // a reason is the policy of the operator
        $withReason = $body + ['reason' => self::REASON];
        $plan2 = $this->api('POST', self::PATH, $this->admin, $withReason);
        $job = $this->api('POST', self::PATH, $this->admin, $withReason + ['confirm' => true, 'planHash' => $plan2['planHash']]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        $this->em->clear();
        foreach ([$a, $b] as $env) {
            self::assertTrue($this->em->find(Environment::class, $env['id'])?->isPendingDeletion(), 'marked, recoverable');
        }
        $seen = array_values(array_filter($this->listed("/subscriptions/{$this->project->getSubscription()->getId()}/audit?action=environment.deleted", $this->owner), static fn (array $e) => $e['action'] === 'environment.deleted'));
        self::assertCount(2, $seen);
        self::assertSame([self::REASON, 'environment'], [$seen[0]['metadata']['delete_reason'], $seen[0]['metadata']['deleted_kind']]);

        // the second time they are pending already: skipped in "delete", included in "purge_now"
        $again = $this->api('POST', self::PATH, $this->admin, $body);
        self::assertSame(['skipped', 'skipped'], array_column($again['items'], 'outcome'));
        $now = $this->api('POST', self::PATH, $this->admin, ['mode' => 'purge_now', 'reason' => self::REASON] + $body);
        self::assertSame(['would_change', 'would_change'], array_column($now['items'], 'outcome'));
    }

    public function testMoreThan200ItemsAndUnknownTypesAreRefused(): void
    {
        $items = array_map(static fn (int $i) => ['type' => 'service', 'id' => 'x'.$i], range(1, 201));
        $this->api('POST', self::PATH, $this->admin, ['mode' => 'delete', 'items' => $items]);
        self::assertSame(422, $this->statusCode());
        $this->api('POST', self::PATH, $this->admin, ['mode' => 'delete', 'items' => [['type' => 'mailbox', 'id' => 'x']]]);
        self::assertSame(422, $this->statusCode());
    }
}
