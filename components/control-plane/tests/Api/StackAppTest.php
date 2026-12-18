<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Api\ProblemException;
use App\Entity\Environment;
use App\Entity\Job;
use App\Entity\Service;
use App\Entity\User;
use App\Store\Stack\StackSpec;
use App\Tests\ApiTestCase;

/**
 * A store template whose stack creates an App (Node) service (ADR-0018 addendum "Stack mit App"): the install script builds the code in the cell
 * (Node.js and allowlisted Debian packages prepared by nexusd first), then the service starts with the platform variables and the health check runs.
 */
final class StackAppTest extends ApiTestCase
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
            'app' => ['node' => '22', 'startCommand' => 'sh /srv/project/app/opennexus/start.sh', 'healthPath' => '/api/health', 'urlAs' => 'APP_URL'],
            'systemPackages' => ['libnss3', 'libgbm1', 'fonts-liberation'],
        ];
    }

    /** @param array<string, mixed> $override @return array<string, mixed> */
    private function template(array $override = [], string $install = "echo installing\n", string $update = "echo updating\n", string $health = "true\n"): array
    {
        $item = $this->api('POST', '/system/store/items', $this->operator, $override + [
            'slug' => 'wwwa-test', 'name' => 'WWWA Test', 'kind' => 'template', 'category' => 'other', 'visibility' => ['mode' => 'all', 'planIds' => []],
            'permissions' => [], 'egress' => ['github.com:443'], 'timeoutSeconds' => 1800, 'stack' => self::stack(),
            'inputs' => [
                ['key' => 'GITHUB_TOKEN', 'type' => 'password', 'label' => 'GitHub-Token', 'required' => true],
                ['key' => 'APP_URL', 'type' => 'text', 'label' => 'Adresse', 'required' => false],
            ],
            'scripts' => ['install' => $install, 'update' => $update, 'healthcheck' => $health],
        ]);
        self::assertSame(201, $this->statusCode(), json_encode($item));
        $this->api('POST', "/system/store/items/{$item['id']}/publish", $this->operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());

        return $item;
    }

    /** @return array<string, mixed> */
    private function install(bool $confirm = true): array
    {
        return $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, [
            'name' => 'wwwa', 'kind' => 'catalog', 'confirm' => $confirm,
            'catalog' => ['catalogId' => 'local.wwwa-test', 'inputs' => ['GITHUB_TOKEN' => 'github_pat_TOPSECRET']],
        ]);
    }

    /** @return array<string, Service> */
    private function services(): array
    {
        $this->em->clear();
        $out = [];
        foreach ($this->em->getRepository(Service::class)->findAll() as $service) {
            $out[$service->getName()] = $service;
        }

        return $out;
    }

    public function testStackSpecValidation(): void
    {
        $ok = StackSpec::parse(['app' => ['startCommand' => 'sh /srv/project/app/opennexus/start.sh'], 'systemPackages' => ['libnss3', 'libgbm1', 'libnss3']]);
        self::assertSame(['node' => '22', 'startCommand' => 'sh /srv/project/app/opennexus/start.sh', 'port' => 3000, 'healthPath' => '/', 'urlAs' => null], $ok['app']);
        self::assertSame(['libgbm1', 'libnss3'], $ok['systemPackages'], 'sorted, unique');
        self::assertSame(['node', 'dist/server.js'], StackSpec::startArgv('node dist/server.js'));
        // a stack without the new keys keeps exactly the old shape
        self::assertSame(['website', 'requires'], array_keys((array) StackSpec::parse(['website' => ['documentRoot' => 'public']])));

        $bad = [
            'sh -c' => ['app' => ['startCommand' => 'sh -c /srv/project/x.sh']],
            'sh inline' => ['app' => ['startCommand' => 'sh -c id']],
            'sh outside' => ['app' => ['startCommand' => 'sh /etc/rc.sh']],
            'sh traversal' => ['app' => ['startCommand' => 'sh /srv/project/../etc/x.sh']],
            'sh two words' => ['app' => ['startCommand' => 'sh /srv/project/a.sh extra']],
            'sh no .sh' => ['app' => ['startCommand' => 'sh /srv/project/app/start.py']],
            'bash' => ['app' => ['startCommand' => 'bash /srv/project/a.sh']],
            'yarn' => ['app' => ['startCommand' => 'yarn start']],
            'shell line' => ['app' => ['startCommand' => 'node a.js && id']],
            'node version' => ['app' => ['startCommand' => 'node a.js', 'node' => '20']],
            'low port' => ['app' => ['startCommand' => 'node a.js', 'port' => 80]],
            'health path' => ['app' => ['startCommand' => 'node a.js', 'healthPath' => 'x']],
            'app and website' => ['app' => ['startCommand' => 'node a.js'], 'website' => ['documentRoot' => 'public']],
            'unknown key' => ['app' => ['startCommand' => 'node a.js', 'image' => 'x']],
            'package git' => ['app' => ['startCommand' => 'node a.js'], 'systemPackages' => ['git']],
            'package option' => ['app' => ['startCommand' => 'node a.js'], 'systemPackages' => ['--allow-unauthenticated']],
            'package glob' => ['app' => ['startCommand' => 'node a.js'], 'systemPackages' => ['libnss3*']],
        ];
        foreach ($bad as $name => $raw) {
            try {
                StackSpec::parse($raw);
                self::fail($name.' must be refused');
            } catch (ProblemException) {
                self::assertTrue(true);
            }
        }
        self::assertSame(['node' => '24', 'systemPackages' => ['libnss3']], StackSpec::prepare(['app' => ['node' => '24'], 'systemPackages' => ['libnss3']]));
        self::assertNull(StackSpec::prepare(['website' => ['documentRoot' => 'x']]));
    }

    public function testTheAllowlistEqualsTheOneInNexusd(): void
    {
        $go = (string) file_get_contents(dirname(__DIR__, 4).'/components/nexusd/internal/ops/storeprepare.go');
        preg_match_all('/^\t"([a-z0-9.+-]+)":\s+"chromium: /m', $go, $m);
        $names = $m[1];
        sort($names);
        self::assertSame($names, StackSpec::SYSTEM_PACKAGES);
    }

    public function testTheEditorRefusesAnAppWithoutInstallScriptOrOfAnotherSource(): void
    {
        $this->api('POST', '/system/store/items', $this->operator, [
            'slug' => 'bad-app', 'name' => 'Bad', 'kind' => 'template', 'category' => 'other', 'visibility' => ['mode' => 'all', 'planIds' => []], 'permissions' => [], 'egress' => [],
            'timeoutSeconds' => 60, 'stack' => self::stack(), 'inputs' => [], 'scripts' => ['healthcheck' => "true\n"],
        ]);
        self::assertSame(422, $this->statusCode());
        $this->api('POST', '/system/store/items', $this->operator, [
            'slug' => 'bad-pkg', 'name' => 'Bad', 'kind' => 'template', 'category' => 'other', 'visibility' => ['mode' => 'all', 'planIds' => []], 'permissions' => [], 'egress' => [],
            'timeoutSeconds' => 60, 'stack' => ['app' => ['startCommand' => 'node a.js'], 'systemPackages' => ['openssh-server']], 'inputs' => [], 'scripts' => ['install' => "true\n"],
        ]);
        self::assertSame(422, $this->statusCode());
    }

    public function testThePlanNamesTheAppAndThePackages(): void
    {
        $this->template();
        $plan = $this->install(false);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame(['plan.stack_app_create', 'plan.stack_address', 'plan.stack_system_packages', 'plan.stack_script', 'plan.stack_rollback'], array_column($plan['steps'], 'key'));
        self::assertSame(['name' => 'wwwa-app', 'node' => '22', 'port' => 3000], $plan['steps'][0]['params']);
        self::assertSame(['packages' => 'fonts-liberation, libgbm1, libnss3'], $plan['steps'][2]['params']);
        self::assertSame([], $this->services());
    }

    public function testInstallPreparesBuildsStartsTheAppThenRunsTheHealthcheck(): void
    {
        $this->template();
        $job = $this->install();
        self::assertSame([202, 'stack.install', 'succeeded'], [$this->statusCode(), $job['type'], $job['status']], json_encode($job));

        $services = $this->services();
        self::assertEqualsCanonicalizing(['wwwa', 'wwwa-app'], array_keys($services));
        $app = $services['wwwa-app'];
        self::assertSame(['app', 'online'], [$app->getKind(), $app->getStatus()]);
        self::assertSame($services['wwwa']->getId(), $app->getStackParentId());
        $spec = $app->getSpec();
        self::assertSame(['stack'], [$spec['source']['type']]);
        self::assertSame(['22', 'sh /srv/project/app/opennexus/start.sh'], [$spec['node']['version'], $spec['node']['startCommand']]);
        self::assertSame('/api/health', $spec['healthCheck']['path']);
        $link = $services['wwwa']->getSpec()['stack'];
        self::assertSame([$app->getId(), $app->getId()], [$link['appId'], $link['websiteId']]);

        // order: install (with prepare) -> app deployed -> healthcheck (no prepare)
        $runs = $this->nexusd->hosting->scriptRuns;
        self::assertSame(['install', 'healthcheck'], array_column($runs, 'phase'));
        self::assertSame(['node' => '22', 'systemPackages' => ['fonts-liberation', 'libgbm1', 'libnss3']], $runs[0]['prepare']);
        self::assertNull($runs[1]['prepare']);

        // what nexusd got for the app: runtime node, source.stack, the sh start command as an argument list, nothing to install, the platform's variables
        $deployed = $this->nexusd->services[$this->environment->cellId()][$app->getWorkload()]['args'];
        self::assertSame(['runtime' => 'node', 'source' => ['stack' => true], 'port' => 3000], ['runtime' => $deployed['runtime'], 'source' => $deployed['source'], 'port' => $deployed['port']]);
        self::assertSame(['sh', '/srv/project/app/opennexus/start.sh'], $deployed['node']['startCommand']);
        self::assertSame([[], null], [$deployed['node']['installCommand'], $deployed['node']['buildCommand']]);
        $env = (array) $deployed['env'];
        self::assertSame('1', $env['TRUST_PROXY']);
        self::assertStringStartsWith('https://', $env['PUBLIC_URL']);

        // the address of the app is the address of the application, and the script got it as APP_URL
        self::assertSame($env['PUBLIC_URL'], $this->nexusd->hosting->scriptEnvs[0]['APP_URL']);
        self::assertStringNotContainsString('TOPSECRET', json_encode($this->api('GET', '/services/'.$services['wwwa']->getId(), $this->owner)));

        $view = $this->api('GET', '/services/'.$services['wwwa']->getId(), $this->owner);
        self::assertSame([['id' => $app->getId(), 'name' => 'wwwa-app', 'kind' => 'app', 'role' => 'website', 'owned' => true]], $view['stack']['members']);
        self::assertSame('website', $this->api('GET', '/services/'.$app->getId(), $this->owner)['stack']['role']);
    }

    public function testADomainOfTheStackGoesToTheApp(): void
    {
        $this->template();
        $this->install();
        $services = $this->services();
        $domain = new \App\Entity\Domain($services['wwwa']->getEnvironment(), 'wwwa-stack.example.test', $services['wwwa'], true);
        $this->em->persist($domain);
        $this->em->flush();
        self::getContainer()->get(\App\Domain\DomainRouter::class)->sync($domain);
        $route = $this->nexusd->routes['wwwa-stack.example.test'] ?? null;
        self::assertNotNull($route);
        self::assertSame([$services['wwwa-app']->getWorkload(), 3000], [$route['service'], $route['port']]);
    }

    public function testAFailedInstallScriptRemovesTheAppToo(): void
    {
        $this->template(install: "echo boom >&2\nexit 1\n");
        $job = $this->install();
        self::assertSame('failed', $job['status'], json_encode($job));
        self::assertSame([], $this->services());
        self::assertSame([], $this->nexusd->services[$this->environment->cellId()] ?? []);
    }

    public function testAFailedHealthcheckAfterTheStartRollsEverythingBack(): void
    {
        $this->template(health: "exit 1\n");
        $job = $this->install();
        self::assertSame('failed', $job['status'], json_encode($job));
        self::assertSame('store.script_failed', $job['error']['code'] ?? null);
        self::assertSame([], $this->services());
    }

    public function testTheAppDoesNotStartWhenItsOwnHealthCheckFails(): void
    {
        $this->template();
        $this->nexusd->deploy = [['outcome' => 'rolled_back', 'verified' => false, 'restarts' => 0]];
        $job = $this->install();
        self::assertSame('failed', $job['status'], json_encode($job));
        self::assertSame([], $this->services());
        self::assertSame(['install'], array_column($this->nexusd->hosting->scriptRuns, 'phase'), 'the template health check never runs against an app that did not start');
    }

    public function testDeletingTheCarrierDeletesTheApp(): void
    {
        $this->template();
        $this->install();
        $id = $this->services()['wwwa']->getId();
        $plan = $this->api('DELETE', '/services/'.$id, $this->owner, ['confirm' => false]);
        self::assertSame(['plan.backup_before', 'plan.delete_service', 'plan.delete_service'], array_column($plan['steps'], 'key'), json_encode($plan));
        $this->api('DELETE', '/services/'.$id, $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame([], $this->services());
        self::assertSame([], $this->em->getRepository(\App\Entity\Domain::class)->findBy(['environment' => $this->em->getReference(Environment::class, $this->environment->getId())]), 'the automatic address goes with the app');
    }

    public function testTheTestRunPreparesWithTheNetworkOpenedForTheSourcesAndSkipsTheAppHealthcheck(): void
    {
        $item = $this->template();
        $job = $this->api('POST', "/system/store/items/{$item['id']}/versions/1.0.0/test-run", $this->operator, ['environmentId' => $this->environment->getId(), 'inputs' => ['GITHUB_TOKEN' => 'github_pat_TOPSECRET']]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        $phases = array_column($this->nexusd->hosting->scriptRuns, 'phase');
        self::assertSame(['install'], $phases);
        self::assertSame(['fonts-liberation', 'libgbm1', 'libnss3'], $this->nexusd->hosting->scriptRuns[0]['prepare']['systemPackages']);
        self::assertSame('succeeded', $this->em->getRepository(Job::class)->find($job['id'])?->getStatus());
    }

    public function testTheWwwanalyzerFixtureImportsPublishesAndInstallsAsAnAppStack(): void
    {
        $bundle = json_decode((string) file_get_contents(__DIR__.'/../../fixtures/store/wwwanalyzer.opennexus-store.json'), true, 512, JSON_THROW_ON_ERROR);
        // the template asks for 2 GB: an environment of the small default plan is refused, a roomy one is fine
        $this->environment = $this->environment($this->customer('Roomy', $this->owner), 'roomy', $this->plan('Big', limits: ['memoryMB' => 4096, 'diskGB' => 20, 'maxServices' => 4]));
        $created = $this->api('POST', '/system/store/items/import', $this->operator, $bundle);
        self::assertSame(201, $this->statusCode(), json_encode($created));
        self::assertSame('draft', $created['status']);
        foreach ($created['head']['findings'] ?? [] as $finding) {
            self::assertNotSame('error', $finding['severity']);
        }
        $head = $created['head'];
        self::assertSame(['install', 'update', 'uninstall', 'healthcheck'], array_keys(array_filter($head['scripts'])));
        self::assertSame(1800, $head['timeoutSeconds']);
        self::assertSame(['memoryMB' => 2048, 'diskGB' => 5, 'cpu' => 2], $head['resources']);
        self::assertSame(['sh /srv/project/app/opennexus/start.sh', '22', ['website' => null]], [$head['stack']['app']['startCommand'], $head['stack']['app']['node'], ['website' => $head['stack']['website']]]);
        self::assertSame(StackSpec::SYSTEM_PACKAGES, $head['stack']['systemPackages']);
        self::assertSame(['REPO_URL', 'REPO_REF', 'GITHUB_TOKEN', 'WWWA_ADMIN_PASSWORD', 'ANTHROPIC_API_KEY', 'ANTHROPIC_MODEL', 'PAGESPEED_API_KEY', 'CRAWL_MAX_PAGES', 'SMTP_HOST', 'SMTP_PORT', 'SMTP_USER', 'SMTP_PASS', 'SMTP_FROM'], array_column($head['inputs'], 'key'));
        $byKey = array_column($head['inputs'], null, 'key');
        self::assertSame('claude-sonnet-5-5', $byKey['ANTHROPIC_MODEL']['default']);
        self::assertTrue($byKey['REPO_URL']['hidden'] && $byKey['REPO_REF']['hidden']);
        foreach (['GITHUB_TOKEN', 'WWWA_ADMIN_PASSWORD', 'ANTHROPIC_API_KEY', 'PAGESPEED_API_KEY', 'SMTP_PASS'] as $secret) {
            self::assertSame('password', $byKey[$secret]['type'], $secret);
        }
        // the script of the repository ends up byte for byte in the item
        foreach (['install', 'update', 'uninstall', 'healthcheck'] as $phase) {
            self::assertSame($bundle['item']['scripts'][$phase], $head['scripts'][$phase]);
        }

        $this->api('POST', "/system/store/items/{$created['id']}/publish", $this->operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        $job = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, [
            'name' => 'analyzer', 'kind' => 'catalog', 'confirm' => true,
            'catalog' => ['catalogId' => 'local.wwwanalyzer', 'inputs' => ['GITHUB_TOKEN' => 'github_pat_TOPSECRET', 'WWWA_ADMIN_PASSWORD' => 'first-admin-pw']],
        ]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $services = $this->services();
        self::assertEqualsCanonicalizing(['analyzer', 'analyzer-app'], array_keys($services));
        $env = $this->nexusd->hosting->scriptEnvs[0];
        self::assertSame(['github_pat_TOPSECRET', 'first-admin-pw', 'https://github.com/PROXCLOUT/WWWAnalyzer', 'main', 'claude-sonnet-5-5', '20'], [$env['GITHUB_TOKEN'], $env['WWWA_ADMIN_PASSWORD'], $env['REPO_URL'], $env['REPO_REF'], $env['ANTHROPIC_MODEL'], $env['CRAWL_MAX_PAGES']]);
        $deployed = $this->nexusd->services[$this->environment->cellId()][$services['analyzer-app']->getWorkload()]['args'];
        self::assertSame(['sh', '/srv/project/app/opennexus/start.sh'], $deployed['node']['startCommand']);
        self::assertSame('/api/health', $deployed['healthCheck']['path']);
        foreach ($this->nexusd->hosting->scriptEnvs as $env) {
            self::assertSame('8888', $env['PORT'] ?? null); // install and healthcheck see the port the app is started with
        }
    }
}
