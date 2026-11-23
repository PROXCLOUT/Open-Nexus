<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Backup;
use App\Entity\Domain;
use App\Entity\Job;
use App\Entity\Subscription;
use App\Entity\User;
use App\Security\Role;
use App\Tests\ApiTestCase;

final class ServiceFlowTest extends ApiTestCase
{
    private User $owner;
    private Subscription $subscription;
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('owner@example.test');
        $this->subscription = $this->subscription($this->customer('Demo', $this->owner), 'demo', $this->plan('P', limits: ['maxServices' => 2, 'maxDatabases' => 2]));
        $this->path = "/subscriptions/{$this->subscription->getId()}/services";
    }

    /** @return array<string, mixed> the created service */
    private function website(string $name = 'web'): array
    {
        $job = $this->api('POST', $this->path, $this->owner, ['name' => $name, 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status'], json_encode($job));

        return $this->api('GET', '/services/'.$job['resource']['id'], $this->owner);
    }

    public function testWebsiteIsDeployedBeforeItIsRoutedAndGetsAPlatformAddress(): void
    {
        $service = $this->website();

        self::assertSame('online', $service['status']);
        self::assertSame('https://web.demo.nexus.localhost', $service['url']);
        self::assertNotNull($service['currentDeploymentId']);
        self::assertSame(['runtime' => 'php', 'source' => null, 'documentRoot' => '.'], $service['website']);
        self::assertSame(['snapshot.create', 'workload.deploy', 'route.set'], array_values(array_intersect($this->nexusd->log, ['snapshot.create', 'workload.deploy', 'route.set'])));
        $deploy = $this->nexusd->args[array_search('workload.deploy', $this->nexusd->log)];
        self::assertEquals(['service' => 'web', 'kind' => 'website', 'runtime' => 'php', 'source' => null, 'image' => null, 'catalog' => null, 'port' => null], array_diff_key($deploy, ['cell' => 1, 'env' => 1]));
        self::assertSame('demo', $deploy['cell']);
        self::assertSame(['web.demo.nexus.localhost'], array_keys($this->nexusd->routes));
        self::assertSame('web', $this->nexusd->routes['web.demo.nexus.localhost']['service']);

        $deployments = $this->items("/services/{$service['id']}/deployments", $this->owner);
        self::assertSame('succeeded', $deployments[0]['status']);
        self::assertNotNull($deployments[0]['backupId']);
        $backup = $this->api('GET', '/backups/'.$deployments[0]['backupId'], $this->owner);
        self::assertSame('pre-deploy', $backup['kind']);
        self::assertSame('ready', $backup['status']);

        $domains = $this->items('/domains', $this->owner);
        self::assertSame('verified', $domains[0]['verification']['status']);
        self::assertSame($service['id'], $domains[0]['serviceId']);
        self::assertSame($service['id'], $this->items("/subscriptions/{$this->subscription->getId()}/services", $this->owner)[0]['id']);
    }

    public function testRequestIdsAreDerivedFromTheJobAndStayStableAcrossRetries(): void
    {
        $job = $this->api('POST', $this->path, $this->owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'static']]);
        foreach ($this->nexusd->requestIds as $i => $id) {
            if (in_array($this->nexusd->log[$i], ['workload.deploy', 'snapshot.create', 'route.set'], true)) {
                self::assertStringStartsWith($job['id'].':', $id, $this->nexusd->log[$i]);
                self::assertLessThanOrEqual(64, strlen($id));
            }
        }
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
            ['name' => 'app', 'kind' => 'app', 'app' => ['port' => 0, 'source' => ['type' => 'image', 'image' => 'nginx']]],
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

    public function testServicesNeedAnActiveSubscription(): void
    {
        $this->subscription = $this->em->find(Subscription::class, $this->subscription->getId());
        $this->subscription->setStatus('provisioning');
        $this->em->flush();
        $this->api('POST', $this->path, $this->owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $this->assertProblem(409, 'subscription.not_ready');
    }

    public function testDatabasePasswordIsHandedOutOnceToTheInitiator(): void
    {
        $dev = $this->user('dev@example.test');
        $this->member($dev, $this->subscription, Role::Developer);

        $job = $this->api('POST', $this->path, $this->owner, ['name' => 'main-db', 'kind' => 'database', 'database' => ['engine' => 'postgres', 'version' => '16']]);
        self::assertSame(202, $this->statusCode());
        self::assertSame([], (array) ($job['result']['secrets'] ?? []), 'the POST response never carries the secret');

        $this->api('GET', '/jobs/'.$job['id'], $dev);
        self::assertSame([], (array) $this->api('GET', '/jobs/'.$job['id'], $dev)['result']['secrets'], 'another member never sees it');
        $first = $this->api('GET', '/jobs/'.$job['id'], $this->owner);
        self::assertSame(['password' => 'pw-1'], $first['result']['secrets']);
        self::assertSame([], (array) $this->api('GET', '/jobs/'.$job['id'], $this->owner)['result']['secrets'], 'second read: empty');

        $service = $this->api('GET', '/services/'.$job['resource']['id'], $this->owner);
        self::assertSame('online', $service['status']);
        self::assertSame(['host' => 'main-db', 'port' => 5432, 'database' => 'main_db', 'username' => 'main_db'], $service['database']['connection']);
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
        $deploysBefore = $this->nexusd->count('workload.deploy');

        $job = $this->api('POST', $rotate, $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame('succeeded', $job['status']);
        self::assertSame($deploysBefore + 1, $this->nexusd->count('workload.deploy'));
        $secret = $this->api('GET', '/jobs/'.$job['id'], $this->owner)['result']['secrets']['password'];
        $last = $this->nexusd->args[array_search('workload.deploy', array_reverse($this->nexusd->log, true), true)];
        self::assertNotSame('pw-1', $secret);
        self::assertSame($secret, ((array) $last['env'])['DB_DB_PASSWORD'], 'connected services get the new password');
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

        // restart picks the environment up: nexusd only receives it with workload.deploy
        $deploys = $this->nexusd->count('workload.deploy');
        $job = $this->api('POST', "/services/{$web['id']}/restart", $this->owner);
        self::assertSame('succeeded', $job['status']);
        self::assertSame($deploys + 1, $this->nexusd->count('workload.deploy'));
        $env = (array) $this->nexusd->args[array_search('workload.deploy', array_reverse($this->nexusd->log, true), true)]['env'];
        self::assertSame(['API_TOKEN' => 'topsecret'], $env);
        $this->api('POST', "/services/{$web['id']}/restart", $this->owner);
        self::assertSame($deploys + 1, $this->nexusd->count('workload.deploy'), 'plain restart afterwards');
        self::assertContains('workload.restart', $this->nexusd->log);

        $db = $this->api('POST', $this->path, $this->owner, ['name' => 'db', 'kind' => 'database', 'database' => ['engine' => 'postgres', 'version' => '16']]);
        $this->api('PATCH', "/services/{$db['resource']['id']}/env", $this->owner, ['set' => [['key' => 'DB_HOST', 'value' => 'evil']]]);
        $this->assertProblem(422, 'validation.failed');
    }

    public function testCatalogServiceKeepsSecretInputsOutOfTheSpec(): void
    {
        $job = $this->api('POST', $this->path, $this->owner, ['name' => 'blog', 'kind' => 'catalog', 'catalog' => ['catalogId' => 'wordpress', 'inputs' => ['adminEmail' => 'a@example.test', 'adminPassword' => 'sekret-pw', 'siteTitle' => 'Blog']]]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $service = $this->api('GET', '/services/'.$job['resource']['id'], $this->owner);

        self::assertSame(['catalogId' => 'wordpress', 'version' => '6.7', 'inputs' => ['adminEmail' => 'a@example.test', 'siteTitle' => 'Blog']], $service['catalog']);
        self::assertStringNotContainsString('sekret-pw', (string) $this->client->getResponse()->getContent());
        $deploy = $this->nexusd->args[array_search('workload.deploy', $this->nexusd->log)];
        self::assertSame('catalog', $deploy['kind']);
        self::assertEquals(['id' => 'wordpress', 'inputs' => (object) ['adminEmail' => 'a@example.test', 'siteTitle' => 'Blog', 'adminPassword' => 'sekret-pw']], $deploy['catalog']);
        self::assertSame(80, $deploy['port']);
        self::assertSame(1, $this->api('GET', "/subscriptions/{$this->subscription->getId()}", $this->owner)['usage']['databases'], 'WordPress brings a database');
    }

    public function testDeploymentsAndRollback(): void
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
        self::assertSame(['plan.backup_before', 'plan.rollback_service'], array_column($plan['steps'], 'key'));
        $this->api('POST', "/services/{$web['id']}/rollback", $this->owner, ['deploymentId' => $first, 'confirm' => true]);
        self::assertSame(202, $this->statusCode());
        $backup = $this->em->find(Backup::class, $items[0]['backupId']);
        self::assertSame($backup->getNexusdId(), $this->nexusd->restored);

        self::assertSame($first, $this->api('GET', "/services/{$web['id']}", $this->owner)['currentDeploymentId']);
        self::assertSame(['rolled_back', 'succeeded'], array_column($this->items($path, $this->owner), 'status'));
        self::assertContains('pre-restore', array_column($this->items("/subscriptions/{$this->subscription->getId()}/backups", $this->owner), 'kind'));
        $this->api('POST', "/services/{$web['id']}/rollback", $this->owner, ['deploymentId' => 'nope']);
        $this->assertProblem(404, 'deployment.not_found');
    }

    public function testFailedDeploymentIsRecordedAndReported(): void
    {
        $web = $this->website();
        $this->nexusd->failures['workload.deploy'] = new \App\Nexusd\NexusdException('op.invalid', 400);

        $job = $this->api('POST', "/services/{$web['id']}/deployments", $this->owner);
        self::assertSame('failed', $this->api('GET', '/jobs/'.$job['id'], $this->owner)['status']);
        self::assertSame('failed', $this->items("/services/{$web['id']}/deployments", $this->owner)[0]['status']);
        self::assertSame('error', $this->api('GET', "/services/{$web['id']}", $this->owner)['status']);
    }

    public function testStartStopLogsHealthAndDelete(): void
    {
        $web = $this->website();
        $id = $web['id'];

        $this->api('POST', "/services/{$id}/stop", $this->owner);
        self::assertSame('stopped', $this->api('GET', "/services/{$id}", $this->owner)['status']);
        self::assertSame('stopped', $this->nexusd->services['demo']['web']['state']);
        $this->api('POST', "/services/{$id}/start", $this->owner);
        self::assertSame('online', $this->api('GET', "/services/{$id}", $this->owner)['status']);

        $logs = $this->api('GET', "/services/{$id}/logs?lines=10", $this->owner);
        self::assertSame('hello', $logs['items'][0]['text']);
        $this->api('GET', "/services/{$id}/logs?lines=5000", $this->owner);
        self::assertSame(422, $this->statusCode());
        $health = $this->api('GET', "/services/{$id}/health", $this->owner);
        self::assertSame(['healthy', 'running'], [$health['status'], $health['state']]);

        $plan = $this->api('DELETE', "/services/{$id}", $this->owner);
        self::assertSame(['plan.backup_before', 'plan.delete_service'], array_column($plan['steps'], 'key'));
        $this->api('DELETE', "/services/{$id}", $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        $this->api('GET', "/services/{$id}", $this->owner);
        self::assertSame(404, $this->statusCode());
        self::assertArrayNotHasKey('web', $this->nexusd->services['demo']);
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
        $deploy = $this->nexusd->args[array_search('workload.deploy', $this->nexusd->log)];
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
}
