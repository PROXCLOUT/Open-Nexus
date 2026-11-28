<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\AuditEvent;
use App\Entity\Backup;
use App\Entity\Environment;
use App\Entity\Job;
use App\Entity\Service;
use App\Entity\User;
use App\Service\EnvStore;
use App\Tests\ApiTestCase;

/**
 * Updating installed store templates (ADR-0018, addendum "Updates"): "Update verfügbar", the plan with the release notes, the in-place update with a
 * protected snapshot first, the new version's `update` and `healthcheck`, secrets typed for one run only, a failing update that keeps the old version,
 * the stack that changed between versions (no in-place update, guided reinstall next to the old service) and the `uninstall` script on delete.
 */
final class StoreUpdateTest extends ApiTestCase
{
    private User $operator;
    private User $owner;
    private Environment $environment;
    private string $itemId = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->operator = $this->user('ops@example.test', true);
        $this->owner = $this->user('owner@example.test');
        $this->environment = $this->environment($this->customer('Demo', $this->owner), 'demo', $this->plan('P', limits: ['maxServices' => 6, 'maxDatabases' => 3]));
    }

    /** @return array<string, mixed> */
    private static function stack(): array
    {
        return [
            'website' => ['documentRoot' => 'public', 'php' => ['version' => '8.4', 'extensions' => ['intl', 'pdo_mysql']], 'urlAs' => 'APP_URL'],
            'requires' => [['kind' => 'database', 'engine' => 'mariadb', 'minVersion' => '10.11', 'as' => 'DATABASE_URL', 'format' => 'mysql://{user}:{password}@{host}:{port}/{db}?serverVersion={version}-MariaDB&charset=utf8mb4']],
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function inputs(string $repo = 'https://github.com/example/kiwi'): array
    {
        return [
            ['key' => 'GITHUB_TOKEN', 'type' => 'password', 'label' => 'GitHub-Token', 'required' => true, 'hint' => 'Nur Leserecht', 'example' => 'github_pat_…'],
            ['key' => 'REPO_URL', 'type' => 'text', 'label' => 'Repository', 'required' => true, 'default' => $repo, 'hidden' => true],
            ['key' => 'SITE_TITLE', 'type' => 'text', 'label' => 'Titel', 'required' => false],
        ];
    }

    /** Version 1.0.0 of the entry (no stack unless given), published. */
    private function template(array $override = []): void
    {
        $item = $this->api('POST', '/system/store/items', $this->operator, $override + [
            'slug' => 'kiwi-test', 'name' => 'KIWI Test', 'kind' => 'template', 'category' => 'cms', 'visibility' => ['mode' => 'all', 'planIds' => []],
            'permissions' => [], 'egress' => ['github.com:443'], 'timeoutSeconds' => 600, 'inputs' => self::inputs(),
            'scripts' => ['install' => "echo install 1.0.0\n", 'update' => "echo update 1.0.0\n", 'uninstall' => "echo uninstall 1.0.0\n", 'healthcheck' => "true\n"],
        ]);
        self::assertSame(201, $this->statusCode(), json_encode($item));
        $this->itemId = $item['id'];
        $this->api('POST', "/system/store/items/{$item['id']}/publish", $this->operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
    }

    /** The next version (changes + changelog), published or left as a draft. */
    private function release(array $changes, string $changelog, bool $publish = true): void
    {
        $this->api('PATCH', "/system/store/items/{$this->itemId}", $this->operator, $changes + ['changelog' => $changelog]);
        self::assertSame(200, $this->statusCode(), json_encode($this->lastProblem()));
        if ($publish) {
            $this->api('POST', "/system/store/items/{$this->itemId}/publish", $this->operator, ['confirm' => true]);
            self::assertSame(202, $this->statusCode());
        }
    }

    /** @return array<string, mixed> the installed service (job result) */
    private function install(string $name = 'kiwi'): array
    {
        $job = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, [
            'name' => $name, 'kind' => 'catalog', 'confirm' => true, 'catalog' => ['catalogId' => $this->itemId, 'inputs' => ['GITHUB_TOKEN' => 'github_pat_TOPSECRET', 'SITE_TITLE' => 'Mein Titel']],
        ]);
        self::assertSame('succeeded', $job['status'], json_encode($job));

        return $this->service($job['resource']['id']);
    }

    /** @return array<string, mixed> */
    private function service(string $id): array
    {
        return $this->api('GET', "/services/{$id}", $this->owner);
    }

    /** @param array<string, mixed> $body @return array<string, mixed> */
    private function update(string $id, array $body = [], ?User $as = null): array
    {
        return $this->api('POST', "/services/{$id}/store-update", $as ?? $this->owner, $body);
    }

    /** @return list<string> */
    private function phases(): array
    {
        return array_column($this->nexusd->hosting->scriptRuns, 'phase');
    }

    /** Everything the control plane keeps about jobs, audit and services as one text (secrets must not be in it) */
    private function everything(): string
    {
        $this->em->clear();

        return json_encode(array_map(static fn (Job $j) => [$j->getPayload(), $j->getResult(), $j->getErrorParams(), $j->getLog()], $this->em->getRepository(Job::class)->findAll()))
            .json_encode(array_map(static fn (AuditEvent $e) => $e->toArray(), $this->em->getRepository(AuditEvent::class)->findAll()))
            .json_encode(array_map(static fn (Service $s) => $s->getSpec(), $this->em->getRepository(Service::class)->findAll()));
    }

    // ───────── what is offered ─────────

    public function testAPublishedNewerVersionShowsUpEverywhereAndADraftOrDisabledEntryDoesNot(): void
    {
        $this->template();
        $service = $this->install();
        self::assertSame(['installedVersion' => '1.0.0', 'latestVersion' => '1.0.0', 'updateAvailable' => false], array_intersect_key($service['storeUpdate'], array_flip(['installedVersion', 'latestVersion', 'updateAvailable'])));
        self::assertSame([], $this->api('GET', '/system/store/updates', $this->operator)['items']);

        $this->release(['scripts' => ['update' => "echo update 1.0.1\n"]], 'Neu: schneller', publish: false);
        self::assertFalse($this->service($service['id'])['storeUpdate']['updateAvailable'], 'a draft is not offered');

        $this->api('POST', "/system/store/items/{$this->itemId}/publish", $this->operator, ['confirm' => true]);
        $shown = $this->service($service['id'])['storeUpdate'];
        self::assertSame([true, '1.0.1', null], [$shown['updateAvailable'], $shown['latestVersion'], $shown['blocked']]);
        self::assertSame($shown['installedVersion'], '1.0.0');
        $listed = array_values(array_filter($this->api('GET', '/services', $this->owner)['items'], static fn (array $s) => $s['name'] === 'kiwi'))[0];
        self::assertTrue($listed['storeUpdate']['updateAvailable'], 'the services list carries it for the badge');

        $overview = $this->api('GET', '/system/store/updates', $this->operator);
        self::assertSame(200, $this->statusCode());
        self::assertSame(1, $overview['total']);
        self::assertSame(['serviceId' => $service['id'], 'name' => 'kiwi', 'itemName' => 'KIWI Test', 'installedVersion' => '1.0.0', 'latestVersion' => '1.0.1', 'blocked' => null], array_intersect_key($overview['items'][0], array_flip(['serviceId', 'name', 'itemName', 'installedVersion', 'latestVersion', 'blocked'])));

        $this->api('POST', "/system/store/items/{$this->itemId}/disable", $this->operator, ['confirm' => true]);
        self::assertFalse($this->service($service['id'])['storeUpdate']['updateAvailable'], 'a withdrawn entry offers no update');
        self::assertSame([], $this->api('GET', '/system/store/updates', $this->operator)['items']);
    }

    public function testThePlanNamesTheNotesTheSnapshotAndTheSecretsAndChangesNothing(): void
    {
        $this->template();
        $service = $this->install();
        $this->release(['scripts' => ['update' => "echo update 1.0.1\n"]], 'Neu: schneller');
        $this->release(['scripts' => ['update' => "echo update 1.0.2\n"]], 'Behoben: Absturz beim Start');
        $runs = count($this->phases());

        $plan = $this->update($service['id']);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame(['plan.store_update_versions', 'plan.store_update_notes', 'plan.store_update_notes', 'plan.store_update_snapshot', 'plan.store_update_script', 'plan.store_update_healthcheck', 'plan.store_update_inputs', 'plan.store_update_rollback'], array_column($plan['steps'], 'key'));
        self::assertSame(['name' => 'kiwi', 'item' => 'KIWI Test', 'from' => '1.0.0', 'to' => '1.0.2'], (array) $plan['steps'][0]['params']);
        self::assertSame(['version' => '1.0.1', 'text' => 'Neu: schneller'], (array) $plan['steps'][1]['params']);
        self::assertSame('GITHUB_TOKEN', ((array) $plan['steps'][6]['params'])['keys']);
        self::assertCount($runs, $this->phases(), 'the plan runs nothing');
        self::assertSame('1.0.0', $this->service($service['id'])['storeUpdate']['installedVersion']);

        $ask = $this->service($service['id'])['storeUpdate']['askFor'] ?? null;
        self::assertNull($ask, 'the service view stays light; the dialog reads the plan');
    }

    // ───────── the update ─────────

    public function testUpdateRunsSnapshotUpdateAndHealthcheckWithTheTypedSecretAndRecordsTheVersion(): void
    {
        $this->template();
        $service = $this->install();
        $this->release(['inputs' => self::inputs('https://github.com/example/kiwi-v2'), 'scripts' => ['update' => "echo update 1.0.1\n"]], 'Neu: schneller');
        $this->nexusd->hosting->scriptRuns = [];
        $this->nexusd->hosting->scriptEnvs = [];

        $job = $this->update($service['id'], ['confirm' => true, 'inputs' => ['GITHUB_TOKEN' => 'github_pat_FRESH']]);
        self::assertSame([202, 'service.store_update', 'succeeded'], [$this->statusCode(), $job['type'], $job['status']], json_encode($job));
        self::assertSame(['update', 'healthcheck'], $this->phases());
        self::assertSame('1.0.1', $this->nexusd->hosting->scriptRuns[0]['version'], 'the script of the NEW version runs');

        // the inputs of the install carry over, the hidden one comes from the new version's default, the typed secret is used for this run
        $env = $this->nexusd->hosting->scriptEnvs[0];
        self::assertSame('github_pat_FRESH', $env['GITHUB_TOKEN']);
        self::assertSame('https://github.com/example/kiwi-v2', $env['REPO_URL']);
        self::assertSame('Mein Titel', $env['SITE_TITLE']);

        $after = $this->service($service['id']);
        self::assertSame('1.0.1', $after['catalog']['version']);
        self::assertSame('1.0.1', $after['storeUpdate']['installedVersion']);
        self::assertFalse($after['storeUpdate']['updateAvailable']);
        self::assertSame('online', $after['status']);

        // a protected snapshot came first and is on the job
        $backupId = $job['result']['backupId'];
        $backup = $this->em->find(Backup::class, $backupId);
        self::assertNotNull($backup);
        self::assertSame(['pre-deploy', true], [$backup->getKind(), $backup->isReady()]);
        self::assertStringStartsWith('pre-update: kiwi', $backup->getLabel());
        $steps = array_column($this->api('GET', "/jobs/{$job['id']}/log", $this->owner)['entries'], 'step');
        self::assertSame(['backup', 'script_update', 'script_healthcheck'], $steps);

        $audit = array_values(array_filter(array_map(static fn (AuditEvent $e) => $e->toArray(), $this->em->getRepository(AuditEvent::class)->findAll()), static fn (array $e) => $e['action'] === 'store.service.updated'));
        self::assertCount(1, $audit);
        self::assertSame(['1.0.0', '1.0.1'], [((array) $audit[0]['metadata'])['from'], ((array) $audit[0]['metadata'])['to']]);
    }

    public function testASecretTypedForTheUpdateIsNeverStoredAndLeftEmptyTheStoredOneIsUsed(): void
    {
        $this->template();
        $service = $this->install();
        $this->release(['scripts' => ['update' => "echo update 1.0.1\n"]], 'x');
        $this->update($service['id'], ['confirm' => true, 'inputs' => ['GITHUB_TOKEN' => 'github_pat_ONLYONCE']]);
        self::assertSame(202, $this->statusCode());

        self::assertStringNotContainsString('ONLYONCE', $this->everything(), 'not in a job payload, result, log, error, audit event or service spec');
        $stored = static::getContainer()->get(EnvStore::class)->plain($this->em->find(Service::class, $service['id']));
        self::assertSame('github_pat_TOPSECRET', $stored['CATALOG_GITHUB_TOKEN'], 'what the install stored stays as it was');
        foreach ($this->em->getRepository(Job::class)->findBy(['type' => 'service.store_update']) as $job) {
            self::assertArrayNotHasKey('inputs', $job->getPayload(), 'what was typed leaves the job when it is done');
        }

        // nothing typed: the stored secret is used
        $this->release(['scripts' => ['update' => "echo update 1.0.2\n"]], 'y');
        $this->nexusd->hosting->scriptEnvs = [];
        $this->update($service['id'], ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame('github_pat_TOPSECRET', $this->nexusd->hosting->scriptEnvs[0]['GITHUB_TOKEN']);
    }

    public function testAFailingUpdateKeepsTheOldVersionAndOffersTheSnapshot(): void
    {
        $this->template();
        $service = $this->install();
        $this->release(['scripts' => ['update' => "echo broken >&2\nexit 1\n"]], 'Kaputt');

        $job = $this->update($service['id'], ['confirm' => true, 'inputs' => ['GITHUB_TOKEN' => 'github_pat_FAILRUN']]);
        self::assertSame('failed', $job['status'], json_encode($job));
        self::assertSame('store.update_failed', $job['error']['code']);
        self::assertSame('update', $job['error']['params']['phase']);
        self::assertSame(['install', 'healthcheck', 'update'], $this->phases(), 'the healthcheck did not run after the failing update');

        $after = $this->service($service['id']);
        self::assertSame(['1.0.0', 'online'], [$after['catalog']['version'], $after['status']], 'the old version stays recorded and keeps running');
        $failure = $after['storeUpdate']['lastFailure'];
        self::assertSame(['1.0.1', 'update', $job['id']], [$failure['toVersion'], $failure['phase'], $failure['jobId']]);
        $backup = $this->em->find(Backup::class, $failure['backupId']);
        self::assertTrue($backup->isReady(), 'the snapshot exists and is ready');
        self::assertSame($failure['backupId'], $job['result']['backupId']);
        self::assertSame($failure['backupId'], $job['error']['params']['backupId']);

        $log = $this->api('GET', "/jobs/{$job['id']}/log", $this->owner);
        self::assertSame(['backup' => 'ok', 'script_update' => 'failed', 'script_healthcheck' => 'skipped'], array_column($log['entries'], 'status', 'step'));
        self::assertStringContainsString('non-zero', json_encode($log), 'the output of the script is on the job');
        self::assertStringNotContainsString('FAILRUN', $this->everything());

        // restoring from the snapshot is offered and plannable
        $plan = $this->api('POST', "/backups/{$failure['backupId']}/restore", $this->owner, []);
        self::assertSame(200, $this->statusCode(), json_encode($plan));

        // a new try is possible after the fix
        $this->release(['scripts' => ['update' => "echo fixed\n"]], 'Repariert');
        $retry = $this->update($service['id'], ['confirm' => true]);
        self::assertSame('succeeded', $retry['status'], json_encode($retry));
        self::assertSame('1.0.2', $this->service($service['id'])['catalog']['version']);
        self::assertNull($this->service($service['id'])['storeUpdate']['lastFailure'], 'a successful update clears the failure');
    }

    public function testAFailingHealthcheckAlsoKeepsTheOldVersion(): void
    {
        $this->template();
        $service = $this->install();
        $this->release(['scripts' => ['update' => "echo ok\n", 'healthcheck' => "exit 3\n"]], 'Healthcheck zu streng');
        $job = $this->update($service['id'], ['confirm' => true, 'inputs' => ['GITHUB_TOKEN' => 'x-token-1']]);
        self::assertSame(['failed', 'healthcheck'], [$job['status'], $job['error']['params']['phase']]);
        self::assertSame('1.0.0', $this->service($service['id'])['catalog']['version']);
    }

    public function testRightsGrowthNeedsConsent(): void
    {
        $this->template();
        $service = $this->install();
        $this->release(['egress' => ['github.com:443', 'registry.npmjs.org:443'], 'scripts' => ['update' => "echo u\n"]], 'Neues Netzziel');
        $plan = $this->update($service['id']);
        self::assertSame(['registry.npmjs.org:443'], array_values($plan['added']['egress']));
        $this->update($service['id'], ['confirm' => true]);
        $this->assertProblem(409, 'extension.permission_change_requires_consent');
        self::assertSame('1.0.0', $this->service($service['id'])['catalog']['version']);
        $job = $this->update($service['id'], ['confirm' => true, 'acceptEgress' => ['registry.npmjs.org:443']]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
    }

    // ───────── stack changes ─────────

    public function testAStackAddedBetweenVersionsCannotBeUpdatedInPlaceAndTheReinstallIsOffered(): void
    {
        $this->template();
        $service = $this->install();
        $this->release(['stack' => self::stack(), 'scripts' => ['install' => "echo install 1.0.1\n", 'update' => "echo update 1.0.1\n"]], 'Neu: MariaDB und PHP-Website');
        $runs = count($this->phases());
        $backups = count($this->em->getRepository(Backup::class)->findAll());

        $shown = $this->service($service['id'])['storeUpdate'];
        self::assertSame([true, 'stack_changed'], [$shown['updateAvailable'], $shown['blocked']]);
        self::assertSame('stack_changed', $this->api('GET', '/system/store/updates', $this->operator)['items'][0]['blocked']);

        $plan = $this->update($service['id']);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame(['plan.store_update_versions', 'plan.store_update_notes', 'plan.store_update_blocked_stack', 'plan.store_update_reinstall'], array_column($plan['steps'], 'key'));
        self::assertSame(['from' => '–', 'to' => 'mariadb 11.8 + php 8.4'], (array) $plan['steps'][2]['params']);
        self::assertSame(['code' => 'store.update_requires_reinstall', 'reason' => 'stack_changed', 'reinstall' => ['serviceId' => $service['id'], 'version' => '1.0.1']], $plan['blocked']);

        $this->update($service['id'], ['confirm' => true, 'inputs' => ['GITHUB_TOKEN' => 'github_pat_X']]);
        $this->assertProblem(409, 'store.update_requires_reinstall');
        self::assertSame('stack_changed', $this->lastProblem()['params']['reason']);
        self::assertCount($runs, $this->phases(), 'no script ran');
        self::assertCount($backups, $this->em->getRepository(Backup::class)->findAll(), 'no snapshot was taken');
        self::assertSame(['1.0.0', 'online'], [$this->service($service['id'])['catalog']['version'], $this->service($service['id'])['status']]);
    }

    public function testAVersionWithoutUpdateScriptCannotBeUpdatedInPlaceEither(): void
    {
        $this->template();
        $service = $this->install();
        $this->release(['scripts' => ['update' => null]], 'ohne Update-Skript');
        self::assertSame('no_update_script', $this->service($service['id'])['storeUpdate']['blocked']);
        $plan = $this->update($service['id']);
        self::assertSame('plan.store_update_blocked_script', $plan['steps'][2]['key'] ?? $plan['steps'][1]['key']);
        $this->update($service['id'], ['confirm' => true]);
        $this->assertProblem(409, 'store.update_requires_reinstall');
    }

    public function testTheGuidedReinstallInstallsTheNewVersionWithItsStackNextToTheOldServiceAndKeepsTheOneUntilItIsDeleted(): void
    {
        $this->template();
        $old = $this->install();
        $this->release(['stack' => self::stack(), 'scripts' => ['install' => "echo install 1.0.1\n", 'update' => "echo update 1.0.1\n"]], 'Neu: MariaDB und PHP-Website');
        $this->nexusd->hosting->scriptRuns = [];
        $this->nexusd->hosting->scriptEnvs = [];

        $plan = $this->api('POST', "/services/{$old['id']}/store-reinstall", $this->owner, []);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame(['plan.store_reinstall_keep_old', 'plan.stack_database_create', 'plan.stack_website_create', 'plan.stack_address', 'plan.stack_script', 'plan.stack_rollback', 'plan.store_reinstall_then_delete'], array_column($plan['steps'], 'key'));
        self::assertSame(['name' => 'kiwi', 'new' => 'kiwi-2', 'from' => '1.0.0', 'to' => '1.0.1'], (array) $plan['steps'][0]['params']);
        self::assertSame(['kiwi'], array_column($this->api('GET', '/services', $this->owner)['items'], 'name'), 'the plan creates nothing');

        $job = $this->api('POST', "/services/{$old['id']}/store-reinstall", $this->owner, ['confirm' => true]);
        self::assertSame([202, 'stack.install', 'succeeded'], [$this->statusCode(), $job['type'], $job['status']], json_encode($job));
        $services = array_column($this->api('GET', '/services', $this->owner)['items'], null, 'name');
        self::assertEqualsCanonicalizing(['kiwi', 'kiwi-2', 'kiwi-2-db', 'kiwi-2-web'], array_keys($services));

        // the old service is untouched; the new one runs the new version with the stack and knows what it replaces
        $kept = $this->service($old['id']);
        self::assertSame(['1.0.0', 'online'], [$kept['catalog']['version'], $kept['status']]);
        self::assertSame(['id' => $services['kiwi-2']['id'], 'name' => 'kiwi-2'], $kept['storeUpdate']['replacedBy']);
        self::assertSame('1.0.1', $services['kiwi-2']['catalog']['version']);
        self::assertSame(['serviceId' => $old['id'], 'name' => 'kiwi', 'version' => '1.0.0'], $services['kiwi-2']['catalog']['replaces']);
        self::assertSame(['install', 'healthcheck'], $this->phases());
        $env = $this->nexusd->hosting->scriptEnvs[0];
        self::assertSame('github_pat_TOPSECRET', $env['GITHUB_TOKEN'], 'the secret of the old service is taken over');
        self::assertSame('Mein Titel', $env['SITE_TITLE']);
        self::assertStringStartsWith('mysql://', $env['DATABASE_URL']);

        // only one successor, and the old service is deleted by the person once the new one runs
        $this->api('POST', "/services/{$old['id']}/store-reinstall", $this->owner, ['confirm' => true]);
        $this->assertProblem(409, 'store.already_reinstalled');
        $this->api('DELETE', "/services/{$old['id']}", $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertEqualsCanonicalizing(['kiwi-2', 'kiwi-2-db', 'kiwi-2-web'], array_column($this->api('GET', '/services', $this->owner)['items'], 'name'));
        self::assertSame('online', $this->service($services['kiwi-2']['id'])['status']);
    }

    // ───────── uninstall ─────────

    public function testDeletingATemplateServiceRunsTheUninstallScriptOfItsVersion(): void
    {
        $this->template();
        $service = $this->install();
        $this->nexusd->hosting->scriptRuns = [];
        $job = $this->api('DELETE', "/services/{$service['id']}", $this->owner, ['confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame(['uninstall'], $this->phases());
        self::assertSame('1.0.0', $this->nexusd->hosting->scriptRuns[0]['version']);
        self::assertSame('github_pat_TOPSECRET', $this->nexusd->hosting->scriptEnvs[count($this->nexusd->hosting->scriptEnvs) - 1]['GITHUB_TOKEN'], 'the script gets the values of the install');
        self::assertSame([], $this->api('GET', '/services', $this->owner)['items']);
        self::assertStringNotContainsString('TOPSECRET', $this->everything());
    }

    public function testAFailingUninstallScriptNeverBlocksTheDeletionAndIsOnTheJob(): void
    {
        $this->template(['scripts' => ['install' => "echo i\n", 'uninstall' => "echo cannot >&2\nexit 2\n", 'healthcheck' => "true\n"]]);
        $service = $this->install();
        $job = $this->api('DELETE', "/services/{$service['id']}", $this->owner, ['confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame([], $this->api('GET', '/services', $this->owner)['items'], 'the service is gone anyway');
        $log = $this->api('GET', "/jobs/{$job['id']}/log", $this->owner);
        $step = array_values(array_filter($log['entries'], static fn (array $e) => $e['step'] === 'script_uninstall'))[0];
        self::assertSame(['failed', 1], [$step['status'], $step['run']['exitCode']]); // the fake reports 1 for every failing script
    }

    public function testNoUninstallScriptMeansNoRunAndAFailedInstallRollsBackWithoutOne(): void
    {
        $this->template(['scripts' => ['install' => "echo i\n", 'healthcheck' => "true\n"]]);
        $service = $this->install();
        $this->nexusd->hosting->scriptRuns = [];
        $this->api('DELETE', "/services/{$service['id']}", $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame([], $this->phases());

        // a stack install that fails rolls its services back; there is nothing to uninstall
        $this->api('DELETE', "/system/store/items/{$this->itemId}", $this->operator, ['confirm' => true]);
        $this->template(['slug' => 'kiwi-broken', 'stack' => self::stack(), 'scripts' => ['install' => "exit 1\n", 'uninstall' => "echo u\n"]]);
        $this->itemId = 'local.kiwi-broken';
        $this->nexusd->hosting->scriptRuns = [];
        $job = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'broken', 'kind' => 'catalog', 'confirm' => true, 'catalog' => ['catalogId' => 'local.kiwi-broken', 'inputs' => ['GITHUB_TOKEN' => 'github_pat_B']]]);
        self::assertSame('failed', $job['status']);
        self::assertNotContains('uninstall', $this->phases());
    }

    // ───────── authorization ─────────

    public function testOnlyTheOwnersOfTheServiceMayUpdateAndTheOverviewIsForOperators(): void
    {
        $this->template();
        $service = $this->install();
        $this->release(['scripts' => ['update' => "echo u\n"]], 'x');

        $stranger = $this->user('stranger@example.test');
        $this->customer('Other', $stranger);
        $this->update($service['id'], ['confirm' => true], $stranger);
        self::assertSame(404, $this->statusCode(), 'a foreign service is not even visible');
        $this->api('POST', "/services/{$service['id']}/store-reinstall", $stranger, []);
        self::assertSame(404, $this->statusCode());
        $this->api('GET', '/system/store/updates', $this->owner);
        self::assertSame(403, $this->statusCode(), 'the overview is for operators (store.read)');

        // a change of consequence: the fresh proof of the person (x-reauth)
        $this->autoReauth = false;
        $this->update($service['id'], ['confirm' => true]);
        $this->assertProblem(403, 'auth.reauth_required');
        self::assertSame('1.0.0', $this->service($service['id'])['catalog']['version']);
        $this->autoReauth = true;

        // an operator may do it for the customer (service.manage), and sees it in the overview
        $job = $this->update($service['id'], ['confirm' => true], $this->operator);
        self::assertSame('succeeded', $job['status'], json_encode($job));
    }

    public function testOnlyServicesOfLocalTemplatesAreUpdatable(): void
    {
        $job = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $website = $this->service($job['resource']['id']);
        self::assertArrayNotHasKey('storeUpdate', $website);
        $this->update($website['id'], ['confirm' => true]);
        $this->assertProblem(409, 'store.not_updatable');

        $this->template();
        $service = $this->install();
        $this->update($service['id']);
        $this->assertProblem(409, 'store.up_to_date');
    }
}
