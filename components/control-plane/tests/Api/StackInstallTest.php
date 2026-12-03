<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\AuditEvent;
use App\Entity\Environment;
use App\Entity\Job;
use App\Entity\Service;
use App\Entity\User;
use App\Store\Stack\StackSpec;
use App\Tests\ApiTestCase;

/**
 * Installing a store template with a stack (ADR-0018, addendum): one plan, one confirmation, one job chain that creates the database and the
 * website, links them (connection string built by the control plane, never typed, never shown), runs the install script and rolls everything
 * back when it fails.
 */
final class StackInstallTest extends ApiTestCase
{
    private User $operator;
    private User $owner;
    private Environment $environment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operator = $this->user('ops@example.test', true);
        $this->owner = $this->user('owner@example.test');
        $this->environment = $this->environment($this->customer('Demo', $this->owner), 'demo', $this->plan('P', limits: ['maxServices' => 4, 'maxDatabases' => 2]));
    }

    /** @return array<string, mixed> */
    private static function stack(): array
    {
        return [
            'website' => ['documentRoot' => 'public', 'php' => ['version' => '8.4', 'extensions' => ['imagick', 'intl', 'sodium', 'zip', 'pdo_mysql']], 'urlAs' => 'APP_URL'],
            'requires' => [['kind' => 'database', 'engine' => 'mariadb', 'minVersion' => '10.11', 'as' => 'DATABASE_URL', 'format' => 'mysql://{user}:{password}@{host}:{port}/{db}?serverVersion={version}-MariaDB&charset=utf8mb4']],
        ];
    }

    /** @param array<string, mixed> $override @return array<string, mixed> the published item */
    private function template(array $override = [], string $install = "echo installing\n"): array
    {
        $item = $this->api('POST', '/system/store/items', $this->operator, $override + [
            'slug' => 'kiwi-test', 'name' => 'KIWI Test', 'kind' => 'template', 'category' => 'cms', 'visibility' => ['mode' => 'all', 'planIds' => []],
            'permissions' => [], 'egress' => ['github.com:443'], 'timeoutSeconds' => 1800, 'stack' => self::stack(),
            'inputs' => [
                ['key' => 'GITHUB_TOKEN', 'type' => 'password', 'label' => 'GitHub-Token', 'required' => true, 'hint' => 'Nur Leserecht', 'example' => 'github_pat_…'],
                ['key' => 'REPO_URL', 'type' => 'text', 'label' => 'Repository', 'required' => true, 'default' => 'https://github.com/example/kiwi', 'hidden' => true],
                ['key' => 'APP_URL', 'type' => 'text', 'label' => 'Adresse', 'required' => false],
            ],
            'scripts' => ['install' => $install, 'healthcheck' => "true\n"],
        ]);
        self::assertSame(201, $this->statusCode(), json_encode($item));
        $this->api('POST', "/system/store/items/{$item['id']}/publish", $this->operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());

        return $item;
    }

    /** @param array<string, mixed> $catalog @return array<string, mixed> */
    private function install(array $catalog = [], bool $confirm = true, string $name = 'kiwi'): array
    {
        return $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, [
            'name' => $name, 'kind' => 'catalog', 'confirm' => $confirm,
            'catalog' => $catalog + ['catalogId' => 'local.kiwi-test', 'inputs' => ['GITHUB_TOKEN' => 'github_pat_TOPSECRET']],
        ]);
    }

    /** @return array<string, Service> by name */
    private function services(): array
    {
        $this->em->clear();
        $out = [];
        foreach ($this->em->getRepository(Service::class)->findAll() as $service) {
            $out[$service->getName()] = $service;
        }

        return $out;
    }

    public function testThePlanListsEveryServiceAndCreatesNothing(): void
    {
        $this->template();
        $plan = $this->install(confirm: false);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        $keys = array_column($plan['steps'], 'key');
        self::assertSame(['plan.stack_database_create', 'plan.stack_website_create', 'plan.stack_address', 'plan.stack_script', 'plan.stack_rollback'], $keys);
        self::assertSame(['name' => 'kiwi-db', 'engine' => 'mariadb', 'version' => '11.8', 'key' => 'DATABASE_URL'], $plan['steps'][0]['params']);
        self::assertSame('kiwi-web', $plan['steps'][1]['params']['name']);
        self::assertSame('public', $plan['steps'][1]['params']['documentRoot']);
        self::assertSame('8.4', $plan['steps'][1]['params']['php']);
        self::assertStringContainsString('imagick', $plan['steps'][1]['params']['extensions']);
        self::assertSame([], $this->services(), 'the plan creates nothing');
    }

    public function testInstallCreatesDatabaseAndWebsiteLinksThemAndRedactsTheConnectionString(): void
    {
        $this->template();
        $job = $this->install();
        self::assertSame([202, 'stack.install', 'succeeded'], [$this->statusCode(), $job['type'], $job['status']], json_encode($job));

        $services = $this->services();
        self::assertEqualsCanonicalizing(['kiwi', 'kiwi-db', 'kiwi-web'], array_keys($services));
        self::assertSame('online', $services['kiwi-db']->getStatus());
        self::assertSame('online', $services['kiwi-web']->getStatus());
        self::assertSame('online', $services['kiwi']->getStatus());
        $web = $services['kiwi-web']->getSpec();
        self::assertSame('public', $web['documentRoot']);
        self::assertSame('8.4', $web['php']['version']);
        self::assertContains('imagick', $web['php']['extensions']);
        // real host: the stack website is checked at the web server's liveness path, not at "/" (leftovers answered 500)
        self::assertSame(\App\Service\ServiceSpec::LIVENESS_PATH, $web['healthCheck']['path']);
        $link = $services['kiwi']->getSpec()['stack'];
        self::assertSame($services['kiwi-db']->getId(), $link['databaseId']);
        self::assertSame($services['kiwi-web']->getId(), $link['websiteId']);

        // the script got DATABASE_URL (built from the database credentials) and APP_URL (the temporary address of the website), the token as typed
        $env = $this->nexusd->hosting->scriptEnvs[0];
        self::assertMatchesRegularExpression('#^mysql://kiwi_db:pw-1@127\.0\.0\.1:3306/kiwi_db\?serverVersion=11\.8-MariaDB&charset=utf8mb4$#', $env['DATABASE_URL']);
        self::assertSame('https://', substr($env['APP_URL'], 0, 8));
        self::assertSame('github_pat_TOPSECRET', $env['GITHUB_TOKEN']);
        self::assertSame('https://github.com/example/kiwi', $env['REPO_URL'], 'the operator prefilled value of a hidden input');
        self::assertSame(['install', 'healthcheck'], array_column($this->nexusd->hosting->scriptRuns, 'phase'));

        // one job chain: a child job per service
        $children = $this->em->getRepository(Job::class)->findBy(['parentJobId' => $job['id']]);
        self::assertCount(3, $children);
        foreach ($children as $child) {
            self::assertSame('succeeded', $child->getStatus());
        }

        // the connection string is never stored with a job, an audit entry or an event
        $stored = json_encode(array_map(static fn (Job $j) => [$j->getPayload(), $j->getResult(), $j->getErrorParams()], $this->em->getRepository(Job::class)->findAll()))
            .json_encode(array_map(static fn (AuditEvent $e) => $e->toArray(), $this->em->getRepository(AuditEvent::class)->findAll()));
        self::assertStringNotContainsString('pw-1', $stored);
        self::assertStringNotContainsString('TOPSECRET', $stored);
        self::assertStringNotContainsString('mysql://', $stored);
        self::assertStringNotContainsString('pw-1', json_encode($this->api('GET', '/services/'.$services['kiwi']->getId(), $this->owner)));
    }

    public function testAnAddressOfTheStackGoesToTheStackWebsite(): void
    {
        // real host (KIWI): the address of the stack itself answered with the "website is ready" page, because the
        // stack has no web server; its install script runs in the website cell
        $this->template();
        $this->install();
        $services = $this->services();
        $domain = new \App\Entity\Domain($services['kiwi']->getEnvironment(), 'kiwi-stack.example.test', $services['kiwi'], true);
        $this->em->persist($domain);
        $this->em->flush();
        self::getContainer()->get(\App\Domain\DomainRouter::class)->sync($domain);

        $route = $this->nexusd->routes['kiwi-stack.example.test'] ?? null;
        self::assertNotNull($route);
        self::assertSame($services['kiwi-web']->getWorkload(), $route['service']);
        self::assertSame(80, $route['port']);
        self::assertArrayNotHasKey('page', $route, 'forwarded to the website, not the empty-site page');
    }

    public function testAFailedInstallRemovesTheCreatedServicesAgain(): void
    {
        $this->template(install: "echo boom >&2\nexit 1\n");
        $job = $this->install();
        self::assertSame('failed', $job['status'], json_encode($job));
        self::assertSame('store.script_failed', $job['error']['code'] ?? null);
        self::assertSame([], $this->services(), 'database, website and the template service are removed');
        // real host (KIWI): the log of the stack install shows the output of the script that broke, not only "child job failed"
        $log = $this->api('GET', '/jobs/'.$job['id'].'/log', $this->owner);
        $runs = array_values(array_filter($log['entries'] ?? [], static fn (array $e) => ($e['step'] ?? '') === 'script_install' && is_array($e['run'] ?? null)));
        self::assertNotSame([], $runs, json_encode($log));
        self::assertSame(1, $runs[0]['run']['exitCode']);
        self::assertStringContainsString('script exited', (string) $runs[0]['run']['stderr']);
        $failed = array_values(array_filter($log['entries'], static fn (array $e) => ($e['step'] ?? '') === 'stack_service' && ($e['status'] ?? '') === 'failed'));
        self::assertStringContainsString('script exited', (string) ($failed[0]['error']['message'] ?? ''), 'the failed step carries the reason');
        self::assertSame([], $this->em->getRepository(\App\Entity\Domain::class)->findBy(['environment' => $this->em->getReference(Environment::class, $this->environment->getId())]), 'the automatic address of the website is gone too');
        self::assertSame([], array_values(array_filter($this->nexusd->services[$this->environment->cellId()] ?? [], static fn (array $s) => $s['kind'] === 'database')), 'the database is gone in the cell too');
    }

    public function testTheMembershipIsPersistedAndTheViewExposesIt(): void
    {
        $this->template();
        $this->install();
        $services = $this->services();
        self::assertSame($services['kiwi']->getId(), $services['kiwi-web']->getStackParentId());
        self::assertSame($services['kiwi']->getId(), $services['kiwi-db']->getStackParentId());
        self::assertNull($services['kiwi']->getStackParentId());

        $app = $this->api('GET', '/services/'.$services['kiwi']->getId(), $this->owner);
        self::assertSame('app', $app['stack']['role']);
        self::assertSame($services['kiwi']->getId(), $app['stack']['appServiceId']);
        self::assertSame(
            [['id' => $services['kiwi-web']->getId(), 'name' => 'kiwi-web', 'kind' => 'website', 'role' => 'website', 'owned' => true], ['id' => $services['kiwi-db']->getId(), 'name' => 'kiwi-db', 'kind' => 'database', 'role' => 'database', 'owned' => true]],
            $app['stack']['members'],
        );
        $web = $this->api('GET', '/services/'.$services['kiwi-web']->getId(), $this->owner);
        self::assertSame(['role' => 'website', 'appServiceId' => $services['kiwi']->getId(), 'members' => []], $web['stack']);
        $db = $this->api('GET', '/services/'.$services['kiwi-db']->getId(), $this->owner);
        self::assertSame('database', $db['stack']['role']);

        // a plain service has no `stack`
        $plain = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'plain-db', 'kind' => 'database', 'database' => ['engine' => 'mariadb', 'version' => '11']]);
        self::assertArrayNotHasKey('stack', $this->api('GET', '/services/'.$plain['resource']['id'], $this->owner));

        // rights are unchanged: a user of another customer sees neither the app nor its members
        $stranger = $this->user('stranger@example.test');
        foreach (['kiwi', 'kiwi-web', 'kiwi-db'] as $name) {
            $this->api('GET', '/services/'.$services[$name]->getId(), $stranger);
            self::assertContains($this->statusCode(), [403, 404], $name);
        }
    }

    public function testDeletingTheAppPlansItsMembersAndDeletesThemOnRequest(): void
    {
        $this->template();
        $this->install();
        $id = $this->services()['kiwi']->getId();

        $plan = $this->api('DELETE', '/services/'.$id, $this->owner, ['confirm' => false]);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame(['plan.backup_before', 'plan.delete_service', 'plan.stack_member_kept', 'plan.stack_member_kept'], array_column($plan['steps'], 'key'));
        self::assertSame(['kiwi-web', 'kiwi-db'], array_column(array_column(array_slice($plan['steps'], 2), 'params'), 'name'));

        $plan = $this->api('DELETE', '/services/'.$id, $this->owner, ['confirm' => false, 'deleteMembers' => true]);
        self::assertSame(['plan.backup_before', 'plan.delete_service', 'plan.delete_service', 'plan.delete_service'], array_column($plan['steps'], 'key'));
        self::assertSame(['kiwi', 'kiwi-web', 'kiwi-db'], array_column(array_column(array_slice($plan['steps'], 1), 'params'), 'name'));
        self::assertCount(3, $this->services(), 'a plan deletes nothing');

        $this->api('DELETE', '/services/'.$id, $this->owner, ['confirm' => true, 'deleteMembers' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame([], $this->services(), 'the app, its website and its database are gone');
    }

    public function testDeletingTheAppAloneKeepsTheMembersAndAReusedDatabaseIsNeverOffered(): void
    {
        $this->template();
        $db = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'shared-db', 'kind' => 'database', 'database' => ['engine' => 'mariadb', 'version' => '11']]);
        $this->install(['stack' => ['reuseDatabaseId' => $db['resource']['id']]]);
        $services = $this->services();
        self::assertNull($services['shared-db']->getStackParentId(), 'a reused database stays independent');
        $app = $this->api('GET', '/services/'.$services['kiwi']->getId(), $this->owner);
        self::assertSame([true, false], array_column($app['stack']['members'], 'owned'));

        $plan = $this->api('DELETE', '/services/'.$services['kiwi']->getId(), $this->owner, ['confirm' => false, 'deleteMembers' => true]);
        self::assertSame(['plan.backup_before', 'plan.delete_service', 'plan.delete_service'], array_column($plan['steps'], 'key'), 'only the website; the reused database is not offered');

        $this->api('DELETE', '/services/'.$services['kiwi']->getId(), $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertEqualsCanonicalizing(['kiwi-web', 'shared-db'], array_keys($this->services()));
    }

    public function testAFailureKeepsAReusedDatabase(): void
    {
        $this->template(install: "exit 1\n");
        $db = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'shared-db', 'kind' => 'database', 'database' => ['engine' => 'mariadb', 'version' => '11']]);
        self::assertSame('succeeded', $db['status']);
        $plan = $this->install(['stack' => ['reuseDatabaseId' => $db['resource']['id']]], confirm: false);
        self::assertSame(['plan.stack_database_reuse', 'plan.stack_website_create', 'plan.stack_address', 'plan.stack_script', 'plan.stack_rollback'], array_column($plan['steps'], 'key'));
        $job = $this->install(['stack' => ['reuseDatabaseId' => $db['resource']['id']]]);
        self::assertSame('failed', $job['status']);
        self::assertSame(['shared-db'], array_keys($this->services()), 'only the database that existed before is left');
    }

    public function testAnIncompatibleDatabaseIsRefusedInThePlan(): void
    {
        $this->template();
        $pg = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'pg', 'kind' => 'database', 'database' => ['engine' => 'postgres', 'version' => '17']]);
        $this->install(['stack' => ['reuseDatabaseId' => $pg['resource']['id']]], confirm: false);
        $this->assertProblem(422, 'stack.database_incompatible');
        $old = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'old', 'kind' => 'database', 'database' => ['engine' => 'mariadb', 'version' => '10.6']]);
        $this->install(['stack' => ['reuseDatabaseId' => $old['resource']['id']]], confirm: false);
        $this->assertProblem(422, 'stack.database_incompatible');
    }

    public function testLimitsAreCheckedInThePlanBeforeAnythingIsCreated(): void
    {
        $this->template();
        $before = count($this->services());
        $plan = $this->plan('Tiny', limits: ['maxServices' => 1, 'maxDatabases' => 1]);
        $env = $this->environment($this->customer('Tiny Co', $this->owner), 'tiny', $plan);
        $this->api('POST', "/environments/{$env->getId()}/services", $this->owner, ['name' => 'kiwi', 'kind' => 'catalog', 'confirm' => false, 'catalog' => ['catalogId' => 'local.kiwi-test', 'inputs' => ['GITHUB_TOKEN' => 'x-token-value']]]);
        $this->assertProblem(409, 'limit.exceeded');
        self::assertSame('maxServices', $this->lastProblem()['params']['limit']);

        $noDb = $this->plan('NoDb', limits: ['maxServices' => 4, 'maxDatabases' => 0]);
        $env2 = $this->environment($this->customer('NoDb Co', $this->owner), 'nodb', $noDb);
        $this->api('POST', "/environments/{$env2->getId()}/services", $this->owner, ['name' => 'kiwi', 'kind' => 'catalog', 'confirm' => true, 'catalog' => ['catalogId' => 'local.kiwi-test', 'inputs' => ['GITHUB_TOKEN' => 'x-token-value']]]);
        $this->assertProblem(409, 'limit.exceeded');
        self::assertSame('maxDatabases', $this->lastProblem()['params']['limit']);
        self::assertCount($before, $this->services(), 'nothing was created');
    }

    public function testStackVariablesMustNotBeInputsAndTheShapeIsValidated(): void
    {
        $this->api('POST', '/system/store/items', $this->operator, [
            'slug' => 'clash', 'name' => 'Clash', 'kind' => 'template', 'stack' => self::stack(),
            'inputs' => [['key' => 'DATABASE_URL', 'type' => 'password', 'label' => 'DB', 'required' => true]],
            'scripts' => ['install' => "echo x\n"],
        ]);
        self::assertSame(422, $this->statusCode(), 'the customer never types the connection string');
        foreach ([
            ['website' => ['documentRoot' => '../etc']],
            ['website' => ['documentRoot' => 'public', 'php' => ['extensions' => ['nonsense']]]],
            ['requires' => [['kind' => 'database', 'engine' => 'mariadb', 'as' => 'DATABASE_URL', 'format' => 'mysql://{user}@{host}/{db}']]],
            ['requires' => [['kind' => 'database', 'engine' => 'mariadb', 'as' => 'DATABASE_URL', 'format' => '{password}{unknown}']]],
            ['requires' => []],
        ] as $bad) {
            $this->api('POST', '/system/store/items', $this->operator, ['slug' => 'bad', 'name' => 'Bad', 'kind' => 'template', 'stack' => $bad, 'scripts' => ['install' => "echo x\n"]]);
            self::assertSame(422, $this->statusCode(), json_encode($bad));
        }
        $this->api('POST', '/system/store/items', $this->operator, ['slug' => 'ext', 'name' => 'Ext', 'kind' => 'extension', 'stack' => self::stack(), 'scripts' => ['install' => "echo x\n"]]);
        self::assertSame(422, $this->statusCode(), 'a stack belongs to a template');
    }

    public function testTheCustomerStoreShowsLabelsHiddenFieldsAndTheStack(): void
    {
        $item = $this->template();
        $shown = $this->api('GET', '/store/'.$item['id'], $this->owner);
        self::assertSame('mariadb', $shown['stack']['requires'][0]['engine']);
        $byKey = array_column($shown['inputs'], null, 'key');
        self::assertSame('GitHub-Token', $byKey['GITHUB_TOKEN']['label']);
        self::assertSame('Nur Leserecht', $byKey['GITHUB_TOKEN']['hint']);
        self::assertTrue($byKey['REPO_URL']['hidden']);
        self::assertFalse($byKey['GITHUB_TOKEN']['hidden']);
    }

    /** The seed of the KIWI entry (store-item.json + the scripts of the KIWI team): valid, within limits, installable as one stack, checksums intact */
    public function testTheKiwiSeedIsValidAndInstallsAsOneStack(): void
    {
        $dir = dirname(__DIR__, 4).'/docs/superpowers/specs/store-scripts/kiwi';
        $body = json_decode((string) file_get_contents($dir.'/store-item.json'), true, 32, JSON_THROW_ON_ERROR);
        $scripts = [];
        foreach (['install', 'update', 'uninstall', 'healthcheck'] as $phase) {
            $scripts[$phase] = (string) file_get_contents("{$dir}/{$phase}.sh");
            self::assertLessThanOrEqual(65536, strlen($scripts[$phase]), $phase.' stays within 64 KiB');
        }
        $item = $this->api('POST', '/system/store/items', $this->operator, ['slug' => 'kiwi-seed', 'visibility' => ['mode' => 'all', 'planIds' => []]] + ['scripts' => $scripts] + $body);
        self::assertSame(201, $this->statusCode(), json_encode($item));
        self::assertSame([], array_values(array_filter($item['findings'] ?? [], static fn (array $f) => $f['severity'] === 'error')));
        foreach ($scripts as $phase => $text) {
            self::assertSame(hash('sha256', $text), $item['head']['scriptSha256'][$phase], 'the checksum nexusd verifies is that of the delivered script');
        }
        $this->api('POST', "/system/store/items/{$item['id']}/publish", $this->operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());

        $job = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, [
            'name' => 'kiwi', 'kind' => 'catalog', 'confirm' => true,
            'catalog' => ['catalogId' => $item['id'], 'inputs' => ['GITHUB_TOKEN' => 'github_pat_SEED', 'ADMIN_EMAIL' => 'admin@example.test', 'ADMIN_PASSWORD' => 'Correct-Horse-9']],
        ]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $env = $this->nexusd->hosting->scriptEnvs[0];
        self::assertStringStartsWith('mysql://', $env['DATABASE_URL']);
        self::assertSame('main', $env['REPO_REF']);
        self::assertArrayNotHasKey('COMPOSER_GITHUB_TOKEN', $env, 'optional and left empty');
        self::assertStringStartsWith('https://', $env['APP_URL']);
    }

    /** The test run mirrors the stack in the disposable clone: MariaDB, the PHP website with imagick; the real services of the environment are not touched */
    public function testTheTestRunMirrorsTheStackInTheClone(): void
    {
        $item = $this->template();
        $job = $this->api('POST', "/system/store/items/{$item['id']}/versions/1.0.0/test-run", $this->operator, ['environmentId' => $this->environment->getId(), 'inputs' => ['GITHUB_TOKEN' => 'github_pat_TESTRUN']]);
        self::assertSame([202, 'succeeded', true], [$this->statusCode(), $job['status'], $job['result']['passed'] ?? null], json_encode($job));
        $temporary = 'c-'.strtolower($job['id']);
        $log = $this->nexusd->log;
        $ops = array_flip($log);
        self::assertLessThan(array_search('cell.egress.set', $log, true), array_search('database.create', $log, true), 'packages are installed before the network is closed');
        self::assertArrayHasKey('workload.deploy', $ops);
        $deploy = $this->nexusd->args[array_search('workload.deploy', $log, true)];
        self::assertSame([$temporary, 'php', 'public'], [$deploy['cell'], $deploy['runtime'], $deploy['documentRoot']]);
        self::assertContains('imagick', $deploy['php']['extensions']);
        $db = $this->nexusd->args[array_search('database.create', $log, true)];
        self::assertSame([$temporary, 'mariadb'], [$db['cell'], $db['engine']]);
        self::assertStringStartsWith('mysql://', $this->nexusd->hosting->scriptEnvs[0]['DATABASE_URL']);
        self::assertSame($temporary, $this->nexusd->hosting->scriptRuns[0]['cell']);
        self::assertSame([], $this->services(), 'nothing was created in the environment');
        self::assertStringNotContainsString('mysql://', json_encode($job));
        self::assertStringNotContainsString('pw-1', json_encode($job));
    }

    /** Real host 2026-11-28: nexusd timed out in the stack step, the cleanup marked the clone for deletion, the retry reused it and died with cell.pending_deletion */
    public function testARetriedTestRunKeepsItsCloneUntilTheLastAttempt(): void
    {
        $item = $this->template();
        $this->nexusd->failuresOnce['workload.deploy'] = new \App\Nexusd\NexusdException('nexusd.unavailable');
        $this->api('POST', "/system/store/items/{$item['id']}/versions/1.0.0/test-run", $this->operator, ['environmentId' => $this->environment->getId(), 'inputs' => ['GITHUB_TOKEN' => 'github_pat_TESTRUN']]);
        self::assertSame(500, $this->statusCode(), 'the test transport raises the retry (production: Messenger redelivers)');
        self::assertNotContains('cell.delete', $this->nexusd->log, 'a retryable failure leaves the clone to the retry');
        $job = $this->em->getRepository(Job::class)->findOneBy(['type' => 'store.item_test_run']);
        self::assertSame('queued', $job->getStatus());
        static::getContainer()->get(\App\Job\RunJobHandler::class)(new \App\Job\RunJob($job->getId())); // the retry
        $this->em->refresh($job);
        self::assertSame(['succeeded', true], [$job->getStatus(), $job->getResult()['passed'] ?? null], json_encode([$job->getErrorCode(), $job->getErrorParams()]));
        self::assertSame(['cell.delete'], array_values(array_intersect($this->nexusd->log, ['cell.delete'])), 'the clone is deleted once, after the successful attempt');
    }

    /** Real host 2026-11-29 (KIWI): composer + npm build need longer than the 140 s one nexusd operation may last. The script runs detached, the job polls. */
    public function testALongScriptIsPolledUntilItEndsAndStartedOnce(): void
    {
        $this->template();
        $this->nexusd->hosting->scriptRunningPolls = ['install' => 5]; // 5 polls at 30 s of simulated run time each: 2.5 min
        $job = $this->install();
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame(['install', 'healthcheck'], array_column($this->nexusd->hosting->scriptRuns, 'phase'), 'every script is started exactly once');
        self::assertContains('store.script.start', $this->nexusd->log);
        self::assertNotContains('store.script.run', $this->nexusd->log, 'no operation has to outlive the 140 s of nexusd');
        self::assertSame(7, $this->nexusd->hosting->statusCalls, '6 polls for install (5 running, 1 finished), 1 for the healthcheck');
        $step = null;
        foreach ($this->em->getRepository(Job::class)->findBy(['parentJobId' => $job['id']]) as $child) {
            foreach ($child->getLog()['entries'] ?? [] as $entry) {
                $entry['step'] === 'script_install' && $step = $entry;
            }
        }
        self::assertNotNull($step, 'the step keeps its name');
        self::assertSame('ok', $step['status']);
        // while running the step said "läuft seit …"; once finished it shows the duration, not a stale live note (real host)
        self::assertStringNotContainsString('läuft seit', (string) $step['detail'], 'a finished step keeps no live note');
        self::assertGreaterThanOrEqual(0, (int) $step['durationMs']);
        self::assertStringContainsString('timeout 1800 s', (string) $step['detail']);
        self::assertSame(0, $step['run']['exitCode']);
    }

    /** A retried job step attaches to the run that exists: the installer must not run twice */
    public function testARetriedTestRunAttachesToTheRunningScript(): void
    {
        $item = $this->template();
        $this->nexusd->hosting->scriptRunningPolls = ['install' => 2];
        $this->nexusd->failures['store.script.status'] = new \App\Nexusd\NexusdException('nexusd.unavailable'); // nexusd restarts and stays away longer than the job waits
        $this->api('POST', "/system/store/items/{$item['id']}/versions/1.0.0/test-run", $this->operator, ['environmentId' => $this->environment->getId(), 'inputs' => ['GITHUB_TOKEN' => 'github_pat_TESTRUN']]);
        self::assertSame(500, $this->statusCode(), 'the test transport raises the retry (production: Messenger redelivers)');
        $job = $this->em->getRepository(Job::class)->findOneBy(['type' => 'store.item_test_run']);
        self::assertSame('queued', $job->getStatus());
        self::assertCount(1, $this->nexusd->hosting->scriptRuns, 'started once so far');
        self::assertSame([], array_filter($this->nexusd->hosting->storeRuns, static fn (array $r) => $r['attached'] > 0));

        unset($this->nexusd->failures['store.script.status']);
        static::getContainer()->get(\App\Job\RunJobHandler::class)(new \App\Job\RunJob($job->getId())); // the retry
        $this->em->refresh($job);
        self::assertSame(['succeeded', true], [$job->getStatus(), $job->getResult()['passed'] ?? null], json_encode([$job->getErrorCode(), $job->getErrorParams()]));
        self::assertSame(['install', 'healthcheck'], array_column($this->nexusd->hosting->scriptRuns, 'phase'), 'the retry attached: the script did not start a second time');
        $attached = array_sum(array_column($this->nexusd->hosting->storeRuns, 'attached'));
        self::assertGreaterThanOrEqual(1, $attached, 'the retry attached to the run of the first attempt');
    }

    /** nexusd lost the process (cell restarted): a clear error, not a script that "succeeded" or a generic failure */
    public function testALostScriptRunFailsTheInstallWithAClearError(): void
    {
        $this->template();
        $this->nexusd->hosting->loseRuns = true;
        $job = $this->install();
        self::assertSame('failed', $job['status'], json_encode($job));
        self::assertSame('store.script_lost', $job['error']['code'] ?? null);
        self::assertSame([], $this->services(), 'the created services are removed again');
    }

    public function testTheConnectionStringIsUrlEncoded(): void
    {
        $require = self::stack()['requires'][0];
        $url = StackSpec::render($require, ['host' => 'db', 'port' => 3306, 'database' => 'kiwi', 'username' => 'kiwi'], 'p@ss:w/rd#1?&', '11.8');
        self::assertSame('mysql://kiwi:p%40ss%3Aw%2Frd%231%3F%26@db:3306/kiwi?serverVersion=11.8-MariaDB&charset=utf8mb4', $url);
    }

    public function testAReusedDatabaseGetsItsConnectionStringBuiltServerSideAndNeverShown(): void
    {
        $item = $this->template();
        $db = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'shared-db', 'kind' => 'database', 'database' => ['engine' => 'mariadb', 'version' => '11']]);
        self::assertSame('succeeded', $db['status']);
        $shown = $this->api('GET', '/store/'.$item['id'], $this->owner);
        self::assertNotContains('DATABASE_URL', array_column($shown['inputs'], 'key'), 'the wizard never offers the connection string, with a new or an existing database');

        $job = $this->install(['stack' => ['reuseDatabaseId' => $db['resource']['id']]]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $env = $this->nexusd->hosting->scriptEnvs[0];
        $reused = $this->services()['shared-db'];
        $connection = $reused->getSpec()['connection'];
        self::assertSame(1, preg_match('#^mysql://([^:]+):([^@]+)@([^:]+):(\d+)/([^?]+)\?serverVersion=(11[0-9.]*)-MariaDB&charset=utf8mb4$#', $env['DATABASE_URL'], $m), $env['DATABASE_URL']);
        self::assertSame([(string) $connection['username'], '127.0.0.1', (string) $connection['port'], (string) $connection['database']], [rawurldecode($m[1]), $m[3], $m[4], $m[5]], 'built from the credentials of the chosen database, host is the loopback address (service name is no DNS name in the cell)');
        $names = array_keys($this->services());
        sort($names);
        self::assertSame(['kiwi', 'kiwi-web', 'shared-db'], $names, 'no second database was created');
        $stored = json_encode(array_map(static fn (Job $j) => [$j->getPayload(), $j->getResult(), $j->getErrorParams()], $this->em->getRepository(Job::class)->findAll()))
            .json_encode(array_map(static fn (AuditEvent $e) => $e->toArray(), $this->em->getRepository(AuditEvent::class)->findAll()));
        self::assertStringNotContainsString('mysql://', $stored);
        self::assertStringNotContainsString(rawurldecode($m[2]), $stored, 'the password is not stored with a job or an audit entry');
        self::assertStringNotContainsString('mysql://', json_encode($this->api('GET', '/services/'.$this->services()['kiwi']->getId(), $this->owner)));
    }

    public function testDatabaseUrlIsNeverAFreeInput(): void
    {
        $this->api('POST', '/system/store/items', $this->operator, [
            'slug' => 'old-style', 'name' => 'Old', 'kind' => 'template', 'scripts' => ['install' => "echo x\n"],
            'inputs' => [['key' => 'DATABASE_URL', 'type' => 'text', 'label' => 'DB', 'required' => true]],
        ]);
        self::assertSame(422, $this->statusCode(), 'a template without a stack must declare `stack.requires` instead of asking for the connection string');
    }

    public function testAHiddenInputAlwaysUsesTheStoredDefaultAndIsNotExposed(): void
    {
        $item = $this->template(['source' => ['type' => 'script', 'git' => ['url' => 'https://github.com/secret-org/kiwi-private', 'ref' => 'v1.0.0']]]);
        $shown = $this->api('GET', '/store/'.$item['id'], $this->owner);
        $byKey = array_column($shown['inputs'], null, 'key');
        self::assertNull($byKey['REPO_URL']['default'], 'the preset of a hidden input is not shown');
        self::assertStringNotContainsString('secret-org', json_encode($shown));
        self::assertStringNotContainsString('secret-org', json_encode($this->api('GET', '/store', $this->owner)));

        // a client that sends a value for the hidden input is ignored: the stored default is used
        $job = $this->install(['inputs' => ['GITHUB_TOKEN' => 'github_pat_X', 'REPO_URL' => 'https://evil.example/steal']]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame('https://github.com/example/kiwi', $this->nexusd->hosting->scriptEnvs[0]['REPO_URL']);

        // the same for the test run of the operator
        $run = $this->api('POST', "/system/store/items/{$item['id']}/versions/1.0.0/test-run", $this->operator, ['environmentId' => $this->environment->getId(), 'inputs' => ['GITHUB_TOKEN' => 'github_pat_T', 'REPO_URL' => 'https://evil.example/steal']]);
        self::assertSame(202, $this->statusCode(), json_encode($run));
        self::assertSame('https://github.com/example/kiwi', $this->nexusd->hosting->scriptEnvs[1]['REPO_URL']);
    }

    public function testHelpLinksAreValidatedAndShown(): void
    {
        $input = static fn (array $links): array => ['key' => 'TOKEN', 'type' => 'password', 'label' => 'Token', 'required' => true, 'links' => $links];
        $create = fn (string $slug, array $links) => $this->api('POST', '/system/store/items', $this->operator, ['slug' => $slug, 'name' => 'L', 'kind' => 'template', 'visibility' => ['mode' => 'all', 'planIds' => []], 'scripts' => ['install' => "echo x\n"], 'inputs' => [$input($links)]]);
        $ok = [['label' => 'Fine-grained Token', 'url' => 'https://github.com/settings/personal-access-tokens/new'], ['label' => 'Classic', 'url' => 'https://github.com/settings/tokens/new?scopes=repo&description=OpenNexus%20KIWI']];
        $item = $create('links-ok', $ok);
        self::assertSame(201, $this->statusCode(), json_encode($item));
        self::assertSame($ok, $item['head']['inputs'][0]['links']);
        $this->api('POST', "/system/store/items/{$item['id']}/publish", $this->operator, ['confirm' => true]);
        $shown = $this->api('GET', '/store/'.$item['id'], $this->owner);
        self::assertSame($ok, $shown['inputs'][0]['links']);

        $bad = [
            'http' => [['label' => 'x', 'url' => 'http://example.org']],
            'javascript' => [['label' => 'x', 'url' => 'javascript:alert(1)']],
            'data' => [['label' => 'x', 'url' => 'data:text/html,<script>1</script>']],
            'credentials' => [['label' => 'x', 'url' => 'https://user:pw@example.org']],
            'no host' => [['label' => 'x', 'url' => 'https://']],
            'whitespace' => [['label' => 'x', 'url' => "https://example.org/a b"]],
            'label long' => [['label' => str_repeat('a', 81), 'url' => 'https://example.org']],
            'label empty' => [['label' => ' ', 'url' => 'https://example.org']],
            'too many' => array_fill(0, 6, ['label' => 'x', 'url' => 'https://example.org']),
            'not a list' => ['label' => 'x'],
        ];
        foreach ($bad as $name => $links) {
            $create('links-bad', $links);
            self::assertSame(422, $this->statusCode(), $name);
        }
    }

    public function testTheStackAsksNexusdForNodeToolsOnTheWebsiteAndRefusesUnknownVersions(): void
    {
        $stack = self::stack();
        $stack['website']['node'] = '22';
        $this->template(['stack' => $stack]);
        $job = $this->install();
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $php = null;
        foreach ($this->nexusd->log as $i => $op) {
            $op === 'workload.deploy' && ($this->nexusd->args[$i]['php']['node'] ?? null) !== null && $php = $this->nexusd->args[$i]['php'];
        }
        self::assertNotNull($php, 'workload.deploy of the website carries php.node');
        self::assertSame('22', $php['node']);

        $stack['website']['node'] = '20';
        $this->api('POST', '/system/store/items', $this->operator, ['slug' => 'bad-node', 'name' => 'Bad', 'kind' => 'template', 'stack' => $stack, 'scripts' => ['install' => "echo x\n"]]);
        self::assertSame(422, $this->statusCode(), 'only the Node.js majors nexusd offers');
    }

    /** The KIWI scripts: valid POSIX sh, standalone and within 64 KiB, hardening kept, the bundle repository and Node.js 22 declared */
    public function testTheKiwiScriptsAreValidShAndKeepTheHardening(): void
    {
        $dir = dirname(__DIR__, 4).'/docs/superpowers/specs/store-scripts/kiwi';
        $body = json_decode((string) file_get_contents($dir.'/store-item.json'), true, 32, JSON_THROW_ON_ERROR);
        $byKey = array_column($body['inputs'], null, 'key');
        self::assertSame('https://github.com/PROXCLOUT/core-management-bundle', $byKey['REPO_URL']['default']);
        self::assertTrue($byKey['REPO_URL']['hidden']);
        self::assertSame('22', $body['stack']['website']['node']);
        self::assertNotContains('DATABASE_URL', array_keys($byKey));
        foreach (['registry.npmjs.org:443', 'nodejs.org:443', 'getcomposer.org:443', 'repo.packagist.org:443'] as $host) {
            self::assertContains($host, $body['egress']);
        }
        foreach (['install', 'update'] as $phase) {
            $file = "{$dir}/{$phase}.sh";
            $text = (string) file_get_contents($file);
            self::assertLessThanOrEqual(65536, strlen($text));
            self::assertStringNotContainsString('. ./lib.sh', $text, 'store scripts are standalone');
            foreach (['s/\\$/\\\\$/g', "trap 'rm -f \"\$COMPOSER_HOME/auth.json\"", 'COMPOSER_GITHUB_TOKEN', 'PHP_VERSION_ID >= 80400', 'composer create-project', 'build_host_app', 'cache:warmup --env=prod --no-debug ||'] as $needle) {
                self::assertStringContainsString($needle, $text, "{$phase}.sh keeps: {$needle}");
            }
            $process = proc_open(['/bin/sh', '-n', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $err = stream_get_contents($pipes[2]);
            self::assertSame(0, proc_close($process), "sh -n {$phase}.sh: {$err}");
        }
        self::assertStringContainsString('core:setup', (string) file_get_contents($dir.'/install.sh'));
        self::assertStringContainsString('core:admin-create', (string) file_get_contents($dir.'/install.sh'));
        self::assertContains('api.github.com:443', $body['egress']);
        foreach (['REPO_KIND' => 'bundle', 'BUNDLE_PACKAGE' => 'coretecs/core-management-bundle', 'SYMFONY_VERSION' => '8.1'] as $key => $default) {
            self::assertTrue($byKey[$key]['hidden'] ?? false, $key.' is a hidden operator input');
            self::assertSame($default, $byKey[$key]['default']);
        }
    }

    /** Operator requirement 2026-11-28: no git clone of the bundle first; skeleton, then VCS repository + require, then composer install, then the bundle's own commands */
    public function testTheKiwiInstallOrderIsSkeletonThenComposerThenBundleCommands(): void
    {
        $dir = dirname(__DIR__, 4).'/docs/superpowers/specs/store-scripts/kiwi';
        foreach (['install', 'update'] as $phase) {
            $text = (string) file_get_contents("{$dir}/{$phase}.sh");
            self::assertStringContainsString('repos/$SLUG/contents/composer.json?ref=$REF', $text, 'name and Symfony line come from the bundle composer.json via the API');
            self::assertStringContainsString('curl -sS -K -', $text, 'the token goes through stdin, never into the arguments');
            self::assertStringNotContainsString('Authorization: Bearer $', str_replace('%s', '', $text), 'no token in an argument');
            self::assertLessThan(strpos($text, 'config repositories.opennexus-bundle vcs'), strpos($text, 'create-project "symfony/skeleton'), 'skeleton before the VCS repository');
            self::assertLessThan(strpos($text, 'require "$BUNDLE_NAME:$CONS"'), strpos($text, 'config repositories.opennexus-bundle vcs'));
            self::assertStringContainsString('REPO_KIND" = site', $text, 'the clone path is only for a finished website');
        }
        $install = (string) file_get_contents($dir.'/install.sh');
        self::assertStringContainsString('list core --format=json', $install, 'the bundle commands are discovered, not guessed');
        self::assertGreaterThan(strpos($install, 'build_host_app "$ROOT/www.tmp" install'), strpos($install, 'php bin/console core:install --no-ansi'), 'bundle commands run after the project exists');
        self::assertStringContainsString('git clone', substr($install, (int) strpos($install, 'REPO_KIND" = site ]; then')), 'clone only inside the site branch');
        self::assertSame(1, substr_count($install, 'git clone --depth'), 'one clone, in the site branch');
        self::assertStringContainsString('composer update "$BUNDLE_NAME"', str_replace('php "$COMPOSER_PHAR" update', 'composer update', (string) file_get_contents($dir.'/update.sh')));
        self::assertStringContainsString('TODO Bundle-Entwickler', $install);
        self::assertStringNotContainsString('console dbal:run-sql "', (string) file_get_contents($dir.'/healthcheck.sh').$install);
    }

    /** Real host 2026-11-28: "Datenbank nicht erreichbar": the DB service name is no DNS name in the cell. The script waits for the engine and says why */
    public function testTheKiwiInstallWaitsForTheDatabaseAndExplainsAnUnresolvableHost(): void
    {
        $dir = dirname(__DIR__, 4).'/docs/superpowers/specs/store-scripts/kiwi';
        $text = (string) file_get_contents($dir.'/install.sh');
        self::assertStringContainsString('wait_db', $text);
        self::assertStringContainsString('-ge 30', $text, 'up to 60 s at 2 s per attempt');
        self::assertStringContainsString('in der Zelle 127.0.0.1 nehmen', $text);
        // the probe itself, run against a closed port (retryable, rc 2) and an unresolvable name (fatal, rc 3)
        $probe = substr($text, (int) strpos($text, "db_probe() {\n"), (int) strpos($text, '# Wartet bis zu 60 s') - (int) strpos($text, "db_probe() {\n"));
        foreach (['mysql://u:p%40ss@127.0.0.1:1/db' => 2, 'mysql://u:p@nexus-no-such-service.invalid:3306/db' => 3] as $url => $expected) {
            $process = proc_open(['/bin/sh', '-c', $probe."\ndb_probe >/dev/null"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['DATABASE_URL' => $url, 'PATH' => getenv('PATH')]);
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            self::assertSame($expected, proc_close($process), $url);
        }
    }
}
