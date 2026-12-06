<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Environment;
use App\Entity\Project;
use App\Entity\User;
use App\Tests\ApiTestCase;

/** Projects and environments: create, narrow limits, egress, delete with grace period, staging clone, preview, promote. */
final class ProjectFlowTest extends ApiTestCase
{
    private User $owner;
    private User $operator;
    private Environment $production;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('owner@example.test');
        $this->operator = $this->user('op@example.test', operator: true);
        $this->production = $this->environment($this->customer('Demo', $this->owner), 'demo', $this->plan('P', limits: ['maxProjects' => 3, 'maxEnvironmentsPerProject' => 2, 'maxServices' => 5, 'maxDatabases' => 2]));
        $this->project = $this->production->getProject();
    }

    private function service(Environment $environment, array $body): array
    {
        $job = $this->api('POST', "/environments/{$environment->getId()}/services", $this->owner, $body);
        self::assertSame('succeeded', $job['status'], json_encode($job));

        return $this->api('GET', '/services/'.$job['resource']['id'], $this->owner);
    }

    /** @return array<string, mixed> the environment created by a confirmed request */
    private function createEnvironment(array $body): array
    {
        $job = $this->api('POST', "/projects/{$this->project->getId()}/environments", $this->owner, $body + ['confirm' => true]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $this->api('GET', '/jobs/'.$job['id'], $this->owner)['status'], json_encode($job));

        return $this->api('GET', '/environments/'.$job['resource']['id'], $this->owner);
    }

    public function testCreatingAProjectPlacesItAndCreatesTheProductionCell(): void
    {
        $path = "/subscriptions/{$this->project->getSubscription()->getId()}/projects";
        $job = $this->api('POST', $path, $this->owner, ['name' => 'Bäckerei Shop']);
        self::assertSame([202, 'project', 'succeeded'], [$this->statusCode(), $job['resource']['type'], $job['status']]);
        $project = $this->api('GET', '/projects/'.$job['resource']['id'], $this->owner);

        self::assertSame(['baeckerei-shop', 'active', $this->local->getId(), 1], [$project['slug'], $project['status'], $project['nodeId'], $project['environmentCount']]);
        $production = $this->items("/projects/{$project['id']}/environments", $this->owner)[0];
        self::assertSame('c-'.strtolower($production['id']), $production['cellId'], 'the cell is named after the id of the environment (N14)');
        self::assertSame($production['cellId'], array_key_last($this->nexusd->cells));
        self::assertContains('project.read', $project['permissions']);

        $this->api('POST', $path, $this->owner, ['name' => 'Shop', 'slug' => 'baeckerei-shop']);
        $this->assertProblem(409, 'project.exists');
        $this->api('POST', $path, $this->owner, ['name' => 'Third']);
        self::assertSame(202, $this->statusCode());
        $this->api('POST', $path, $this->owner, ['name' => 'Fourth']);
        $this->assertProblem(409, 'limit.exceeded');
        self::assertSame(['limit' => 'maxProjects', 'max' => 3], $this->lastProblem()['params']);
        $this->api('POST', $path, $this->owner, ['name' => 'X', 'nodeId' => $this->local->getId()]);
        self::assertSame(403, $this->statusCode(), 'placement is the operator\'s decision');
    }

    public function testProjectLimitsAreOnlyNarrowerThanTheSubscription(): void
    {
        $path = '/projects/'.$this->project->getId();
        $this->api('PATCH', $path, $this->owner, ['limitOverrides' => ['memoryMB' => 512, 'maxServices' => 2]]);
        self::assertSame(200, $this->statusCode());
        $view = $this->api('GET', $path, $this->owner);
        self::assertSame([512, 2, 1024], [$view['limits']['memoryMB'], $view['limits']['maxServices'], $this->api('GET', '/subscriptions/'.$this->project->getSubscription()->getId(), $this->owner)['limits']['memoryMB']]);
        self::assertSame(512, $this->nexusd->callsOf('cell.update_limits')[0]['limits']['memoryMB'], 'the cell gets the narrower limits');

        $this->api('PATCH', $path, $this->owner, ['limitOverrides' => ['memoryMB' => 4096]]);
        $this->assertProblem(409, 'limit.exceeds_ceiling');
        self::assertSame('memoryMB', $this->lastProblem()['params']['limit']);
        $this->api('PATCH', "/environments/{$this->production->getId()}", $this->owner, ['limits' => ['cpu' => 0.5, 'memoryMB' => 4096, 'diskGB' => 1]]);
        $this->assertProblem(409, 'limit.exceeds_ceiling');
        $this->api('PATCH', $path, $this->owner, ['name' => 'Renamed', 'slug' => 'renamed']);
        self::assertSame(['Renamed', 'renamed'], [$this->api('GET', $path, $this->owner)['name'], $this->api('GET', $path, $this->owner)['slug']]);
    }

    public function testEgressRulesAreNarrowerOnlyAndNeverAllowPort25(): void
    {
        $path = "/projects/{$this->project->getId()}/egress";
        $default = $this->api('GET', $path, $this->owner);
        self::assertSame(['default', true, 'server'], [$default['mode'], $default['inherited'], $default['effective']['ceiling']]);

        foreach (['smtp.example.com:25', 'mail.example.com:20-30', 'mail.example.com:*'] as $entry) {
            $this->api('PUT', $path, $this->owner, ['mode' => 'strict', 'allow' => [$entry]]);
            $this->assertProblem(422, 'egress.port25_forbidden', $entry);
        }
        $this->api('PUT', $path, $this->owner, ['mode' => 'strict', 'allow' => ['no port']]);
        $this->assertProblem(422, 'egress.invalid');
        $this->api('PUT', $path, $this->owner, ['mode' => 'default', 'allow' => ['db.example.com:5432']]);
        $this->assertProblem(409, 'egress.loosening_forbidden'); // more than web and DNS is a loosening

        $saved = $this->api('PUT', $path, $this->owner, ['mode' => 'strict', 'allow' => ['api.example.com:443']]);
        self::assertSame(200, $this->statusCode());
        self::assertSame([false, 'strict'], [$saved['inherited'], $saved['mode']]);
        self::assertSame(['mode' => 'strict', 'allow' => ['api.example.com:443']], array_intersect_key($this->nexusd->callsOf('cell.egress.set')[0], ['mode' => 1, 'allow' => 1]));

        $environmentPath = "/environments/{$this->production->getId()}/egress";
        self::assertTrue($this->api('GET', $environmentPath, $this->owner)['inherited']);
        $this->api('PUT', $environmentPath, $this->owner, ['mode' => 'default']);
        $this->assertProblem(409, 'egress.loosening_forbidden'); // below a strict project
        $this->api('PUT', $environmentPath, $this->owner, ['mode' => 'strict', 'allow' => ['api.example.com:443']]);
        self::assertFalse($this->api('GET', $environmentPath, $this->owner)['inherited']);
        $this->api('PUT', $environmentPath, $this->owner, ['inherit' => true]);
        self::assertTrue($this->api('GET', $environmentPath, $this->owner)['inherited']);
    }

    public function testDeletingAProjectOnlyMarksItAndItCanBeRestored(): void
    {
        $this->service($this->production, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $path = '/projects/'.$this->project->getId();

        $plan = $this->api('DELETE', $path, $this->owner);
        self::assertSame(['project.delete', true], [$plan['action'], $plan['destructive']]);
        self::assertSame(['plan.delete_project', 'plan.stop_all_services', 'plan.mark_deleted'], array_column($plan['steps'], 'key'));
        self::assertSame(1, $plan['steps'][1]['params']['count']);
        self::assertSame('running', $this->nexusd->cells[$this->production->cellId()]['state']);

        $this->api('DELETE', $path, $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        $project = $this->api('GET', $path, $this->owner);
        self::assertSame('pending_deletion', $project['status']);
        self::assertEqualsWithDelta(time() + 7 * 86400, strtotime($project['purgeAfter']), 120);
        self::assertSame('pending_deletion', $this->nexusd->cells[$this->production->cellId()]['state'], 'marked in nexusd, the data stays');
        self::assertSame('pending_deletion', $this->api('GET', "/environments/{$this->production->getId()}", $this->owner)['status']);
        self::assertContains('project.pending_deletion', array_column($this->items('/notifications', $this->owner), 'key'));
        $this->api('POST', "/environments/{$this->production->getId()}/services", $this->owner, ['name' => 'x', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $this->assertProblem(409, 'environment.not_ready');

        $this->api('POST', $path.'/purge', $this->owner, ['confirm' => true]);
        $this->assertProblem(409, 'project.grace_period_active');

        $restored = $this->api('POST', $path.'/undelete', $this->owner);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['active', null], [$restored['status'], $restored['purgeAfter']]);
        self::assertSame('running', $this->nexusd->cells[$this->production->cellId()]['state']);
        $this->api('POST', $path.'/undelete', $this->owner);
        $this->assertProblem(409, 'project.not_pending_deletion');
    }

    public function testPurgingNeedsTheGracePeriodToEndAndASecondSignature(): void
    {
        $path = '/projects/'.$this->project->getId();
        $this->api('POST', $path.'/purge', $this->owner);
        $this->assertProblem(409, 'project.not_pending_deletion');
        $this->api('DELETE', $path, $this->owner, ['confirm' => true]);
        $past = (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s');
        $this->em->getConnection()->executeStatement('UPDATE projects SET purge_after = ?', [$past]);
        $this->em->getConnection()->executeStatement('UPDATE environments SET purge_after = ?', [$past]);
        $this->nexusd->cells[$this->production->cellId()]['purgeAfter'] = '2020-01-01T00:00:00Z';

        $plan = $this->api('POST', $path.'/purge', $this->owner);
        self::assertSame(['project.purge', true], [$plan['action'], $plan['destructive']]);
        self::assertContains('plan.second_signature', array_column($plan['steps'], 'key'));
        $this->api('POST', $path.'/purge', $this->owner, ['confirm' => true]);
        $this->assertProblem(403, 'approval.required');
        $this->api('POST', $path.'/purge', $this->owner, ['confirm' => true, 'approval' => ['optionsId' => 'x']]);
        $this->assertProblem(403, 'approval.invalid');
        self::assertArrayHasKey($this->production->cellId(), $this->nexusd->cells);

        $job = $this->api('POST', $path.'/purge', $this->owner, ['confirm' => true] + $this->approval($this->owner, 'cell.purge', ['type' => 'project', 'id' => $this->project->getId()]));
        self::assertSame(202, $this->statusCode());
        self::assertSame('succeeded', $job['status']);
        $purge = array_search('cell.purge', $this->nexusd->log, true);
        self::assertSame(['webauthn', $this->authenticator($this->owner)->credentialId], [$this->nexusd->approvals[$purge]['type'], $this->nexusd->approvals[$purge]['credentialId']], 'the assertion is forwarded for nexusd to verify');
        self::assertArrayNotHasKey($this->production->cellId(), $this->nexusd->cells);
        $this->api('GET', $path, $this->owner);
        self::assertSame(404, $this->statusCode());
        self::assertContains('project.purged', array_map(static fn (\App\Entity\Event $e) => $e->getKey(), $this->em->getRepository(\App\Entity\Event::class)->findAll()));
    }

    public function testStagingIsACloneOfProductionWithoutSecretsAndWithNewDatabaseCredentials(): void
    {
        $db = $this->service($this->production, ['name' => 'db', 'kind' => 'database', 'database' => ['engine' => 'postgres', 'version' => '16']]);
        $web = $this->service($this->production, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $this->api('PATCH', "/services/{$web['id']}/env", $this->owner, ['set' => [['key' => 'APP_MODE', 'value' => 'prod'], ['key' => 'STRIPE_KEY', 'value' => 'sk_live_secret', 'secret' => true]]]);
        $this->api('POST', "/environments/{$this->production->getId()}/domains", $this->owner, ['hostname' => 'www.example.com', 'serviceId' => $web['id']]);

        $plan = $this->api('POST', "/projects/{$this->project->getId()}/environments", $this->owner, ['kind' => 'staging', 'name' => 'Staging']);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['environment.create', false], [$plan['action'], $plan['destructive']]);
        self::assertSame(['plan.clone_environment', 'plan.secrets_not_copied', 'plan.cell_create'], array_column($plan['steps'], 'key'));
        self::assertCount(1, $this->em->getRepository(Environment::class)->findAll());

        $staging = $this->createEnvironment(['kind' => 'staging', 'name' => 'Staging']);
        self::assertSame(['staging', 'active', $this->production->getId()], [$staging['kind'], $staging['status'], $staging['clonedFromId']]);
        self::assertSame(['cpu' => 0.5, 'memoryMB' => 512, 'diskGB' => 5], $staging['limits']);

        $clone = $this->nexusd->callsOf('cell.clone')[0];
        self::assertSame([$staging['cellId'], $this->production->cellId(), true], [$clone['name'], $clone['from']['cell'], $clone['copyData']]);
        self::assertNotSame($this->production->cellId(), $staging['cellId']);
        self::assertContains('snapshot.create', $this->nexusd->log);

        $services = array_column($this->items("/services?environmentId={$staging['id']}", $this->owner), null, 'name');
        self::assertSame(['db', 'web'], array_keys($services));
        self::assertNotSame($web['id'], $services['web']['id']);
        self::assertSame($web['currentDeploymentId'] === null, $services['web']['currentDeploymentId'] === null);
        self::assertSame('https://web.staging.demo.nexus.localhost', $services['web']['url'], 'a platform address of its own, no customer domain');
        self::assertCount(0, $this->items("/domains?environmentId={$staging['id']}&verification=pending", $this->owner), 'custom domains are not taken over');

        $env = array_column($this->items("/services/{$services['web']['id']}/env", $this->owner), null, 'key');
        self::assertSame(['prod', null, true], [$env['APP_MODE']['value'], $env['STRIPE_KEY']['value'], $env['STRIPE_KEY']['missing']]);
        self::assertStringNotContainsString('sk_live_secret', json_encode($this->nexusd->services[$staging['cellId']]));
        self::assertSame('stopped', $services['web']['status'], 'a service with a missing secret does not start');
        self::assertSame('stopped', $this->nexusd->services[$staging['cellId']]['s-'.strtolower($web['id'])]['state'] ?? 'stopped');

        // the staging database has credentials of its own
        $stagingDb = $this->nexusd->services[$staging['cellId']]['s-'.strtolower($db['id'])];
        self::assertSame('online', $services['db']['status']);
        self::assertNotSame('pw-1', $stagingDb['password']);
        self::assertSame(1, $this->nexusd->count('database.rotate_password'));

        // setting the missing secret and starting works
        $this->api('PATCH', "/services/{$services['web']['id']}/env", $this->owner, ['set' => [['key' => 'STRIPE_KEY', 'value' => 'sk_test_x', 'secret' => true]]]);
        $this->api('POST', "/services/{$services['web']['id']}/restart", $this->owner);
        self::assertEquals(['STRIPE_KEY' => 'sk_test_x', 'APP_MODE' => 'prod'], array_intersect_key((array) $this->nexusd->callsOf('workload.restart')[0]['env'], ['STRIPE_KEY' => 1, 'APP_MODE' => 1]));
        $this->api('POST', "/services/{$services['web']['id']}/start", $this->owner);
        self::assertSame('online', $this->api('GET', "/services/{$services['web']['id']}", $this->owner)['status']);

        // production did not change
        self::assertSame('online', $this->api('GET', "/services/{$web['id']}", $this->owner)['status']);
        self::assertTrue($this->items("/services/{$web['id']}/env", $this->owner)[1]['secret']);
    }

    public function testStagingNeedsRoomAndOnlyCloneFromTheSameProject(): void
    {
        $other = $this->environment($this->customer('Other', $this->owner), 'other');
        $this->api('POST', "/projects/{$this->project->getId()}/environments", $this->owner, ['kind' => 'preview', 'name' => 'again', 'cloneFromId' => $other->getId()]);
        self::assertSame(422, $this->statusCode());
        $this->api('POST', "/projects/{$this->project->getId()}/environments", $this->owner, ['kind' => 'production', 'name' => 'x']);
        self::assertSame(422, $this->statusCode());

        $this->createEnvironment(['kind' => 'staging', 'name' => 'Staging']);
        $this->createEnvironment(['kind' => 'preview', 'name' => 'feature-x', 'branch' => 'feature/x']);
        $this->api('POST', "/projects/{$this->project->getId()}/environments", $this->owner, ['kind' => 'preview', 'name' => 'third', 'confirm' => true]);
        $this->assertProblem(409, 'limit.exceeded');
        self::assertSame('maxEnvironmentsPerProject', $this->lastProblem()['params']['limit']);
    }

    public function testAPreviewStartsEmptyWithoutProductionDataOrSecrets(): void
    {
        $this->service($this->production, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $preview = $this->createEnvironment(['kind' => 'preview', 'name' => 'feature-x', 'branch' => 'feature/x', 'expiresAt' => '2030-01-01T00:00:00Z']);

        self::assertSame(['preview', 'feature/x', 'active', '2030-01-01T00:00:00Z'], [$preview['kind'], $preview['branch'], $preview['status'], $preview['expiresAt']]);
        self::assertSame(0, $this->nexusd->count('cell.clone'));
        self::assertSame([], $this->items("/services?environmentId={$preview['id']}", $this->owner));
        self::assertSame([], $this->nexusd->services[$preview['cellId']] ?? []);
        $this->api('PATCH', '/environments/'.$preview['id'], $this->owner, ['name' => 'renamed', 'expiresAt' => null]);
        self::assertSame(['renamed', null], [$this->api('GET', '/environments/'.$preview['id'], $this->owner)['name'], $this->api('GET', '/environments/'.$preview['id'], $this->owner)['expiresAt']]);
        $this->api('PATCH', "/environments/{$this->production->getId()}", $this->owner, ['expiresAt' => '2030-01-01T00:00:00Z']);
        self::assertSame(422, $this->statusCode());
    }

    public function testEnvironmentsAreDeletedInTwoStepsButProductionIsProtected(): void
    {
        $staging = $this->createEnvironment(['kind' => 'staging', 'name' => 'Staging']);
        $this->api('DELETE', "/environments/{$this->production->getId()}", $this->owner, ['confirm' => true]);
        $this->assertProblem(422, 'validation.failed'); // production only goes with a successor (EnvironmentResetTest)

        $plan = $this->api('DELETE', '/environments/'.$staging['id'], $this->owner);
        self::assertSame(['plan.delete_environment', 'plan.mark_deleted'], array_column($plan['steps'], 'key'));
        $this->api('DELETE', '/environments/'.$staging['id'], $this->owner, ['confirm' => true]);
        $marked = $this->api('GET', '/environments/'.$staging['id'], $this->owner);
        self::assertSame('pending_deletion', $marked['status']);
        self::assertNotNull($marked['purgeAfter']);
        self::assertSame('pending_deletion', $this->nexusd->cells[$staging['cellId']]['state']);
        self::assertSame('active', $this->api('GET', '/projects/'.$this->project->getId(), $this->owner)['status']);

        $this->api('POST', "/environments/{$staging['id']}/purge", $this->owner, ['confirm' => true]);
        $this->assertProblem(409, 'environment.grace_period_active');
        $this->api('POST', "/environments/{$staging['id']}/undelete", $this->owner);
        self::assertSame('active', $this->api('GET', '/environments/'.$staging['id'], $this->owner)['status']);

        $this->api('DELETE', '/environments/'.$staging['id'], $this->owner, ['confirm' => true]);
        $this->em->getConnection()->executeStatement('UPDATE environments SET purge_after = ? WHERE id = ?', [(new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s'), $staging['id']]);
        $this->nexusd->cells[$staging['cellId']]['purgeAfter'] = '2020-01-01T00:00:00Z';
        $this->api('POST', "/environments/{$staging['id']}/purge", $this->owner, ['confirm' => true] + $this->approval($this->owner, 'cell.purge', ['type' => 'environment', 'id' => $staging['id']]));
        self::assertSame(202, $this->statusCode());
        self::assertArrayNotHasKey($staging['cellId'], $this->nexusd->cells);
        $this->api('GET', '/environments/'.$staging['id'], $this->owner);
        self::assertSame(404, $this->statusCode());
        self::assertSame('active', $this->api('GET', "/environments/{$this->production->getId()}", $this->owner)['status']);
    }

    public function testPromoteDeploysTheStateOfStagingToProductionWithAHealthCheck(): void
    {
        $this->service($this->production, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $app = $this->service($this->production, ['name' => 'app', 'kind' => 'app', 'app' => ['port' => 3000, 'source' => ['type' => 'git', 'url' => 'https://git.example/a.git'], 'exclusiveVolume' => true]]);
        $staging = $this->createEnvironment(['kind' => 'staging', 'name' => 'Staging']);
        $stagingApp = array_column($this->items("/services?environmentId={$staging['id']}", $this->owner), null, 'name')['app'];
        $this->api('PATCH', "/services/{$stagingApp['id']}", $this->owner, ['app' => ['port' => 3000, 'source' => ['type' => 'git', 'url' => 'https://git.example/a.git', 'branch' => 'release'], 'exclusiveVolume' => true]]);
        $this->api('POST', "/services/{$stagingApp['id']}/deployments", $this->owner, ['ref' => 'v2.0']);
        $before = count($this->items("/services/{$app['id']}/deployments", $this->owner));

        $this->api('POST', "/environments/{$this->production->getId()}/promote", $this->owner, ['confirm' => true]);
        $this->assertProblem(409, 'environment.not_promotable');
        $plan = $this->api('POST', "/environments/{$staging['id']}/promote", $this->owner, ['serviceIds' => [$stagingApp['id']]]);
        self::assertSame(['environment.promote', false], [$plan['action'], $plan['destructive']]);
        self::assertSame(['plan.backup_before', 'plan.promote_environment', 'plan.deploy_with_health_check', 'plan.downtime_announced'], array_column($plan['steps'], 'key'));
        self::assertSame(1, $plan['steps'][1]['params']['count']);

        $job = $this->api('POST', "/environments/{$staging['id']}/promote", $this->owner, ['serviceIds' => [$stagingApp['id']], 'confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame('succeeded', $this->api('GET', '/jobs/'.$job['id'], $this->owner)['status']);
        $deployments = $this->items("/services/{$app['id']}/deployments", $this->owner);
        self::assertCount($before + 1, $deployments);
        self::assertSame(['succeeded', 'promote', 'v2.0'], [$deployments[0]['status'], $deployments[0]['provenance']['trigger'], $deployments[0]['ref']]);
        self::assertSame('passing', $deployments[0]['health']['status']);
        self::assertContains('environment.promoted', array_map(static fn (\App\Entity\Event $e) => $e->getKey(), $this->em->getRepository(\App\Entity\Event::class)->findAll()));
        self::assertSame(['s-'.strtolower($app['id'])], array_unique(array_column(array_filter($this->nexusd->callsOf('workload.deploy'), fn ($c) => $c['cell'] === $this->production->cellId() && $c['service'] === 's-'.strtolower($app['id'])), 'service')));
    }

    public function testComposeFilesAreCheckedByNexusd(): void
    {
        $path = "/environments/{$this->production->getId()}/compose-check";
        $ok = $this->api('POST', $path, $this->owner, ['compose' => "services:\n  web:\n    image: nginx\n"]);
        self::assertSame([200, true, []], [$this->statusCode(), $ok['ok'], $ok['violations']]);

        $this->nexusd->violations = [['compose.no_privileged', 'web', 'services.web.privileged']];
        $bad = $this->api('POST', $path, $this->owner, ['compose' => "services:\n  web:\n    privileged: true\n"]);
        self::assertFalse($bad['ok']);
        self::assertSame([['ruleId' => 'compose.no_privileged', 'titleKey' => 'security.rule.compose.no_privileged.title', 'service' => 'web', 'path' => 'services.web.privileged']], $bad['violations']);
        self::assertSame([], array_diff_key($this->nexusd->callsOf('compose.check')[0], ['spec' => 1, 'exceptions' => 1]));

        $this->api('POST', $path, $this->owner, []);
        self::assertSame(422, $this->statusCode());
    }

    public function testNexusdRejectsAppsThatBreakTheComposeRulesEvenAfterTheControlPlaneSaidYes(): void
    {
        $this->nexusd->violations = [['compose.no_host_network', 'web', 'services.web.network_mode']];
        $job = $this->api('POST', "/environments/{$this->production->getId()}/services", $this->owner, ['name' => 'app', 'kind' => 'app', 'app' => ['port' => 80, 'source' => ['type' => 'git', 'url' => 'https://x.example/a.git']]]);
        $job = $this->api('GET', '/jobs/'.$job['id'], $this->owner);
        self::assertSame(['failed', 'policy.violation', 'deployment.policy_violation'], [$job['status'], $job['error']['code'], $job['diagnosis']['state']]);
    }

    public function testEveryListIsLimitedToTheVisibleAndSupportsFilters(): void
    {
        $theirs = $this->user('theirs@example.test');
        $their = $this->environment($this->customer('Theirs', $theirs), 'theirs');
        $web = $this->service($this->production, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);

        self::assertSame([$this->project->getId()], array_column($this->items('/projects', $this->owner), 'id'));
        self::assertCount(2, $this->items('/projects', $this->operator));
        self::assertSame([$their->getProject()->getId()], array_column($this->items("/projects?customerId={$their->getSubscription()->getCustomer()->getId()}", $this->operator), 'id'));
        self::assertSame([$web['id']], array_column($this->items("/services?projectId={$this->project->getId()}&kind=website&status=online", $this->owner), 'id'));
        self::assertSame([], $this->items('/services?kind=app', $this->owner));
        self::assertSame([$this->project->getId()], array_column($this->items("/projects?nodeId={$this->local->getId()}&q=demo", $this->owner), 'id'));
        $this->api('GET', '/services?sort=nope', $this->owner);
        self::assertSame(422, $this->statusCode());
    }
}
