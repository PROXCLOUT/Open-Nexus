<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\AuditEvent;
use App\Entity\Backup;
use App\Entity\Environment;
use App\Entity\Project;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Entity\User;
use App\Tests\ApiTestCase;

/** "Endgültig löschen" (ADR-0021 addendum): capability `system.purge`, plan, reason and typed name, second signature kept, same cleanup as the normal purge, audit visible to the customer. */
final class PurgeNowTest extends ApiTestCase
{
    private User $owner;
    private User $admin;
    private Environment $production;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('owner@example.test');
        $this->admin = $this->user('admin@example.test', operator: true);
        $this->production = $this->environment($this->customer('Demo', $this->owner), 'demo', $this->plan('P', limits: ['maxProjects' => 3, 'maxEnvironmentsPerProject' => 3, 'maxServices' => 5, 'maxDatabases' => 2]));
        $this->project = $this->production->getProject();
    }

    /** @return array<string, mixed> */
    private function staging(): array
    {
        $job = $this->api('POST', "/projects/{$this->project->getId()}/environments", $this->owner, ['name' => 'Staging', 'kind' => 'staging', 'confirm' => true]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $this->api('GET', '/jobs/'.$job['id'], $this->owner)['status'], json_encode($job));

        return $this->api('GET', '/environments/'.$job['resource']['id'], $this->owner);
    }

    /** @return array<string, mixed> */
    private function body(string $name, array $more = []): array
    {
        return ['reason' => 'Vertrag beendet, Kunde hat Löschung verlangt', 'confirmName' => $name] + $more;
    }

    /** @return list<string> */
    private function auditActions(): array
    {
        return array_map(static fn (AuditEvent $e) => $e->toArray()['action'] ?? '', $this->em->getRepository(AuditEvent::class)->findAll());
    }

    public function testOnlyRolesWithTheCapabilityMayPurgeAndTheCustomerNeverCan(): void
    {
        $staging = $this->staging();
        $path = "/environments/{$staging['id']}/purge-now";
        $denied = [
            'owner' => $this->owner,
            'support' => $this->user('support@example.test', true, operatorRole: 'support'),
            'technician' => $this->user('tech@example.test', true, operatorRole: 'technician'),
            'readonly' => $this->user('ro@example.test', true, operatorRole: 'readonly'),
        ];
        foreach ($denied as $who => $user) {
            $this->api('POST', $path, $user, ['reason' => 'test reason']);
            self::assertSame(403, $this->statusCode(), $who);
            self::assertSame('system.purge', $this->lastProblem()['params']['capability'] ?? null, $who);
        }
        foreach (['/projects/'.$this->project->getId().'/purge-now', '/subscriptions/'.$this->project->getSubscription()->getId().'/purge-now'] as $other) {
            $this->api('POST', $other, $denied['support'], ['reason' => 'test reason']);
            self::assertSame(403, $this->statusCode(), $other);
        }

        $this->api('POST', $path, $this->admin, ['reason' => 'test reason']);
        self::assertSame(200, $this->statusCode(), 'the administrator holds it by default');

        // a custom role gets it only when someone puts it in
        $without = $this->api('POST', '/system/operator-roles', $this->admin, ['name' => 'Betrieb', 'capabilities' => ['project.read', 'project.manage']]);
        $with = $this->api('POST', '/system/operator-roles', $this->admin, ['name' => 'Aufraeumer', 'capabilities' => ['project.read', 'system.purge']]);
        self::assertSame(201, $this->statusCode(), json_encode($this->lastProblem()));
        foreach ([[$without['id'], 403], [$with['id'], 200]] as $i => [$roleId, $status]) {
            $user = $this->user("custom{$i}@example.test", true);
            $this->api('PUT', "/system/operators/{$user->getId()}/role", $this->admin, ['roleId' => $roleId]);
            $this->api('POST', $path, $user, ['reason' => 'test reason']);
            self::assertSame($status, $this->statusCode(), $roleId);
        }
    }

    public function testPlanListsWhatIsDestroyedAndNeedsReasonAndTheTypedName(): void
    {
        $staging = $this->staging();
        $path = "/environments/{$staging['id']}/purge-now";
        $this->api('POST', $path, $this->admin, []);
        $this->assertProblem(422, 'validation.failed');

        $plan = $this->api('POST', $path, $this->admin, ['reason' => 'Aufräumen nach Test']);
        self::assertSame([200, 'environment.purge_now', true], [$this->statusCode(), $plan['action'], $plan['destructive']]);
        self::assertSame(['plan.purge_now_environment', 'plan.purge_now_reason', 'plan.purge_now_irreversible', 'plan.purge_now_second_signature'], array_column($plan['steps'], 'key'));
        self::assertSame(['Staging', 0, 0, 0], [$plan['steps'][0]['params']['name'], $plan['steps'][0]['params']['services'], $plan['steps'][0]['params']['domains'], $plan['steps'][0]['params']['backups']]);
        self::assertSame('Aufräumen nach Test', $plan['steps'][1]['params']['reason']);
        self::assertArrayHasKey($staging['cellId'], $this->nexusd->cells, 'the plan changes nothing');

        $this->api('POST', $path, $this->admin, ['confirm' => true, 'reason' => 'Aufräumen nach Test']);
        $this->assertProblem(422, 'validation.failed');
        $this->api('POST', $path, $this->admin, ['confirm' => true, 'reason' => 'Aufräumen nach Test', 'confirmName' => 'falsch']);
        $this->assertProblem(422, 'validation.failed');
        self::assertArrayHasKey($staging['cellId'], $this->nexusd->cells);

        $this->api('POST', "/environments/{$this->production->getId()}/purge-now", $this->admin, ['reason' => 'Aufräumen nach Test']);
        $this->assertProblem(409, 'environment.production_protected');
    }

    public function testImmediatePurgeKeepsTheSecondSignatureAndRunsTheSameCleanupAsTheNormalPurge(): void
    {
        $a = $this->staging();
        $this->api('DELETE', '/environments/'.$a['id'], $this->owner, ['confirm' => true]);
        $path = "/environments/{$a['id']}/purge-now";

        // already pending, but inside the grace period: the normal purge refuses, "Endgültig löschen" does not
        $this->api('POST', "/environments/{$a['id']}/purge", $this->owner, ['confirm' => true]);
        $this->assertProblem(409, 'environment.grace_period_active');
        $this->api('POST', $path, $this->admin, $this->body('Staging') + ['confirm' => true]);
        $this->assertProblem(403, 'approval.required');
        $this->api('POST', $path, $this->admin, $this->body('Staging') + ['confirm' => true] + $this->approval($this->admin, 'cell.purge', ['type' => 'environment', 'id' => $a['id']]));
        $this->assertProblem(403, 'approval.invalid'); // the signature of the normal purge is no approval to skip the grace period
        self::assertArrayHasKey($a['cellId'], $this->nexusd->cells);
        $job = $this->api('POST', $path, $this->admin, $this->body('Staging') + ['confirm' => true] + $this->approval($this->admin, 'cell.purge_now', ['type' => 'environment', 'id' => $a['id']]));
        self::assertSame([202, 'succeeded'], [$this->statusCode(), $job['status']], json_encode($job));
        $now = array_search('cell.purge_now', $this->nexusd->log, true);
        self::assertSame($this->authenticator($this->admin)->credentialId, $this->nexusd->approvals[$now]['credentialId'], 'the assertion is forwarded for nexusd to verify');
        self::assertArrayNotHasKey($a['cellId'], $this->nexusd->cells);
        $this->api('GET', '/environments/'.$a['id'], $this->owner);
        self::assertSame(404, $this->statusCode());

        // the scheduled way for a second environment: same result in nexusd and in the database
        $b = $this->staging();
        $svc = $this->api('POST', "/environments/{$b['id']}/services", $this->owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        self::assertSame('succeeded', $svc['status'], json_encode($svc));
        $this->api('DELETE', '/environments/'.$b['id'], $this->owner, ['confirm' => true]);
        $past = (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s');
        $this->em->getConnection()->executeStatement('UPDATE environments SET purge_after = ? WHERE id = ?', [$past, $b['id']]);
        $this->nexusd->cells[$b['cellId']]['purgeAfter'] = '2020-01-01T00:00:00Z';
        $this->api('POST', "/environments/{$b['id']}/purge", $this->owner, ['confirm' => true] + $this->approval($this->owner, 'cell.purge', ['type' => 'environment', 'id' => $b['id']]));
        self::assertSame(202, $this->statusCode());
        self::assertArrayNotHasKey($b['cellId'], $this->nexusd->cells);

        // a third one that is still active: marked and purged in one job
        $c = $this->staging();
        $this->api('POST', "/environments/{$c['id']}/services", $this->owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $this->em->clear();
        $this->api('POST', "/environments/{$c['id']}/purge-now", $this->admin, $this->body('Staging') + ['confirm' => true] + $this->approval($this->admin, 'cell.purge_now', ['type' => 'environment', 'id' => $c['id']]));
        self::assertSame(202, $this->statusCode(), json_encode($this->lastProblem()));
        $log = $this->nexusd->log;
        self::assertLessThan(array_search('cell.purge_now', array_reverse($log, true), true), array_search('cell.delete', array_reverse($log, true), true) ?: 0, 'marked first, then purged');
        self::assertArrayNotHasKey($c['cellId'], $this->nexusd->cells);
        foreach ([$b['id'], $c['id']] as $id) {
            self::assertNull($this->em->find(Environment::class, $id));
            self::assertSame(0, $this->em->getRepository(Service::class)->count(['environment' => $id]), 'no service rows left');
            self::assertSame(0, $this->em->getRepository(Backup::class)->count(['environment' => $id]));
        }
        self::assertSame('active', $this->api('GET', "/environments/{$this->production->getId()}", $this->owner)['status'], 'only the chosen environment goes');
    }

    public function testAuditHasActorAndReasonAndTheCustomerSeesIt(): void
    {
        $a = $this->staging();
        $this->api('POST', "/environments/{$a['id']}/purge-now", $this->admin, $this->body('staging') + ['confirm' => true] + $this->approval($this->admin, 'cell.purge_now', ['type' => 'environment', 'id' => $a['id']]));
        self::assertSame(202, $this->statusCode(), json_encode($this->lastProblem()));
        self::assertContains('environment.purged', $this->auditActions());
        self::assertContains('environment.purge_now', $this->auditActions());

        $seen = array_values(array_filter($this->items("/subscriptions/{$this->project->getSubscription()->getId()}/audit?action=environment.purged", $this->owner), static fn (array $e) => $e['action'] === 'environment.purged'));
        self::assertCount(1, $seen, 'the customer sees the immediate deletion in the log');
        self::assertSame('Vertrag beendet, Kunde hat Löschung verlangt', $seen[0]['metadata']['purge_reason']);
        self::assertSame('environment', $seen[0]['metadata']['purged_kind']);
        self::assertSame($this->admin->getId(), $seen[0]['actor']['id']);
    }

    public function testProjectPurgeNowNeedsOneSignaturePerCellAndSubscriptionPurgeEndsBilling(): void
    {
        $staging = $this->staging();
        $path = "/projects/{$this->project->getId()}/purge-now";
        $plan = $this->api('POST', $path, $this->admin, ['reason' => 'Kunde ausgezogen']);
        self::assertSame(['plan.purge_now_project', 'plan.purge_now_reason', 'plan.purge_now_irreversible', 'plan.purge_now_second_signature_per_cell'], array_column($plan['steps'], 'key'));
        self::assertSame(2, $plan['steps'][3]['params']['cells']);

        $one = $this->approval($this->admin, 'cell.purge_now', ['type' => 'environment', 'id' => $staging['id']]);
        $this->api('POST', $path, $this->admin, $this->body($this->project->getName()) + ['confirm' => true] + $one);
        $this->assertProblem(403, 'approval.required');
        self::assertArrayHasKey($staging['cellId'], $this->nexusd->cells);

        $approvals = [
            $this->approval($this->admin, 'cell.purge_now', ['type' => 'environment', 'id' => $staging['id']])['approval'],
            $this->approval($this->admin, 'cell.purge_now', ['type' => 'environment', 'id' => $this->production->getId()])['approval'],
        ];
        $subscriptionId = $this->project->getSubscription()->getId();
        $job = $this->api('POST', $path, $this->admin, $this->body($this->project->getName()) + ['confirm' => true, 'approvals' => $approvals]);
        self::assertSame([202, 'succeeded'], [$this->statusCode(), $job['status']], json_encode($job));
        self::assertSame([], $this->nexusd->cells);
        self::assertNull($this->em->find(Project::class, $this->project->getId()));
        self::assertContains('project.purged', $this->auditActions());

        // the subscription (its last project is gone): immediate purge of an empty subscription needs no signature, removes it and ends billing
        $this->em->clear();
        $subscription = $this->em->find(Subscription::class, $subscriptionId);
        self::assertNotNull($subscription);
        $sub = "/subscriptions/{$subscriptionId}/purge-now";
        $plan = $this->api('POST', $sub, $this->admin, ['reason' => 'Vertrag beendet']);
        self::assertSame('plan.purge_now_subscription', $plan['steps'][0]['key']);
        $this->api('POST', $sub, $this->admin, ['reason' => 'Vertrag beendet', 'confirm' => true, 'confirmName' => $subscription->getName()]);
        self::assertSame(202, $this->statusCode(), json_encode($this->lastProblem()));
        $this->em->clear();
        self::assertNull($this->em->find(Subscription::class, $subscriptionId));
        self::assertContains('subscription.purged', $this->auditActions());
    }

    public function testTokensAndServiceAccountsNeverHoldTheCapability(): void
    {
        $account = $this->api('POST', '/system/service-accounts', $this->admin, ['name' => 'Aufraeumbot', 'capabilities' => ['project.read', 'system.purge'], 'scope' => ['level' => 'platform']]);
        self::assertSame(422, $this->statusCode(), json_encode($account));
        self::assertSame('serviceaccount.capability_not_allowed', $this->lastProblem()['code'] ?? null);
    }
}
