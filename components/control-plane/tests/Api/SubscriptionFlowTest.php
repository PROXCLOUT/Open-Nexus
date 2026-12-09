<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Customer;
use App\Entity\Environment;
use App\Entity\Job;
use App\Entity\Membership;
use App\Entity\Node;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Entity\User;
use App\Security\Role;
use App\Tests\ApiTestCase;
use Symfony\Component\Mailer\MailerInterface;

final class SubscriptionFlowTest extends ApiTestCase
{
    private function worker(string $name = 'worker', string $status = 'online', array $roles = ['web']): Node
    {
        $node = new Node($name, $roles, 'http://10.77.0.2:7701', false, null, $status);
        $node->recordBaseline(['ok' => true, 'checks' => []]); // an admitted worker has passed its baseline (placement needs it)
        $this->em->persist($node);
        $this->em->flush();

        return $node;
    }

    public function testListsUseTheEnvelopeAndValidateSort(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        foreach (['Bravo', 'Alpha', 'Charlie'] as $name) {
            $this->plan($name);
        }

        $page = $this->api('GET', '/plans?perPage=2&sort=-name', $operator);
        self::assertSame(['items', 'total', 'page', 'perPage'], array_keys($page));
        self::assertSame([3, 1, 2], [$page['total'], $page['page'], $page['perPage']]);
        self::assertSame(['Charlie', 'Bravo'], array_column($page['items'], 'name'));
        self::assertSame(['Alpha'], array_column($this->api('GET', '/plans?perPage=2&page=2&sort=-name', $operator)['items'], 'name'));
        self::assertSame(['Bravo'], array_column($this->api('GET', '/plans?q=brav', $operator)['items'], 'name'));

        $this->api('GET', '/plans?sort=password', $operator);
        $this->assertProblem(422, 'validation.failed');
        $this->api('GET', '/plans?perPage=101', $operator);
        $this->assertProblem(422, 'validation.failed');
    }

    public function testOperatorManagesPlans(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $limits = ['cpu' => 1, 'memoryMB' => 512, 'diskGB' => 5, 'maxServices' => 2, 'maxDomains' => 2, 'maxDatabases' => 1, 'backupRetentionDays' => 7, 'maxProjects' => 2, 'maxEnvironmentsPerProject' => 1, 'buildCpu' => 1, 'buildMemoryMB' => 512, 'buildDiskGB' => 2, 'buildTimeoutMinutes' => 5];

        $plan = $this->api('POST', '/plans', $operator, ['name' => 'Mini', 'limits' => $limits]);
        self::assertSame(201, $this->statusCode());
        self::assertEquals(1.0, $plan['limits']['cpu']);
        self::assertFalse($plan['selfService']);
        $this->api('POST', '/plans', $operator, ['name' => 'Mini', 'limits' => $limits]);
        $this->assertProblem(409, 'serviceplan.exists');
        $this->api('POST', '/plans', $operator, ['name' => 'Bad', 'limits' => ['cpu' => 0] + $limits]);
        $this->assertProblem(422, 'validation.failed');

        $this->api('PUT', '/plans/'.$plan['id'], $operator, ['name' => 'Mini 2', 'limits' => ['maxServices' => 5] + $limits, 'selfService' => true]);
        self::assertSame(5, $this->api('GET', '/plans/'.$plan['id'], $operator)['limits']['maxServices']);

        $this->subscription($this->customer('Demo'), 'demo', $this->em->find(\App\Entity\ServicePlan::class, $plan['id']));
        $this->api('DELETE', '/plans/'.$plan['id'], $operator);
        $this->assertProblem(409, 'serviceplan.in_use');
    }

    public function testCustomersSeeSelfServicePlansAndTheirOwn(): void
    {
        $owner = $this->user('owner@example.test');
        $this->plan('Hidden');
        $this->plan('Public', selfService: true);
        $own = $this->plan('Own');
        $this->subscription($this->customer('Demo', $owner), 'demo', $own);

        self::assertEqualsCanonicalizing(['Public', 'Own'], array_column($this->items('/plans', $owner), 'name'));
        $hidden = $this->em->getRepository(\App\Entity\ServicePlan::class)->findOneBy(['name' => 'Hidden']);
        $this->api('GET', '/plans/'.$hidden->getId(), $owner);
        self::assertSame(404, $this->statusCode());
        $this->api('POST', '/plans', $owner, ['name' => 'X']);
        self::assertSame(403, $this->statusCode());
    }

    public function testInvitationFlow(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $mailer = $this->captureMails();

        $customer = $this->api('POST', '/customers', $operator, ['name' => 'Bäckerei', 'kind' => 'company', 'contactEmail' => 'info@baeckerei.example', 'notes' => 'VIP', 'owner' => ['email' => 'Chef@Baeckerei.example', 'name' => 'Chef']]);
        self::assertSame(201, $this->statusCode());
        self::assertSame('VIP', $customer['notes']);
        self::assertSame(1, $customer['summary']['users']);
        self::assertContains('customer.delete', $customer['permissions']);
        self::assertCount(1, $mailer->mails);
        self::assertSame('chef@baeckerei.example', $mailer->mails[0]->getTo()[0]->getAddress());
        preg_match('~/set-password#token=([a-f0-9]+)~', $mailer->mails[0]->getTextBody(), $m);

        $users = $this->items("/customers/{$customer['id']}/users", $operator);
        self::assertSame([['email' => 'chef@baeckerei.example', 'role' => 'owner', 'status' => 'invited']], array_map(static fn (array $u) => array_intersect_key($u, array_flip(['email', 'role', 'status'])), $users));
        $this->api('POST', '/auth/login', null, ['email' => 'chef@baeckerei.example', 'password' => '']);
        self::assertSame(422, $this->statusCode()); // an invited account has no password: no login

        $this->api('POST', '/auth/set-password', null, ['token' => $m[1], 'password' => 'short']);
        self::assertSame(422, $this->statusCode());
        $login = $this->api('POST', '/auth/set-password', null, ['token' => $m[1], 'password' => 'a-long-password-1', 'name' => 'Der Chef']);
        self::assertSame(200, $this->statusCode());
        $me = $this->api('GET', '/me', null, [], ['HTTP_AUTHORIZATION' => 'Bearer '.$login['token']]);
        self::assertSame('Der Chef', $me['name']);
        self::assertSame('customer', $me['memberships'][0]['scope']);

        $this->api('POST', '/auth/set-password', null, ['token' => $m[1], 'password' => 'a-long-password-1']);
        $this->assertProblem(404, 'password_link.invalid'); // one-time
        $this->api('POST', '/auth/set-password', null, ['token' => 'nope', 'password' => 'a-long-password-1']);
        $this->assertProblem(404, 'password_link.invalid');
    }

    public function testCustomerUsersRolesAndLastOwner(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $owner = $this->user('owner@example.test');
        $customer = $this->customer('Demo', $owner);
        $this->captureMails();

        $this->api('POST', "/customers/{$customer->getId()}/users", $owner, ['email' => 'admin@example.test', 'role' => 'admin']);
        self::assertSame(201, $this->statusCode());
        $this->api('POST', "/customers/{$customer->getId()}/users", $owner, ['email' => 'admin@example.test', 'role' => 'admin']);
        $this->assertProblem(409, 'user.exists');
        $this->api('POST', "/customers/{$customer->getId()}/users", $owner, ['email' => 'x@example.test', 'role' => 'developer']);
        self::assertSame(422, $this->statusCode()); // developer is a subscription role

        $this->api('PATCH', "/customers/{$customer->getId()}/users/{$owner->getId()}", $operator, ['role' => 'admin']);
        $this->assertProblem(409, 'customer.last_owner');
        $this->api('DELETE', "/customers/{$customer->getId()}/users/{$owner->getId()}", $operator);
        $this->assertProblem(409, 'customer.last_owner');
        $this->api('DELETE', "/customers/{$customer->getId()}/users/unknown", $operator);
        $this->assertProblem(404, 'user.not_found');
    }

    public function testOwnerBooksAPlanSelfServiceAndTheFirstProjectGetsItsCell(): void
    {
        $owner = $this->user('owner@example.test');
        $customer = $this->customer('Bäckerei Müller', $owner);
        $hidden = $this->plan('Hidden');
        $public = $this->plan('Public', selfService: true);

        $this->api('POST', '/subscriptions', $owner, ['customerId' => $customer->getId(), 'planId' => $hidden->getId(), 'name' => 'Website']);
        $this->assertProblem(404, 'serviceplan.not_found');

        $job = $this->api('POST', '/subscriptions', $owner, ['customerId' => $customer->getId(), 'planId' => $public->getId(), 'name' => 'Bäckerei Müller', 'initialProject' => ['name' => 'Website']]);
        self::assertSame(202, $this->statusCode());
        self::assertSame('succeeded', $job['status']);
        self::assertSame('subscription', $job['resource']['type']);
        self::assertStringEndsWith($job['id'], (string) $this->client->getResponse()->headers->get('Location'));

        $subscription = $this->api('GET', '/subscriptions/'.$job['resource']['id'], $owner);
        self::assertSame(['active', 1, 'standard'], [$subscription['status'], $subscription['projectCount'], $subscription['securityTier']]);
        self::assertArrayNotHasKey('slug', $subscription, 'a subscription is no cell');
        self::assertContains('subscription.delete', $subscription['permissions']);
        self::assertNotContains('subscription.limits', $subscription['permissions']);

        $project = $this->items("/subscriptions/{$subscription['id']}/projects", $owner)[0];
        self::assertSame(['website', 'active'], [$project['slug'], $project['status']]);
        $environment = $this->items("/projects/{$project['id']}/environments", $owner)[0];
        self::assertSame(['production', 'active', 'c-'.strtolower($environment['id'])], [$environment['kind'], $environment['status'], $environment['cellId']]);
        self::assertArrayHasKey($environment['cellId'], $this->nexusd->cells);
        self::assertSame('Website - production', $this->nexusd->cells[$environment['cellId']]['label']);

        $second = $this->api('POST', '/subscriptions', $owner, ['customerId' => $customer->getId(), 'planId' => $public->getId(), 'name' => 'Zweite']);
        self::assertSame(0, $this->api('GET', '/subscriptions/'.$second['resource']['id'], $owner)['projectCount']);
    }

    public function testProvisioningFailureMarksTheProject(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $customer = $this->customer('Demo');
        $this->nexusd->failures['cell.create'] = new \App\Nexusd\NexusdException('op.invalid', 400);

        $job = $this->api('POST', '/subscriptions', $operator, ['customerId' => $customer->getId(), 'planId' => $this->plan()->getId(), 'name' => 'Demo']);
        $project = $this->api('POST', "/subscriptions/{$job['resource']['id']}/projects", $operator, ['name' => 'Shop']);
        self::assertSame('failed', $this->api('GET', '/jobs/'.$project['id'], $operator)['status']);
        self::assertSame('error', $this->api('GET', '/projects/'.$project['resource']['id'], $operator)['status']);
    }

    public function testPlacementPicksTheNodeWithFewestCellsAndHonoursRolesAndStatus(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $subscription = $this->subscription($this->customer('Demo'), 'demo');
        $worker = $this->worker();
        $this->project($subscription, 'one'); // local now holds one cell
        $path = "/subscriptions/{$subscription->getId()}/projects";

        $job = $this->api('POST', $path, $operator, ['name' => 'Two']);
        self::assertSame($worker->getId(), $this->api('GET', '/projects/'.$job['resource']['id'], $operator)['nodeId']);
        $environment = $this->items('/projects/'.$job['resource']['id'].'/environments', $operator)[0];
        self::assertArrayHasKey($environment['cellId'], $this->fleet->at($worker->getEndpoint())->cells);

        $worker = $this->em->find(Node::class, $worker->getId());
        $worker->setStatus('offline');
        $this->em->flush();
        $this->api('POST', $path, $operator, ['name' => 'Three', 'nodeId' => $worker->getId()]);
        $this->assertProblem(409, 'node.offline');
        $worker = $this->em->find(Node::class, $worker->getId());
        $worker->setStatus('online');
        $worker->rename('worker', ['db']);
        $this->em->flush();
        $this->api('POST', $path, $operator, ['name' => 'Three', 'nodeId' => $worker->getId()]);
        $this->assertProblem(422, 'node.role_missing');
    }

    public function testChangePlanAndLimitOverridesArePlannedThenConfirmedAndReachTheCells(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $owner = $this->user('owner@example.test');
        $environment = $this->environment($this->customer('Demo', $owner), 'demo', $this->plan('Small', limits: ['maxServices' => 1]));
        $big = $this->plan('Big', limits: ['maxServices' => 10, 'memoryMB' => 4096]);
        $path = "/subscriptions/{$environment->subscriptionId()}";

        $this->api('POST', $path.'/change-plan', $owner, ['planId' => $big->getId()]);
        self::assertSame(403, $this->statusCode()); // only operators change plans
        $plan = $this->api('POST', $path.'/change-plan', $operator, ['planId' => $big->getId()]);
        self::assertSame(200, $this->statusCode());
        self::assertSame('subscription.change_plan', $plan['action']);
        self::assertSame('Small', $this->api('GET', $path, $operator)['planName']);

        $job = $this->api('POST', $path.'/change-plan', $operator, ['planId' => $big->getId(), 'confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame('succeeded', $job['status']);
        self::assertSame(10, $this->api('GET', $path, $operator)['limits']['maxServices']);
        $update = $this->nexusd->callsOf('cell.update_limits')[0];
        self::assertSame([$environment->cellId(), 4096], [$update['name'], $update['limits']['memoryMB']]);

        $this->api('PUT', $path.'/limit-overrides', $operator, ['overrides' => ['memoryMB' => 2048], 'confirm' => true]);
        $view = $this->api('GET', $path, $operator);
        self::assertSame(2048, $view['limits']['memoryMB']);
        self::assertSame(['memoryMB' => 2048], $view['limitOverrides']);
        self::assertSame(2048, $this->nexusd->callsOf('cell.update_limits')[1]['limits']['memoryMB']);
        $this->api('PUT', $path.'/limit-overrides', $operator, ['overrides' => ['bogus' => 1], 'confirm' => true]);
        self::assertSame(422, $this->statusCode());

        $environment = $this->em->find(Environment::class, $environment->getId());
        $this->em->persist(new Service($environment, 'a', 'website', []));
        $this->em->persist(new Service($environment, 'b', 'website', []));
        $this->em->flush();
        $this->api('PUT', $path.'/limit-overrides', $operator, ['overrides' => ['maxServices' => 1], 'confirm' => true]);
        $this->assertProblem(409, 'subscription.limits_below_usage');
        self::assertSame('services', $this->lastProblem()['params']['resource']);
    }

    public function testSuspendAndResumeSubscriptionAndCustomer(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $owner = $this->user('owner@example.test');
        $customer = $this->customer('Demo', $owner);
        $oneEnv = $this->environment($customer, 'one');
        $twoEnv = $this->environment($customer, 'two');
        $one = $oneEnv->getSubscription();
        $two = $twoEnv->getSubscription();
        $web = new Service($oneEnv, 'web', 'website', ['runtime' => 'php', 'source' => null, 'documentRoot' => '.']);
        $web->setStatus('online');
        $this->em->persist($web);
        $this->em->flush();
        $this->nexusd->services[$oneEnv->cellId()][$web->getWorkload()] = ['kind' => 'website', 'state' => 'running', 'health' => 'healthy', 'revision' => 'r', 'restarts' => 0, 'env' => []];

        // single subscription
        $this->api('POST', "/subscriptions/{$two->getId()}/suspend", $operator, ['confirm' => true]);
        self::assertSame('suspended', $this->api('GET', "/subscriptions/{$two->getId()}", $operator)['status']);
        $this->api('POST', "/subscriptions/{$two->getId()}/suspend", $operator);
        $this->assertProblem(409, 'subscription.suspended');
        self::assertSame('stopped', $this->nexusd->cells[$twoEnv->cellId()]['state']);
        self::assertSame('suspended', $this->api('GET', "/environments/{$twoEnv->getId()}", $operator)['status']);

        // customer: stops the running one, leaves the individually suspended one alone on resume
        $plan = $this->api('POST', "/customers/{$customer->getId()}/suspend", $operator);
        self::assertSame('customer.suspend', $plan['action']);
        $this->api('POST', "/customers/{$customer->getId()}/suspend", $operator, ['confirm' => true]);
        self::assertSame('suspended', $this->api('GET', "/customers/{$customer->getId()}", $operator)['status']);
        $view = $this->api('GET', "/subscriptions/{$one->getId()}", $operator);
        self::assertSame(['suspended', 'customer'], [$view['status'], $view['suspendedBy']]);
        $this->api('POST', "/customers/{$customer->getId()}/suspend", $operator);
        $this->assertProblem(409, 'customer.suspended');
        $this->api('POST', '/subscriptions', $owner, ['customerId' => $customer->getId(), 'planId' => $this->plan('P', true)->getId(), 'name' => 'New']);
        $this->assertProblem(409, 'customer.suspended');
        $this->api('POST', "/subscriptions/{$one->getId()}/resume", $operator, ['confirm' => true]);
        $this->assertProblem(409, 'customer.suspended');

        $this->api('POST', "/customers/{$customer->getId()}/resume", $operator, ['confirm' => true]);
        self::assertSame('active', $this->api('GET', "/subscriptions/{$one->getId()}", $operator)['status']);
        self::assertSame('active', $this->api('GET', "/environments/{$oneEnv->getId()}", $operator)['status']);
        self::assertSame('suspended', $this->api('GET', "/subscriptions/{$two->getId()}", $operator)['status']);
        self::assertSame('online', $this->api('GET', "/services/{$web->getId()}", $operator)['status']);
        self::assertSame('running', $this->nexusd->services[$oneEnv->cellId()][$web->getWorkload()]['state']);
        $this->api('POST', "/customers/{$customer->getId()}/resume", $operator);
        $this->assertProblem(409, 'customer.not_suspended');
    }

    public function testMovingAProjectMovesAllItsCellsAndDrainMovesThemBack(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $production = $this->environment($this->customer('Demo'), 'demo');
        $project = $production->getProject();
        $staging = new Environment($project, 'staging', 'staging');
        $staging->setStatus('active');
        $this->em->persist($staging);
        $this->em->flush();
        $this->createCell($staging);
        $worker = $this->worker();
        $target = $this->fleet->at($worker->getEndpoint());
        $path = "/projects/{$project->getId()}/move";

        $this->api('POST', $path, $operator, ['nodeId' => $this->local->getId()]);
        $this->assertProblem(409, 'project.same_node');
        $plan = $this->api('POST', $path, $operator, ['nodeId' => $worker->getId()]);
        self::assertSame('project.move', $plan['action']);
        self::assertSame(['plan.backup_before', 'plan.move_project', 'plan.downtime_short'], array_column($plan['steps'], 'key'));

        $job = $this->api('POST', $path, $operator, ['nodeId' => $worker->getId(), 'confirm' => true]);
        self::assertSame('succeeded', $job['status']);
        self::assertSame($worker->getId(), $this->api('GET', "/projects/{$project->getId()}", $operator)['nodeId']);
        foreach ([$production, $staging] as $environment) {
            self::assertArrayHasKey($environment->cellId(), $target->cells, 'every cell moves together, under the same name');
            self::assertSame('pending_deletion', $this->nexusd->cells[$environment->cellId()]['state'], 'the old cell is only marked');
        }
        self::assertContains('cell.import', $target->log);
        // ADR-0029 MN-30: the worker has no route to the main server; the relay carried each export into its staging area
        self::assertContains('cell.import.prepare', $target->log);
        self::assertCount(2, static::getContainer()->get(\App\Tests\Support\FakeRelayGateway::class)->transfers);
        self::assertArrayHasKey('importId', $target->args[array_search('cell.import', $target->log, true)]['from']);

        // drain moves everything back to the only other online node
        self::assertSame(2, $this->api('GET', "/system/nodes/{$worker->getId()}", $operator)['cells']);
        $this->api('POST', "/system/nodes/{$worker->getId()}/drain", $operator, ['confirm' => true]);
        self::assertSame($this->local->getId(), $this->api('GET', "/projects/{$project->getId()}", $operator)['nodeId']);
        self::assertSame('draining', $this->api('GET', "/system/nodes/{$worker->getId()}", $operator)['status']);
        $this->api('POST', "/system/nodes/{$this->local->getId()}/drain", $operator);
        $this->assertProblem(409, 'node.no_target');
    }

    public function testDeletingASubscriptionMarksItsProjectsAndThePurgeFinishesIt(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $admin = $this->user('admin@example.test');
        $owner = $this->user('owner@example.test');
        $customer = $this->customer('Demo', $owner);
        $this->em->persist(new Membership($admin, Role::Admin, $customer));
        $environment = $this->environment($customer, 'demo');
        $this->em->persist(new Service($environment, 'web', 'website', []));
        $this->em->flush();
        $path = "/subscriptions/{$environment->subscriptionId()}";

        $this->api('DELETE', $path, $admin);
        self::assertSame(403, $this->statusCode()); // admins cannot delete subscriptions
        $plan = $this->api('DELETE', $path, $owner);
        self::assertTrue($plan['destructive']);
        self::assertSame(['plan.delete_subscription', 'plan.mark_deleted'], array_column($plan['steps'], 'key'));

        $this->api('DELETE', $path, $owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame('deleting', $this->api('GET', $path, $operator)['status']);
        self::assertSame('pending_deletion', $this->nexusd->cells[$environment->cellId()]['state'], 'marked, not gone (N5)');
        $project = $this->api('GET', "/projects/{$environment->projectId()}", $operator);
        self::assertSame('pending_deletion', $project['status']);
        self::assertNotNull($project['purgeAfter']);

        // after the grace period a human purges with the second signature; the last purged project takes the subscription along
        $past = (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s');
        $this->em->getConnection()->executeStatement('UPDATE projects SET purge_after = ?', [$past]);
        $this->em->getConnection()->executeStatement('UPDATE environments SET purge_after = ?', [$past]);
        $this->nexusd->cells[$environment->cellId()]['purgeAfter'] = '2020-01-01T00:00:00Z';
        $this->api('POST', "/projects/{$environment->projectId()}/purge", $operator, ['confirm' => true] + $this->approval($operator, 'cell.purge', ['type' => 'project', 'id' => $environment->projectId()]));
        self::assertSame(202, $this->statusCode());
        self::assertArrayNotHasKey($environment->cellId(), $this->nexusd->cells);
        $this->api('GET', $path, $operator);
        self::assertSame(404, $this->statusCode());
        self::assertSame(0, $this->em->getRepository(Service::class)->count([]));
        self::assertContains('subscription.delete', array_map(static fn ($e) => $e['action'], $this->items('/system/audit', $operator)));

        $this->api('DELETE', "/customers/{$customer->getId()}", $operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertNull($this->em->find(Customer::class, $customer->getId()));
    }

    public function testSubscriptionTeam(): void
    {
        $owner = $this->user('owner@example.test');
        $dev = $this->user('dev@example.test');
        $subscription = $this->subscription($this->customer('Demo', $owner), 'demo');
        $this->captureMails();
        $path = "/subscriptions/{$subscription->getId()}/members";

        $added = $this->api('POST', $path, $owner, ['email' => 'dev@example.test', 'role' => 'developer']);
        self::assertSame(201, $this->statusCode());
        self::assertSame('invited', $added['status']);
        self::assertSame([], $this->items("/subscriptions", $dev)); // an invitation grants nothing until accepted
        $this->api('POST', $path, $owner, ['email' => 'dev@example.test', 'role' => 'editor']);
        $this->assertProblem(409, 'user.exists');
        $this->api('POST', $path, $owner, ['email' => 'owner2@example.test', 'role' => 'owner']);
        self::assertSame(422, $this->statusCode());

        $this->em->getRepository(Membership::class)->findOneBy(['user' => $dev])->activate();
        $this->em->flush();
        self::assertCount(1, $this->items('/subscriptions', $dev));
        self::assertSame('editor', $this->api('PATCH', "{$path}/{$dev->getId()}", $owner, ['role' => 'editor'])['role']);
        self::assertCount(1, $this->items($path, $owner));
        $this->api('GET', $path, $dev);
        self::assertSame(403, $this->statusCode()); // team management is not a developer's job
        $this->api('DELETE', "{$path}/{$dev->getId()}", $owner);
        self::assertSame(204, $this->statusCode());
        $this->api('DELETE', "{$path}/{$dev->getId()}", $owner);
        $this->assertProblem(404, 'member.not_found');
    }

    /** Replaces the mailer so that invitation mails can be read */
    private function captureMails(): object
    {
        $mailer = new class implements MailerInterface {
            /** @var list<\Symfony\Component\Mime\Email> */
            public array $mails = [];

            public function send(\Symfony\Component\Mime\RawMessage $message, ?\Symfony\Component\Mailer\Envelope $envelope = null): void
            {
                $this->mails[] = $message;
            }
        };
        static::getContainer()->set(MailerInterface::class, $mailer);

        return $mailer;
    }
}
