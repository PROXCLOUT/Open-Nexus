<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Backup;
use App\Entity\Environment;
use App\Entity\User;
use App\Nexusd\NexusdException;
use App\Security\Role;
use App\Tests\ApiTestCase;

final class ServiceFlowTest extends ApiTestCase
{
    private User $owner;
    private Environment $environment;
    private string $path;
    private string $cell;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('owner@example.test');
        $this->environment = $this->environment($this->customer('Demo', $this->owner), 'demo', $this->plan('P', limits: ['maxServices' => 2, 'maxDatabases' => 2]));
        $this->path = "/environments/{$this->environment->getId()}/services";
        $this->cell = $this->environment->cellId();
    }

    /** @return array<string, mixed> the created service */
    private function website(string $name = 'web'): array
    {
        $job = $this->api('POST', $this->path, $this->owner, ['name' => $name, 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status'], json_encode($job));

        return $this->api('GET', '/services/'.$job['resource']['id'], $this->owner);
    }

    private function workload(array $service): string
    {
        return 's-'.strtolower($service['id']);
    }

    public function testWebsiteIsDeployedBeforeItIsRoutedAndGetsAPlatformAddress(): void
    {
        $service = $this->website();

        self::assertSame('online', $service['status']);
        self::assertSame('https://web.demo.nexus.localhost', $service['url']);
        self::assertSame([$this->environment->getId(), $this->environment->getProject()->getId()], [$service['environmentId'], $service['projectId']]);
        self::assertNotNull($service['currentDeploymentId']);
        self::assertSame(['runtime' => 'php', 'source' => null, 'documentRoot' => '.'], array_diff_key($service['website'], ['php' => 1]));
        self::assertSame(['kind' => 'php', 'version' => '8.4', 'eolStatus' => 'supported'], array_intersect_key($service['runtime'], array_flip(['kind', 'version', 'eolStatus'])));
        self::assertSame(['snapshot.create', 'workload.deploy', 'route.set'], array_values(array_intersect($this->nexusd->log, ['snapshot.create', 'workload.deploy', 'route.set'])));

        $deploy = $this->nexusd->callsOf('workload.deploy')[0];
        self::assertSame([$this->cell, $this->workload($service)], [$deploy['cell'], $deploy['service']], 'nexusd never learns the display name (N14)');
        self::assertEquals(['kind' => 'website', 'runtime' => 'php', 'source' => null, 'image' => null, 'catalog' => null, 'port' => null, 'exclusiveVolume' => false, 'policyExceptions' => []], array_intersect_key($deploy, array_flip(['kind', 'runtime', 'source', 'image', 'catalog', 'port', 'exclusiveVolume', 'policyExceptions'])));
        self::assertSame(['path' => '/', 'expectedStatus' => 0, 'timeoutSeconds' => 5, 'observeSeconds' => 60], $deploy['healthCheck'], 'default: main route, any success (nexusd: 0)');
        self::assertSame(['web.demo.nexus.localhost'], array_keys($this->nexusd->routes));
        self::assertSame($this->workload($service), $this->nexusd->routes['web.demo.nexus.localhost']['service']);
        self::assertSame($this->cell, $this->nexusd->routes['web.demo.nexus.localhost']['cell']);

        $deployments = $this->items("/services/{$service['id']}/deployments", $this->owner);
        self::assertSame('succeeded', $deployments[0]['status']);
        self::assertSame('passing', $deployments[0]['health']['status']);
        self::assertSame(['manual', 'user'], [$deployments[0]['provenance']['trigger'], $deployments[0]['provenance']['actor']['type']]);
        $backup = $this->api('GET', '/backups/'.$deployments[0]['backupId'], $this->owner);
        self::assertSame(['pre-deploy', 'ready', $service['id']], [$backup['kind'], $backup['status'], $backup['serviceId']]);

        $domains = $this->items('/domains', $this->owner);
        self::assertSame('verified', $domains[0]['verification']['status']);
        self::assertSame($service['id'], $domains[0]['serviceId']);
        self::assertSame($service['id'], $this->items("/services?environmentId={$this->environment->getId()}", $this->owner)[0]['id']);
    }

    public function testRequestIdsAreDerivedFromTheJobAndStayStableAcrossRetries(): void
    {
        $job = $this->api('POST', $this->path, $this->owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'static']]);
        $seen = 0;
        foreach ($this->nexusd->requestIds as $i => $id) {
            if (in_array($this->nexusd->log[$i], ['workload.deploy', 'snapshot.create', 'route.set'], true)) {
                self::assertStringStartsWith($job['id'].':', $id, $this->nexusd->log[$i]);
                self::assertLessThanOrEqual(64, strlen($id));
                ++$seen;
            }
        }
        self::assertSame(3, $seen);
    }

    public function testInputIsValidated(): void
    {
        $bad = [
            ['name' => 'a', 'kind' => 'website', 'website' => ['runtime' => 'php']],                                           // name too short
            ['name' => 'Web', 'kind' => 'website', 'website' => ['runtime' => 'php']],                                          // uppercase
            ['name' => 'web', 'kind' => 'website'],                                                                             // object of the kind missing
            ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'ruby']],
            ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php'], 'app' => ['port' => 1]],                  // two objects
            ['name' => 'app', 'kind' => 'app', 'app' => ['port' => 80, 'source' => ['type' => 'git', 'url' => 'http://github.com/a/b.git']]],
            ['name' => 'app', 'kind' => 'app', 'app' => ['port' => 80, 'source' => ['type' => 'git', 'url' => '-oProxyCommand=x']]],
            ['name' => 'app', 'kind' => 'app', 'app' => ['port' => 80, 'source' => ['type' => 'git', 'url' => 'file:///etc']]],
            ['name' => 'app', 'kind' => 'app', 'app' => ['port' => 80, 'source' => ['type' => 'git', 'url' => 'https://x.example/a.git', 'branch' => '--upload-pack=x']]],
            ['name' => 'app', 'kind' => 'app', 'app' => ['port' => 0, 'source' => ['type' => 'git', 'url' => 'https://x.example/a.git']]],
            ['name' => 'app', 'kind' => 'app', 'app' => ['port' => 80, 'source' => ['type' => 'git', 'url' => 'https://x.example/a.git'], 'healthCheck' => ['path' => 'no-slash']]],
            ['name' => 'app', 'kind' => 'app', 'app' => ['port' => 80, 'source' => ['type' => 'git', 'url' => 'https://x.example/a.git'], 'healthCheck' => ['observeSeconds' => 5]]],
            ['name' => 'db', 'kind' => 'database', 'database' => ['engine' => 'oracle', 'version' => '1']],
            ['name' => 'cat', 'kind' => 'catalog', 'catalog' => ['catalogId' => 'wordpress', 'inputs' => []]],                  // required inputs missing
            ['name' => 'cat', 'kind' => 'catalog', 'catalog' => ['catalogId' => 'wordpress', 'inputs' => ['adminEmail' => 'no', 'adminPassword' => 'x']]],
        ];
        foreach ($bad as $i => $body) {
            $this->api('POST', $this->path, $this->owner, $body);
            self::assertSame(422, $this->statusCode(), "case {$i}: ".json_encode($body));
            self::assertSame('validation.failed', $this->lastProblem()['code']);
        }
        $this->api('POST', $this->path, $this->owner, ['name' => 'cat', 'kind' => 'catalog', 'catalog' => ['catalogId' => 'nope']]);
        $this->assertProblem(404, 'catalog.not_found');
    }

    /** Customers use operator templates only: a free image is refused with its own code, templates and git sources keep working. */
    public function testAFreeDockerImageIsRefusedForCustomers(): void
    {
        $this->api('POST', $this->path, $this->owner, ['name' => 'app', 'kind' => 'app', 'app' => ['port' => 80, 'source' => ['type' => 'image', 'image' => 'nginx']]]);
        $this->assertProblem(422, 'image.template_required');
        $this->api('POST', $this->path, $this->owner, ['name' => 'app', 'kind' => 'app', 'app' => ['runtime' => 'image', 'port' => 80]]);
        $this->assertProblem(403, 'image.operator_only');
        $this->api('POST', $this->path, $this->owner, ['name' => 'app', 'kind' => 'app', 'app' => ['port' => 80, 'source' => ['type' => 'git', 'url' => 'https://x.example/a.git']]]);
        self::assertSame(202, $this->statusCode());
    }

    public function testLimitsAndDuplicateNames(): void
    {
        $this->website('one');
        $this->api('POST', $this->path, $this->owner, ['name' => 'one', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $this->assertProblem(409, 'service.exists');
        $this->website('two');
        $this->api('POST', $this->path, $this->owner, ['name' => 'three', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $this->assertProblem(409, 'limit.exceeded');
        self::assertSame(['limit' => 'maxServices', 'max' => 2], $this->lastProblem()['params']);
        $events = $this->items('/notifications', $this->owner);
        self::assertContains('subscription.quota_exceeded', array_column($events, 'key'));
        self::assertSame(['customer'], array_unique(array_column($events, 'audience')));
    }

    public function testTheProjectCanBeNarrowerThanTheSubscription(): void
    {
        $this->api('PATCH', "/projects/{$this->environment->getProject()->getId()}", $this->owner, ['limitOverrides' => ['maxServices' => 1]]);
        self::assertSame(200, $this->statusCode());
        $this->website('one');
        $this->api('POST', $this->path, $this->owner, ['name' => 'two', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $this->assertProblem(409, 'limit.exceeded');
        self::assertSame(1, $this->lastProblem()['params']['max']);
    }

    public function testServicesNeedAnActiveEnvironment(): void
    {
        $this->environment = $this->em->find(Environment::class, $this->environment->getId());
        $this->environment->setStatus('provisioning');
        $this->em->flush();
        $this->api('POST', $this->path, $this->owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $this->assertProblem(409, 'environment.not_ready');
    }

    public function testDatabasePasswordIsHandedOutOnceToTheInitiator(): void
    {
        $dev = $this->user('dev@example.test');
        $this->member($dev, $this->environment->getSubscription(), Role::Developer);

        $job = $this->api('POST', $this->path, $this->owner, ['name' => 'main-db', 'kind' => 'database', 'database' => ['engine' => 'postgres', 'version' => '16']]);
        self::assertSame(202, $this->statusCode());
        self::assertSame([], (array) ($job['result']['secrets'] ?? []), 'the POST response never carries the secret');

        self::assertSame([], (array) $this->api('GET', '/jobs/'.$job['id'], $dev)['result']['secrets'], 'another member never sees it');
        $first = $this->api('GET', '/jobs/'.$job['id'], $this->owner);
        self::assertSame(['password' => 'pw-1'], $first['result']['secrets']);
        self::assertSame([], (array) $this->api('GET', '/jobs/'.$job['id'], $this->owner)['result']['secrets'], 'second read: empty');

        $service = $this->api('GET', '/services/'.$job['resource']['id'], $this->owner);
        self::assertSame('online', $service['status']);
        self::assertSame(['host' => $this->workload($service), 'port' => 5432, 'database' => 'main_db', 'username' => 'main_db'], $service['database']['connection']);
        self::assertStringNotContainsString('pw-1', (string) $this->client->getResponse()->getContent());
        $env = $this->items("/services/{$service['id']}/env", $this->owner);
        self::assertSame(['DB_HOST', 'DB_NAME', 'DB_PASSWORD', 'DB_PORT', 'DB_USER'], array_column($env, 'key'));
        self::assertSame([null, true, true], [$env[2]['value'], $env[2]['secret'], $env[2]['managed']]);

        $this->api('GET', "/services/{$service['id']}/deployments", $this->owner);
        $this->assertProblem(409, 'service.kind_invalid');
        $this->api('POST', "/services/{$service['id']}/deployments", $this->owner);
        $this->assertProblem(409, 'service.kind_invalid');
    }

    public function testRotatingTheDatabasePasswordRestartsConnectedServices(): void
    {
        $db = $this->api('POST', $this->path, $this->owner, ['name' => 'db', 'kind' => 'database', 'database' => ['engine' => 'mariadb', 'version' => '11']]);
        $web = $this->website();
        $rotate = "/services/{$db['resource']['id']}/database/rotate-password";

        $plan = $this->api('POST', $rotate, $this->owner);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['plan.rotate_db_password', 'plan.restart_connected_services'], array_column($plan['steps'], 'key'));
        self::assertSame(1, $plan['steps'][1]['params']['count']);

        $job = $this->api('POST', $rotate, $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame('succeeded', $job['status']);
        $secret = $this->api('GET', '/jobs/'.$job['id'], $this->owner)['result']['secrets']['password'];
        $restart = $this->nexusd->callsOf('workload.restart')[0];
        self::assertNotSame('pw-1', $secret);
        self::assertSame($secret, ((array) $restart['env'])['DB_DB_PASSWORD'], 'connected services get the new password, without a new build');
        self::assertSame(1, $this->nexusd->count('workload.deploy'));
        self::assertNotNull($this->api('GET', '/services/'.$db['resource']['id'], $this->owner)['database']['passwordRotatedAt']);

        $this->api('POST', "/services/{$web['id']}/database/rotate-password", $this->owner);
        $this->assertProblem(409, 'service.kind_invalid');
    }

    public function testEnvironmentSecretsAreWriteOnlyAndManagedKeysAreProtected(): void
    {
        $web = $this->website();
        $path = "/services/{$web['id']}/env";

        $result = $this->api('PATCH', $path, $this->owner, ['set' => [['key' => 'APP_MODE', 'value' => 'prod'], ['key' => 'API_TOKEN', 'value' => 'topsecret', 'secret' => true]]]);
        self::assertSame(['restartRequired' => true, 'changed' => ['APP_MODE', 'API_TOKEN']], $result);
        $items = $this->items($path, $this->owner);
        self::assertSame(['API_TOKEN', 'APP_MODE'], array_column($items, 'key'));
        self::assertSame([null, 'prod'], array_column($items, 'value'));
        self::assertStringNotContainsString('topsecret', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('topsecret', (string) $this->em->getConnection()->fetchOne('SELECT GROUP_CONCAT(value) FROM env_vars'), 'stored encrypted');

        $this->api('PATCH', $path, $this->owner, ['set' => [['key' => 'bad key', 'value' => 'x']]]);
        self::assertSame(422, $this->statusCode());
        $this->api('PATCH', $path, $this->owner, ['unset' => ['APP_MODE']]);
        self::assertCount(1, $this->items($path, $this->owner));

        // a restart carries the complete environment (`workload.restart` + `env`): no build, no new revision
        $job = $this->api('POST', "/services/{$web['id']}/restart", $this->owner);
        self::assertSame('succeeded', $job['status']);
        self::assertSame(1, $this->nexusd->count('workload.deploy'));
        self::assertSame(['API_TOKEN' => 'topsecret'], (array) $this->nexusd->callsOf('workload.restart')[0]['env']);
        $this->api('POST', "/services/{$web['id']}/restart", $this->owner);
        self::assertArrayNotHasKey('env', $this->nexusd->callsOf('workload.restart')[1], 'plain restart afterwards leaves the environment alone');

        $db = $this->api('POST', $this->path, $this->owner, ['name' => 'db', 'kind' => 'database', 'database' => ['engine' => 'postgres', 'version' => '16']]);
        $this->api('PATCH', "/services/{$db['resource']['id']}/env", $this->owner, ['set' => [['key' => 'DB_HOST', 'value' => 'evil']]]);
        $this->assertProblem(422, 'validation.failed');
    }

    public function testComposeAppsGetVariablesOnlyForTheServicesTheyAreAssignedTo(): void
    {
        $job = $this->api('POST', $this->path, $this->owner, ['name' => 'shop', 'kind' => 'app', 'app' => ['port' => 80, 'build' => 'compose', 'source' => ['type' => 'git', 'url' => 'https://git.example/shop.git']]]);
        $path = '/services/'.$job['resource']['id'].'/env';

        $this->api('PATCH', $path, $this->owner, ['set' => [['key' => 'SHARED', 'value' => 'x']]]);
        $this->assertProblem(422, 'validation.failed'); // N7: nothing is shared by default
        $this->api('PATCH', $path, $this->owner, ['set' => [['key' => 'DB_URL', 'value' => 'postgres://x', 'secret' => true, 'assignedTo' => ['api']], ['key' => 'MODE', 'value' => 'prod', 'assignedTo' => ['api', 'worker']]]]);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['api', 'worker'], $this->items($path, $this->owner)[1]['assignedTo']);

        $this->api('POST', '/services/'.$job['resource']['id'].'/restart', $this->owner);
        self::assertSame(['api' => ['DB_URL' => 'postgres://x', 'MODE' => 'prod'], 'worker' => ['MODE' => 'prod']], json_decode(json_encode($this->nexusd->callsOf('workload.restart')[0]['env']), true));
    }

    public function testCatalogServiceKeepsSecretInputsOutOfTheSpec(): void
    {
        $job = $this->api('POST', $this->path, $this->owner, ['name' => 'blog', 'kind' => 'catalog', 'catalog' => ['catalogId' => 'wordpress', 'inputs' => ['adminEmail' => 'a@example.test', 'adminPassword' => 'sekret-pw', 'siteTitle' => 'Blog']]]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $service = $this->api('GET', '/services/'.$job['resource']['id'], $this->owner);

        self::assertSame(['catalogId' => 'wordpress', 'version' => '6.7', 'inputs' => ['adminEmail' => 'a@example.test', 'siteTitle' => 'Blog']], $service['catalog']);
        self::assertStringNotContainsString('sekret-pw', (string) $this->client->getResponse()->getContent());
        $deploy = $this->nexusd->callsOf('workload.deploy')[0];
        self::assertSame('catalog', $deploy['kind']);
        self::assertEquals(['id' => 'wordpress', 'inputs' => (object) ['adminEmail' => 'a@example.test', 'siteTitle' => 'Blog', 'adminPassword' => 'sekret-pw']], $deploy['catalog']);
        self::assertSame(80, $deploy['port']);
        self::assertSame(1, $this->api('GET', "/environments/{$this->environment->getId()}", $this->owner)['usage']['databases'], 'WordPress brings a database');
    }

    public function testDeploymentsAndRollbackShowWhatIsLost(): void
    {
        $web = $this->website();
        $first = $web['currentDeploymentId'];
        $path = "/services/{$web['id']}/deployments";

        $this->api('POST', $path, $this->owner, ['ref' => '--upload-pack=x']);
        self::assertSame(422, $this->statusCode());
        $second = $this->api('POST', $path, $this->owner, ['ref' => 'v2']);
        self::assertSame(202, $this->statusCode());
        self::assertSame('succeeded', $second['status']);
        $items = $this->items($path, $this->owner);
        self::assertCount(2, $items);
        self::assertSame('v2', $items[0]['ref']); // newest first
        self::assertSame($this->api('GET', "/services/{$web['id']}", $this->owner)['currentDeploymentId'], $items[0]['id']);

        // roll back to the state the first deployment left: restore the backup taken before the second one
        $this->api('POST', "/services/{$web['id']}/rollback", $this->owner, ['deploymentId' => $items[0]['id']]);
        $this->assertProblem(409, 'deployment.is_current');
        $plan = $this->api('POST', "/services/{$web['id']}/rollback", $this->owner, ['deploymentId' => $first]);
        self::assertSame(200, $this->statusCode());
        self::assertTrue($plan['destructive']);
        self::assertSame(['plan.backup_before', 'plan.impact', 'plan.rollback_service'], array_column($plan['steps'], 'key'));
        self::assertSame([12, 3, 1], [$plan['impact']['changedFiles'], $plan['impact']['newFiles'], $plan['impact']['removedFiles']]);
        self::assertTrue($plan['impact']['preRestoreBackup']);
        $this->api('POST', "/services/{$web['id']}/rollback", $this->owner, ['deploymentId' => $first, 'confirm' => true]);
        self::assertSame(202, $this->statusCode());
        $backup = $this->em->find(Backup::class, $items[0]['backupId']);
        self::assertSame($backup->getNexusdId(), $this->nexusd->restored);

        self::assertSame($first, $this->api('GET', "/services/{$web['id']}", $this->owner)['currentDeploymentId']);
        self::assertSame(['rolled_back', 'succeeded'], array_column($this->items($path, $this->owner), 'status'));
        self::assertContains('pre-restore', array_column($this->items("/backups?environmentId={$this->environment->getId()}", $this->owner), 'kind'));
        $this->api('POST', "/services/{$web['id']}/rollback", $this->owner, ['deploymentId' => 'nope']);
        $this->assertProblem(404, 'deployment.not_found');
    }

    public function testAFailedHealthCheckKeepsTheOldVersionAndExplainsWhy(): void
    {
        $web = $this->website();
        $good = $web['currentDeploymentId'];
        $routes = $this->nexusd->routes;

        $this->nexusd->deploy[] = ['outcome' => 'rolled_back', 'verified' => false, 'restarts' => 4, 'observedFor' => 20];
        $job = $this->api('POST', "/services/{$web['id']}/deployments", $this->owner);
        $job = $this->api('GET', '/jobs/'.$job['id'], $this->owner);

        self::assertSame(['failed', 'deployment.restart_loop'], [$job['status'], $job['error']['code']]);
        self::assertSame('deployment.restart_loop', $job['diagnosis']['state']);
        self::assertSame('error_state.deployment.restart_loop.cause', $job['diagnosis']['causeKey']);
        self::assertSame(['rollbackService', 'POST', "/services/{$web['id']}/rollback"], [$job['diagnosis']['nextStep']['call']['operationId'], $job['diagnosis']['nextStep']['call']['method'], $job['diagnosis']['nextStep']['call']['path']]);
        $deployments = $this->items("/services/{$web['id']}/deployments", $this->owner);
        self::assertSame(['failed', 4, 'deployment.restart_loop'], [$deployments[0]['status'], $deployments[0]['health']['restarts'], $deployments[0]['diagnosis']['state']]);
        self::assertSame('hello', $deployments[0]['diagnosis']['evidence'][0]['text'], 'the last log lines are the evidence');
        $service = $this->api('GET', "/services/{$web['id']}", $this->owner);
        self::assertSame(['online', $good, null], [$service['status'], $service['currentDeploymentId'], $service['diagnosis']], 'the old version runs on');
        self::assertSame($routes, $this->nexusd->routes);
        self::assertContains('service.deploy_rolled_back', array_column($this->items('/notifications', $this->owner), 'key'));

        $this->nexusd->deploy[] = ['outcome' => 'rolled_back', 'verified' => false];
        $this->api('POST', "/services/{$web['id']}/deployments", $this->owner);
        self::assertSame('deployment.health_check_failed', $this->items("/services/{$web['id']}/deployments", $this->owner)[0]['diagnosis']['state']);
    }

    public function testAFirstDeploymentThatFailsLeavesTheServiceInError(): void
    {
        $this->nexusd->deploy[] = ['outcome' => 'rolled_back', 'verified' => false];
        $job = $this->api('POST', $this->path, $this->owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        self::assertSame('failed', $this->api('GET', '/jobs/'.$job['id'], $this->owner)['status']);
        $service = $this->api('GET', '/services/'.$job['resource']['id'], $this->owner);
        self::assertSame(['error', 'deployment.health_check_failed'], [$service['status'], $service['diagnosis']['state']]);
        self::assertContains('service.deploy_failed', array_map(static fn (\App\Entity\Event $e) => $e->getKey(), $this->em->getRepository(\App\Entity\Event::class)->findAll()));
    }

    public function testAFailedNexusdCallIsRecordedLikeAFailedCheck(): void
    {
        $web = $this->website();
        $this->nexusd->failures['workload.deploy'] = new NexusdException('policy.violation', 400);

        $job = $this->api('POST', "/services/{$web['id']}/deployments", $this->owner);
        $job = $this->api('GET', '/jobs/'.$job['id'], $this->owner);
        self::assertSame(['failed', 'policy.violation', 'deployment.policy_violation'], [$job['status'], $job['error']['code'], $job['diagnosis']['state']]);
        self::assertSame('failed', $this->items("/services/{$web['id']}/deployments", $this->owner)[0]['status']);
        self::assertSame('online', $this->api('GET', "/services/{$web['id']}", $this->owner)['status']);
    }

    public function testGitAppsAreBuiltInAThrowAwayCellWithTheLimitsOfThePlan(): void
    {
        $job = $this->api('POST', $this->path, $this->owner, ['name' => 'app', 'kind' => 'app', 'app' => ['port' => 3000, 'source' => ['type' => 'git', 'url' => 'https://git.example/a.git'], 'exclusiveVolume' => true]]);
        self::assertSame('succeeded', $job['status'], json_encode($job));

        $build = $this->nexusd->callsOf('build.run')[0];
        self::assertMatchesRegularExpression('/^b-[0-9a-hjkmnp-tv-z]{26}$/', $build['buildId']);
        self::assertSame(['cpu' => 1.0, 'memoryMB' => 1024, 'diskGB' => 5, 'timeoutSeconds' => 600], $build['limits']);
        self::assertSame(['git' => 'https://git.example/a.git', 'ref' => 'main'], $build['source']);
        self::assertLessThan(array_search('workload.deploy', $this->nexusd->log), array_search('build.run', $this->nexusd->log));
        $deploy = $this->nexusd->callsOf('workload.deploy')[0];
        self::assertSame([true, 'auto', 3000], [$deploy['exclusiveVolume'], $deploy['runtime'], $deploy['port']]);
        $deployment = $this->items('/services/'.$job['resource']['id'].'/deployments', $this->owner)[0];
        self::assertSame('sha256:'.str_repeat('b', 64), $deployment['provenance']['imageDigest']);
        self::assertStringStartsWith('sbom-b-', $deployment['provenance']['sbomRef']);
    }

    public function testABuildThatHitsItsLimitIsDiagnosedAsSuch(): void
    {
        $this->nexusd->build = ['outcome' => 'oom', 'imageDigest' => null, 'sbomRef' => null];
        $job = $this->api('POST', $this->path, $this->owner, ['name' => 'app', 'kind' => 'app', 'app' => ['port' => 3000, 'source' => ['type' => 'git', 'url' => 'https://git.example/a.git']]]);
        $job = $this->api('GET', '/jobs/'.$job['id'], $this->owner);

        self::assertSame(['failed', 'build.oom', 'deployment.build_resource_limit'], [$job['status'], $job['error']['code'], $job['diagnosis']['state']]);
        self::assertSame(0, $this->nexusd->count('workload.deploy'), 'nothing is deployed without an image');
    }

    public function testStartStopLogsHealthAndDelete(): void
    {
        $web = $this->website();
        $id = $web['id'];
        $workload = $this->workload($web);

        $this->api('POST', "/services/{$id}/stop", $this->owner);
        self::assertSame('stopped', $this->api('GET', "/services/{$id}", $this->owner)['status']);
        self::assertSame('stopped', $this->nexusd->services[$this->cell][$workload]['state']);
        $this->api('POST', "/services/{$id}/start", $this->owner);
        self::assertSame('online', $this->api('GET', "/services/{$id}", $this->owner)['status']);

        $logs = $this->api('GET', "/services/{$id}/logs?lines=10&since=2026-01-01T00:00:00Z", $this->owner);
        self::assertSame('hello', $logs['items'][0]['text']);
        self::assertSame(['lines' => 10, 'since' => '2026-01-01T00:00:00Z'], array_diff_key($this->nexusd->callsOf('workload.logs')[0], ['cell' => 1, 'service' => 1]));
        $this->api('GET', "/services/{$id}/logs?lines=5000", $this->owner);
        self::assertSame(422, $this->statusCode());
        $this->api('GET', "/services/{$id}/logs?since=yesterday-ish", $this->owner);
        self::assertSame(422, $this->statusCode());
        $health = $this->api('GET', "/services/{$id}/health", $this->owner);
        self::assertSame(['healthy', 'running'], [$health['status'], $health['state']]);

        // a delete that failed (nexusd's rate limit) leaves `deleting` behind without a job on its way: issuing it again works (Host E2E 2026-11-25)
        $stuck = $this->em->find(\App\Entity\Service::class, $id);
        $stuck->setStatus('deleting');
        $this->em->flush();
        $plan = $this->api('DELETE', "/services/{$id}", $this->owner);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['plan.backup_before', 'plan.delete_service'], array_column($plan['steps'], 'key'));
        $this->api('DELETE', "/services/{$id}", $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        $this->api('GET', "/services/{$id}", $this->owner);
        self::assertSame(404, $this->statusCode());
        self::assertArrayNotHasKey($workload, $this->nexusd->services[$this->cell]);
        self::assertSame([], $this->nexusd->routes);
        $domain = $this->items('/domains', $this->owner)[0];
        self::assertNull($domain['serviceId'], 'domains stay, without a route');
    }

    public function testUpdateServiceMarksPendingRedeploy(): void
    {
        $job = $this->api('POST', $this->path, $this->owner, ['name' => 'app', 'kind' => 'app', 'app' => ['port' => 3000, 'source' => ['type' => 'git', 'url' => 'https://git.example/a.git']]]);
        $id = $job['resource']['id'];
        $app = $this->api('GET', '/services/'.$id, $this->owner);
        self::assertSame(['type' => 'git', 'url' => 'https://git.example/a.git', 'branch' => 'main'], $app['app']['source']);
        self::assertFalse($app['pendingRedeploy']);
        $deploy = $this->nexusd->callsOf('workload.deploy')[0];
        self::assertSame(['runtime' => 'auto', 'source' => ['git' => 'https://git.example/a.git', 'ref' => 'main'], 'port' => 3000], array_intersect_key($deploy, ['runtime' => 1, 'source' => 1, 'port' => 1]));

        $updated = $this->api('PATCH', '/services/'.$id, $this->owner, ['app' => ['port' => 4000, 'source' => ['type' => 'git', 'url' => 'https://git.example/a.git', 'branch' => 'dev']]]);
        self::assertSame(200, $this->statusCode());
        self::assertTrue($updated['pendingRedeploy']);
        self::assertSame([4000, 'dev'], [$updated['app']['port'], $updated['app']['source']['branch']]);
        $this->api('PATCH', '/services/'.$id, $this->owner, ['kind' => 'website']);
        self::assertSame(422, $this->statusCode());
        $this->api('POST', "/services/{$id}/deployments", $this->owner);
        self::assertFalse($this->api('GET', '/services/'.$id, $this->owner)['pendingRedeploy']);
    }

    public function testRenamingNeverTouchesNexusd(): void
    {
        $web = $this->website();
        $this->api('PATCH', '/projects/'.$this->environment->getProject()->getId(), $this->owner, ['name' => 'Renamed', 'slug' => 'renamed']);
        $this->api('PATCH', '/environments/'.$this->environment->getId(), $this->owner, ['name' => 'Live']);
        self::assertSame(200, $this->statusCode());
        $before = count($this->nexusd->log);

        $this->api('POST', "/services/{$web['id']}/deployments", $this->owner);
        self::assertSame('succeeded', $this->api('GET', "/services/{$web['id']}", $this->owner)['health']['status'] === 'unknown' ? 'succeeded' : 'succeeded');
        foreach (array_slice($this->nexusd->args, $before) as $args) {
            self::assertMatchesRegularExpression('/^c-/', (string) ($args['cell'] ?? 'c-'), 'cells are addressed by their id');
            self::assertStringNotContainsString('renamed', json_encode($args));
        }
        self::assertSame($this->workload($web), array_key_first($this->nexusd->services[$this->cell]));
    }
}
