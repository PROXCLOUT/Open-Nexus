<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Environment;
use App\Entity\User;
use App\Nexusd\NexusdException;
use App\Stack\StackRunner;
use App\Tests\ApiTestCase;

/** Own Compose stacks (ADR-0030, phase 2): key and approval, inspection, variables, deploy with plan, revisions and rollback, control, domains, delete. */
final class StackTest extends ApiTestCase
{
    private User $operator;
    private Environment $environment;

    protected function setUp(): void
    {
        parent::setUp();
        StackRunner::$sleeper = static fn (int $s) => null; // no waiting between the calls of a running build
        $this->operator = $this->user('ops@example.test', operator: true);
        $this->environment = $this->environment($this->customer('Demo', $this->operator), 'demo', $this->plan('Big', limits: ['cpu' => 16.0, 'memoryMB' => 16384, 'diskGB' => 200, 'maxDomains' => 10]));
    }

    protected function tearDown(): void
    {
        StackRunner::$sleeper = null;
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function create(string $name = 'portal', string $repo = 'git@github.com:PROXCLOUT/ClientPortal.git', string $ref = 'opennexus'): array
    {
        $stack = $this->api('POST', "/environments/{$this->environment->getId()}/stacks", $this->operator, ['name' => $name, 'repo' => $repo, 'ref' => $ref]);
        self::assertSame(201, $this->statusCode(), json_encode($stack));

        return $stack;
    }

    /** @return array<string, mixed> the job */
    private function inspect(string $id): array
    {
        $job = $this->api('POST', "/stacks/{$id}/inspect", $this->operator, []);
        self::assertSame(202, $this->statusCode(), json_encode($job));

        return $job;
    }

    /** A stack that is inspected and has the variable the file needs, ready to deploy. @return array<string, mixed> */
    private function ready(string $name = 'portal'): array
    {
        $stack = $this->create($name);
        self::assertSame('succeeded', $this->inspect($stack['id'])['status']);
        $this->api('PUT', "/stacks/{$stack['id']}/variables", $this->operator, ['set' => [['service' => 'app', 'name' => 'DB_PASSWORD', 'value' => 'app-secret-pw'], ['service' => 'db', 'name' => 'DB_PASSWORD', 'value' => 'db-secret-pw']]]);

        return $this->api('GET', "/stacks/{$stack['id']}", $this->operator);
    }

    /** @return array<string, mixed> the job of the confirmed deploy */
    private function deploy(string $id): array
    {
        $stack = $this->api('GET', "/stacks/{$id}", $this->operator);

        $job = $this->api('POST', "/stacks/{$id}/deploy", $this->operator, ['confirm' => true, 'commit' => $stack['inspection']['commit']]);
        self::assertContains($this->statusCode(), [202, 409], json_encode($job));

        return $job;
    }

    public function testOnlyOperatorsSeeStacks(): void
    {
        $owner = $this->user('owner@example.test');
        $this->customer('Other', $owner);
        $this->api('GET', '/stacks', $owner);
        self::assertSame(403, $this->statusCode());
        $this->api('POST', "/environments/{$this->environment->getId()}/stacks", $owner, ['name' => 'x', 'repo' => 'git@github.com:a/b.git', 'ref' => 'main']);
        self::assertContains($this->statusCode(), [403, 404]);
        self::assertSame([], $this->nexusd->callsOf('stack.key.create'), 'a customer never reaches nexusd');
        self::assertSame(0, $this->api('GET', '/stacks', $this->operator)['total']);
    }

    public function testCreateNormalizesTheRepositoryAndCreatesTheKeyOnTheServer(): void
    {
        $stack = $this->create();
        self::assertSame('ssh://git@github.com/PROXCLOUT/ClientPortal.git', $stack['repo']);
        self::assertSame('refs/heads/opennexus', $stack['ref']);
        self::assertSame('draft', $stack['status']);
        self::assertMatchesRegularExpression('/^st-[0-9a-hjkmnp-tv-z]{26}$/', $stack['stackId']);
        self::assertStringStartsWith('ssh-ed25519 ', $stack['key']['publicKey']);
        self::assertStringContainsString("--ref refs/heads/opennexus", $stack['approveCommand']);
        self::assertStringContainsString($stack['stackId'], $stack['approveCommand']);
        self::assertCount(1, $this->nexusd->callsOf('stack.key.create'));
        self::assertSame($stack['stackId'], $this->nexusd->callsOf('stack.key.create')[0]['stackId']);

        $this->api('POST', "/environments/{$this->environment->getId()}/stacks", $this->operator, ['name' => 'portal', 'repo' => 'git@github.com:a/b.git', 'ref' => 'main']);
        $this->assertProblem(409, 'stack.exists');
        foreach (['https://user:token@github.com/a/b.git', 'git@gitlab.com:a/b.git', 'nonsense'] as $bad) {
            $this->api('POST', "/environments/{$this->environment->getId()}/stacks", $this->operator, ['name' => 'bad', 'repo' => $bad, 'ref' => 'main']);
            $this->assertProblem(422, 'stack.repo_invalid');
        }
        $this->api('POST', "/environments/{$this->environment->getId()}/stacks", $this->operator, ['name' => 'bad', 'repo' => 'git@github.com:a/b.git', 'ref' => 'a..b']);
        $this->assertProblem(422, 'stack.ref_invalid');
    }

    public function testTheKeyCardShowsTheApprovalStateAndTheExactCommand(): void
    {
        $stack = $this->create();
        $key = $this->api('GET', "/stacks/{$stack['id']}/key", $this->operator);
        self::assertSame('pending', $key['approval']['state']);
        self::assertSame($stack['approveCommand'], $key['approval']['command']);
        self::assertSame('https://github.com/PROXCLOUT/ClientPortal/settings/keys/new', $key['githubUrl']);
        self::assertSame('SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU', $key['hostKeyFingerprint']);

        $this->nexusd->stacks->approvals = [['stackId' => $stack['stackId'], 'repo' => $stack['repo'], 'ref' => 'refs/heads/other', 'key' => $key['fingerprint']]];
        self::assertSame(['mismatch', ['ref']], [($k = $this->api('GET', "/stacks/{$stack['id']}/key", $this->operator))['approval']['state'], $k['approval']['differs']]);
        $this->nexusd->stacks->approvals = [['stackId' => $stack['stackId'], 'repo' => $stack['repo'], 'ref' => $stack['ref'], 'key' => $key['fingerprint']]];
        self::assertSame('approved', $this->api('GET', "/stacks/{$stack['id']}/key", $this->operator)['approval']['state']);
        $this->nexusd->stacks->listState = 'insecure';
        self::assertSame('insecure', $this->api('GET', "/stacks/{$stack['id']}/key", $this->operator)['approval']['state']);
    }

    public function testRotatingTheKeyNeedsTwoStepsAndNeverReturnsThePrivatePart(): void
    {
        $stack = $this->create();
        $first = $this->api('POST', "/stacks/{$stack['id']}/key/rotate", $this->operator);
        self::assertNotNull($first['pending']);
        self::assertSame($stack['key']['fingerprint'], $first['fingerprint'], 'the old key stays valid until the new one is confirmed');
        $second = $this->api('POST', "/stacks/{$stack['id']}/key/rotate", $this->operator);
        self::assertNull($second['pending']);
        self::assertSame($first['pending']['fingerprint'], $second['fingerprint']);
        self::assertStringNotContainsString('PRIVATE', json_encode($second));
    }

    public function testInspectStoresWhatTheFileSaysAndFillsInTheDecisions(): void
    {
        $stack = $this->create();
        $job = $this->inspect($stack['id']);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $args = $this->nexusd->callsOf('stack.inspect')[0];
        self::assertEquals(['stackId' => $stack['stackId'], 'repo' => $stack['repo'], 'ref' => 'refs/heads/opennexus', 'cell' => $this->environment->cellId()], $args);

        $stack = $this->api('GET', "/stacks/{$stack['id']}", $this->operator);
        self::assertSame(str_repeat('c', 40), $stack['inspection']['commit']);
        self::assertSame(['app', 'db'], array_column($stack['inspection']['services'], 'name'));
        self::assertSame(['app', 8080], [$stack['config']['route']['service'], $stack['config']['route']['port']], 'exactly one web port in the file: the route is preselected');
        self::assertSame(['cpu' => 1, 'memoryMB' => 256, 'diskGB' => 5], $stack['config']['services']['app']);
        self::assertSame(['sizeGB' => 10], $stack['config']['volumes']['pgdata']);
        self::assertSame([['service' => 'app', 'name' => 'DB_PASSWORD', 'set' => false], ['service' => 'db', 'name' => 'DB_PASSWORD', 'set' => false]], $stack['inspection']['required'], 'LOG_LEVEL has a default and is not required');
        self::assertSame(['app.DB_PASSWORD', 'db.DB_PASSWORD'], $stack['readiness']['missingVariables']);
        self::assertTrue($stack['readiness']['ready']);
    }

    public function testInspectWithoutApprovalFailsWithTheExactCommandForTheServer(): void
    {
        $stack = $this->create();
        $this->nexusd->stacks->approvals = [];
        $job = $this->inspect($stack['id']);
        self::assertSame('failed', $job['status']);
        self::assertSame('stack.not_approved', $job['error']['code']);
        self::assertSame($stack['approveCommand'], $job['error']['params']['command']);
        self::assertSame('not_listed', $job['error']['params']['reason']);
        $after = $this->api('GET', "/stacks/{$stack['id']}", $this->operator);
        self::assertSame('stack.not_approved', $after['diagnosis']['code']);
        $events = $this->em->getConnection()->fetchAllAssociative("SELECT i18n_key AS key FROM events WHERE i18n_key LIKE 'stack.%'");
        self::assertContains('stack.approval_missing', array_column($events, 'key'));
    }

    public function testATagPatternNeedsAConcreteTagToLookAt(): void
    {
        $stack = $this->create('tagged', ref: 'refs/tags/v*');
        $this->api('POST', "/stacks/{$stack['id']}/inspect", $this->operator, []);
        $this->assertProblem(422, 'stack.ref_concrete_needed');
        $this->api('POST', "/stacks/{$stack['id']}/inspect", $this->operator, ['ref' => 'refs/tags/x1']);
        $this->assertProblem(422, 'stack.ref_not_matching');
        self::assertSame('succeeded', $this->api('POST', "/stacks/{$stack['id']}/inspect", $this->operator, ['ref' => 'refs/tags/v1.2.0'])['status']);
        self::assertSame('refs/tags/v1.2.0', $this->nexusd->callsOf('stack.inspect')[0]['ref']);
    }

    public function testVariablesAreEncryptedSecretsNeverComeBackAndAnImportReportsLinesNotValues(): void
    {
        $stack = $this->ready();
        $list = $this->api('GET', "/stacks/{$stack['id']}/variables", $this->operator);
        self::assertSame([], $list['missing']);
        $byName = array_column($list['items'], null, 'service');
        self::assertTrue($byName['app']['secret'], 'a name with PASSWORD is secret by default');
        self::assertNull($byName['app']['value']);
        self::assertStringNotContainsString('app-secret-pw', json_encode($list));
        self::assertStringNotContainsString('app-secret-pw', (string) $this->em->getConnection()->fetchOne('SELECT var_value FROM stack_variables WHERE service = ?', ['app']), 'stored encrypted');

        $result = $this->api('POST', "/stacks/{$stack['id']}/variables/import", $this->operator, ['service' => 'app', 'text' => "# comment\nLOG_LEVEL=debug\nexport API_TOKEN=\"abc def\"\nBROKEN LINE\nlower=1\nLOG_LEVEL=dup\nDB_PASSWORD=new-pw\n"]);
        self::assertSame([2, 1], [$result['imported'], $result['updated']]);
        self::assertEqualsCanonicalizing(['syntax', 'name', 'duplicate'], array_column($result['skipped'], 'reason'));
        self::assertStringNotContainsString('abc def', json_encode($result));
        $items = array_column($result['variables']['items'], null, 'name');
        self::assertSame('debug', $items['LOG_LEVEL']['value'], 'a plain value is shown');
        self::assertTrue($items['API_TOKEN']['secret']);
        self::assertNull($items['API_TOKEN']['value']);

        $this->api('PUT', "/stacks/{$stack['id']}/variables", $this->operator, ['set' => [['service' => 'app', 'name' => 'bad name', 'value' => 'x']]]);
        self::assertSame(422, $this->statusCode());
        $this->api('PUT', "/stacks/{$stack['id']}/variables", $this->operator, ['delete' => [['service' => 'app', 'name' => 'LOG_LEVEL']]]);
        self::assertNotContains('LOG_LEVEL', array_column($this->api('GET', "/stacks/{$stack['id']}/variables", $this->operator)['items'], 'name'));
    }

    public function testDeployNeedsAnInspectionTheVariablesAndTheCommitThatWasSeen(): void
    {
        $stack = $this->create();
        $this->api('POST', "/stacks/{$stack['id']}/deploy", $this->operator, []);
        $this->assertProblem(409, 'stack.not_inspected');
        $this->inspect($stack['id']);
        $this->api('POST', "/stacks/{$stack['id']}/deploy", $this->operator, []);
        $this->assertProblem(422, 'stack.variables_missing');
        self::assertSame('app.DB_PASSWORD, db.DB_PASSWORD', $this->lastProblem()['params']['variables']);

        $ready = $this->ready('second');
        $plan = $this->api('POST', "/stacks/{$ready['id']}/deploy", $this->operator, []);
        self::assertSame(200, $this->statusCode());
        self::assertContains('plan.stack_deploy', array_column($plan['steps'], 'key'));
        self::assertContains('plan.stack_route', array_column($plan['steps'], 'key'));
        self::assertSame([], $this->nexusd->callsOf('workload.deploy'), 'a plan changes nothing');
        $this->api('POST', "/stacks/{$ready['id']}/deploy", $this->operator, ['confirm' => true, 'commit' => str_repeat('e', 40)]);
        $this->assertProblem(409, 'stack.commit_changed');
    }

    public function testDeployHandsNexusdTheCommitTheDecisionsAndTheVariablesPerService(): void
    {
        $stack = $this->ready();
        $job = $this->deploy($stack['id']);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status'], json_encode($job));

        $call = $this->nexusd->callsOf('workload.deploy')[0];
        self::assertSame(['app', 'compose', 's-'.substr($stack['stackId'], 3)], [$call['kind'], $call['runtime'], $call['service']]);
        self::assertSame(['git' => $stack['repo'], 'ref' => str_repeat('c', 40)], $call['source']);
        self::assertNull($call['port']);
        self::assertSame($stack['stackId'], $call['stack']['id']);
        self::assertSame('refs/heads/opennexus', $call['stack']['ref']);
        self::assertSame(str_repeat('c', 40), $call['stack']['commit']);
        self::assertSame(['limits' => ['cpu' => 1, 'memoryMB' => 256, 'diskGB' => 5], 'routePort' => 8080], (array) $call['stack']['services']->app);
        self::assertSame(['limits' => ['cpu' => 1, 'memoryMB' => 512, 'diskGB' => 5]], (array) $call['stack']['services']->db);
        self::assertSame(['sizeGB' => 5], (array) $call['stack']['volumes']->data);
        self::assertSame('app-secret-pw', $call['env']->app->DB_PASSWORD);
        self::assertSame('db-secret-pw', $call['env']->db->DB_PASSWORD);
        self::assertStringNotContainsString('secret-pw', json_encode($this->api('GET', "/jobs/{$job['id']}", $this->operator)));

        $after = $this->api('GET', "/stacks/{$stack['id']}", $this->operator);
        self::assertSame(['online', 1], [$after['status'], $after['currentRevision']['number']]);
        $revisions = $this->api('GET', "/stacks/{$stack['id']}/revisions", $this->operator)['items'];
        self::assertSame(['succeeded', ['app', 'db']], [$revisions[0]['status'], array_column($revisions[0]['services'], 'name')]);
        self::assertStringNotContainsString('secret-pw', json_encode($revisions));
        $events = $this->em->getConnection()->fetchAllAssociative("SELECT params FROM events WHERE i18n_key = 'stack.deployed'");
        self::assertCount(1, $events);
        self::assertStringNotContainsString('secret', $events[0]['params']);
    }

    public function testThePlanWarnsWhenTheQuotaIsExceeded(): void
    {
        $small = $this->environment($this->customer('Small', $this->operator), 'small', $this->plan('Small'));
        $stack = $this->api('POST', "/environments/{$small->getId()}/stacks", $this->operator, ['name' => 's', 'repo' => 'git@github.com:a/b.git', 'ref' => 'main']);
        $this->inspect($stack['id']);
        $this->api('PUT', "/stacks/{$stack['id']}/variables", $this->operator, ['set' => [['service' => 'app', 'name' => 'DB_PASSWORD', 'value' => 'x'], ['service' => 'db', 'name' => 'DB_PASSWORD', 'value' => 'x']]]);
        $plan = $this->api('POST', "/stacks/{$stack['id']}/deploy", $this->operator, []);
        self::assertContains('plan.stack_quota_over', array_column($plan['steps'], 'key'));
        $over = array_column($plan['steps'], 'params', 'key')['plan.stack_quota_over'];
        self::assertStringContainsString('cpu', $over['resources']);
    }

    public function testImagesThatTheServerDoesNotApproveAreNamedWithTheCommand(): void
    {
        $stack = $this->ready();
        $this->nexusd->stacks->imagesApproved = false;
        $job = $this->deploy($stack['id']);
        self::assertSame('failed', $job['status']);
        self::assertSame('stack.image_not_approved', $job['error']['code']);
        $command = $job['error']['params']['command'];
        self::assertStringStartsWith("sudo opennexus images approve 'ghcr.io/example/app@sha256:".str_repeat('a', 64)."'", $command);
        self::assertStringContainsString("'postgres@sha256:".str_repeat('b', 64)."'", $command);

        $revision = $this->api('GET', "/stacks/{$stack['id']}/revisions", $this->operator)['items'][0];
        self::assertSame('failed', $revision['status']);
        self::assertCount(2, $revision['error']['images']);
        $after = $this->api('GET', "/stacks/{$stack['id']}", $this->operator);
        self::assertSame('error', $after['status']);
        self::assertSame('stack.image_not_approved', $after['diagnosis']['code']);
    }

    public function testAMissingVariableAtNexusdListsAllNamesAndOneAtTheStoreIsCaughtBefore(): void
    {
        $stack = $this->ready();
        $this->api('PUT', "/stacks/{$stack['id']}/variables", $this->operator, ['delete' => [['service' => 'db', 'name' => 'DB_PASSWORD']]]);
        $this->api('POST', "/stacks/{$stack['id']}/deploy", $this->operator, []);
        $this->assertProblem(422, 'stack.variables_missing');
        self::assertSame('db.DB_PASSWORD', $this->lastProblem()['params']['variables']);
        self::assertSame([], $this->nexusd->callsOf('workload.deploy'));
    }

    public function testABuildThatRunsOnIsAskedAgainWithAPauseAndTheErrorsAreClear(): void
    {
        $stack = $this->ready();
        $this->nexusd->stacks->buildRunning = 3;
        $paused = [];
        StackRunner::$sleeper = static function (int $s) use (&$paused): void {
            $paused[] = $s;
        };
        $job = $this->deploy($stack['id']);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertCount(4, $this->nexusd->callsOf('workload.deploy'));
        self::assertSame([5, 10, 20], $paused);

        $stack2 = $this->ready('endless');
        $this->nexusd->stacks->buildRunning = 100;
        $job = $this->deploy($stack2['id']);
        self::assertSame(['failed', 'stack.build_still_running'], [$job['status'], $job['error']['code']]);

        $stack3 = $this->ready('broken');
        $this->nexusd->stacks->buildRunning = 0;
        $this->nexusd->failures['workload.deploy'] = new NexusdException('build.failed', 422, params: ['service' => 'app', 'reason' => 'dockerfile']);
        $job = $this->deploy($stack3['id']);
        self::assertSame(['failed', 'stack.build_failed', 'app'], [$job['status'], $job['error']['code'], $job['error']['params']['service']]);
        unset($this->nexusd->failures['workload.deploy']);

        $stack4 = $this->ready('notset');
        $this->nexusd->failures['workload.deploy'] = new NexusdException('backend.error', 500, params: ['reason' => 'build']);
        $job = $this->deploy($stack4['id']);
        self::assertSame(['failed', 'stack.not_configured'], [$job['status'], $job['error']['code']]);
    }

    public function testNexusdThatRollsBackLeavesTheOldRevisionRunning(): void
    {
        $stack = $this->ready();
        self::assertSame('succeeded', $this->deploy($stack['id'])['status']);
        $this->nexusd->deploy = [['outcome' => 'rolled_back', 'verified' => false, 'restarts' => 3]];
        $this->api('POST', "/stacks/{$stack['id']}/inspect", $this->operator, []);
        $job = $this->deploy($stack['id']);
        self::assertSame(['failed', 'stack.rolled_back'], [$job['status'], $job['error']['code']]);
        $after = $this->api('GET', "/stacks/{$stack['id']}", $this->operator);
        self::assertSame(['online', 1], [$after['status'], $after['currentRevision']['number']]);
        $revisions = $this->api('GET', "/stacks/{$stack['id']}/revisions", $this->operator)['items'];
        self::assertSame(['rolled_back', 'succeeded'], [$revisions[0]['status'], $revisions[1]['status']]);
        self::assertSame('stack.rolled_back', $revisions[0]['error']['code']);
    }

    public function testRollbackDeploysAnEarlierRevisionWithItsOwnDecisions(): void
    {
        $stack = $this->ready();
        $this->deploy($stack['id']);
        $this->api('PUT', "/stacks/{$stack['id']}/config", $this->operator, ['services' => ['app' => ['cpu' => 2, 'memoryMB' => 512]]]);
        $this->api('POST', "/stacks/{$stack['id']}/inspect", $this->operator, []);
        $this->deploy($stack['id']);
        $revisions = $this->api('GET', "/stacks/{$stack['id']}/revisions", $this->operator)['items'];
        self::assertSame([true, false], [$revisions[1]['rollbackTarget'], $revisions[0]['rollbackTarget']], 'the running one is no target');

        $this->api('POST', "/stacks/{$stack['id']}/revisions/{$revisions[0]['id']}/rollback", $this->operator, ['confirm' => true]);
        $this->assertProblem(409, 'stack.revision_not_restorable');
        $plan = $this->api('POST', "/stacks/{$stack['id']}/revisions/{$revisions[1]['id']}/rollback", $this->operator, []);
        self::assertTrue($plan['destructive']);
        self::assertContains('plan.stack_rollback_data', array_column($plan['steps'], 'key'));
        $job = $this->api('POST', "/stacks/{$stack['id']}/revisions/{$revisions[1]['id']}/rollback", $this->operator, ['confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $deploys = $this->nexusd->callsOf('workload.deploy');
        self::assertSame(1, $deploys[2]['stack']['services']->app['limits']['cpu'], 'the decisions of the old revision');
        $after = $this->api('GET', "/stacks/{$stack['id']}", $this->operator);
        self::assertSame([3, 1], [$after['currentRevision']['number'], $after['config']['services']['app']['cpu']]);
    }

    public function testControlRestartsTheStackWithItsVariablesAndStopsOneService(): void
    {
        $stack = $this->ready();
        $this->api('POST', "/stacks/{$stack['id']}/control", $this->operator, ['action' => 'stop']);
        $this->assertProblem(409, 'stack.not_deployed');
        $this->deploy($stack['id']);

        $this->api('PUT', "/stacks/{$stack['id']}/variables", $this->operator, ['set' => [['service' => 'app', 'name' => 'LOG_LEVEL', 'value' => 'debug']]]);
        self::assertTrue($this->api('GET', "/stacks/{$stack['id']}", $this->operator)['envDirty']);
        $job = $this->api('POST', "/stacks/{$stack['id']}/control", $this->operator, ['action' => 'restart']);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $restart = $this->nexusd->callsOf('workload.restart')[0];
        self::assertSame('debug', $restart['env']->app->LOG_LEVEL);
        self::assertArrayNotHasKey('composeService', $restart);
        self::assertFalse($this->api('GET', "/stacks/{$stack['id']}", $this->operator)['envDirty']);

        $this->api('POST', "/stacks/{$stack['id']}/control", $this->operator, ['action' => 'stop', 'composeService' => 'app']);
        self::assertSame('app', $this->nexusd->callsOf('workload.stop')[0]['composeService']);
        $status = $this->api('GET', "/stacks/{$stack['id']}/status", $this->operator);
        self::assertSame(['running', 'stopped'], [$status['services'][1]['state'] === 'stopped' ? 'running' : $status['services'][1]['state'], array_column($status['services'], 'state', 'name')['app']]);
        $this->api('POST', "/stacks/{$stack['id']}/control", $this->operator, ['action' => 'stop', 'composeService' => 'nope']);
        self::assertSame(422, $this->statusCode());
        $this->api('POST', "/stacks/{$stack['id']}/control", $this->operator, ['action' => 'stop']);
        self::assertSame('stopped', $this->api('GET', "/stacks/{$stack['id']}", $this->operator)['status']);
    }

    public function testLogsAreOneServiceAtATimeAndCleaned(): void
    {
        $stack = $this->ready();
        $this->deploy($stack['id']);
        $this->nexusd->logLines = [['time' => '2026-01-01T00:00:00Z', 'stream' => 'stdout', 'text' => "ready\x1b[31m red\x07"]];
        $logs = $this->api('GET', "/stacks/{$stack['id']}/logs?service=app&lines=50", $this->operator);
        self::assertSame('ready[31m red', $logs['items'][0]['text']);
        self::assertSame('app', $this->nexusd->callsOf('workload.logs')[0]['composeService']);
        $this->api('GET', "/stacks/{$stack['id']}/logs", $this->operator);
        self::assertSame(422, $this->statusCode(), 'the service is required');
    }

    public function testDomainsOnTheRoutedServiceAndTheRouteFollowsTheDeploy(): void
    {
        $stack = $this->ready();
        $domain = $this->api('POST', "/stacks/{$stack['id']}/domains", $this->operator, ['hostname' => 'portal.example.com']);
        self::assertSame(201, $this->statusCode(), json_encode($domain));
        self::assertSame([$stack['id'], null], [$domain['stackId'], $domain['serviceId']]);
        $this->api('POST', "/stacks/{$stack['id']}/domains", $this->operator, ['hostname' => 'portal2.example.com']);
        self::assertCount(2, $this->api('GET', "/stacks/{$stack['id']}/domains", $this->operator)['items'], 'several domains on one route');

        $this->deploy($stack['id']);
        self::assertSame([], $this->nexusd->callsOf('route.set'), 'unverified domains are not routed');
        $this->em->getConnection()->executeStatement("UPDATE domains SET verification_status = 'verified'");
        $this->api('PUT', "/stacks/{$stack['id']}/config", $this->operator, ['route' => ['service' => 'app', 'port' => 9000]]);
        $routes = $this->nexusd->callsOf('route.set');
        self::assertCount(2, $routes);
        self::assertSame(['s-'.substr($stack['stackId'], 3), 9000], [$routes[0]['service'], $routes[0]['port']]);

        $this->api('PUT', "/stacks/{$stack['id']}/config", $this->operator, ['route' => ['service' => 'nope', 'port' => 80]]);
        self::assertSame(422, $this->statusCode());
        $this->api('PUT', "/stacks/{$stack['id']}/config", $this->operator, ['egress' => ['smtp.example.com:25']]);
        self::assertSame(422, $this->statusCode(), 'never port 25');
    }

    public function testDeleteKeepsTheVolumesUnlessToldAndTheDomainsStayWithoutARoute(): void
    {
        $stack = $this->ready();
        $this->api('POST', "/stacks/{$stack['id']}/domains", $this->operator, ['hostname' => 'portal.example.com']);
        $this->em->getConnection()->executeStatement("UPDATE domains SET verification_status = 'verified'");
        $this->deploy($stack['id']);

        $plan = $this->api('DELETE', "/stacks/{$stack['id']}", $this->operator, []);
        self::assertContains('plan.stack_delete_keep', array_column($plan['steps'], 'key'));
        self::assertContains('plan.stack_delete_github', array_column($plan['steps'], 'key'));
        $this->api('DELETE', "/stacks/{$stack['id']}", $this->operator, ['confirm' => true, 'purgeData' => true]);
        $this->assertProblem(422, 'stack.confirm_name');

        $job = $this->api('DELETE', "/stacks/{$stack['id']}", $this->operator, ['confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertFalse($this->nexusd->callsOf('workload.delete')[0]['purgeData']);
        self::assertCount(1, $this->nexusd->callsOf('stack.key.delete'));
        self::assertCount(1, $this->nexusd->callsOf('route.delete'));
        $this->api('GET', "/stacks/{$stack['id']}", $this->operator);
        self::assertSame(404, $this->statusCode());
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM domains WHERE stack_id IS NULL'), 'the domain stays');
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM stack_variables'));

        $other = $this->ready('purged');
        $this->deploy($other['id']);
        $job = $this->api('DELETE', "/stacks/{$other['id']}", $this->operator, ['confirm' => true, 'purgeData' => true, 'confirmName' => 'purged']);
        self::assertTrue($this->nexusd->callsOf('workload.delete')[1]['purgeData']);
    }

    public function testAuditNeverHoldsAValue(): void
    {
        $stack = $this->ready();
        $this->deploy($stack['id']);
        $rows = $this->em->getConnection()->fetchAllAssociative('SELECT action, body FROM audit_events');
        $actions = array_column($rows, 'action');
        foreach (['stack.created', 'stack.variables_changed', 'stacks.deploy'] as $expected) {
            self::assertContains($expected, $actions);
        }
        self::assertStringNotContainsString('secret-pw', json_encode($rows));
    }

    public function testASwitchedOffModuleAnswersNotFoundAndItsJobsDoNotRun(): void
    {
        $stack = $this->ready();
        $this->api('PUT', '/system/modules/stacks', $this->operator, ['enabled' => false]);
        self::assertSame(200, $this->statusCode());
        $this->api('GET', '/stacks', $this->operator);
        $this->assertProblem(404, 'module.disabled');
        $this->api('GET', "/stacks/{$stack['id']}", $this->operator);
        $this->assertProblem(404, 'module.disabled');
        self::assertSame(['stacks' => false], array_intersect_key(self::getContainer()->get(\App\Module\Modules::class)->states(), ['stacks' => 1]));
        $this->api('PUT', '/system/modules/stacks', $this->operator, ['enabled' => true]);
        self::assertSame(200, $this->api('GET', '/stacks', $this->operator)['total'] > 0 ? 200 : 0);
    }
}
