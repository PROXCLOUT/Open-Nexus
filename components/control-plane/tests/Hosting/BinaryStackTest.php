<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Domain\TemporaryAddresses;
use App\Entity\Domain;
use App\Entity\Job;
use App\Entity\Service;
use App\Entity\ServicePort;
use App\Store\ScriptChecker;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A store template of source `binary` with a `stack` of only a website (Lodestone: the core program plus its web dashboard, built from source in
 * the website cell): one plan, one confirmation; the install script runs in the website cell after the website exists and before the program is
 * deployed; a failing script rolls everything back; the address of the template service stays the program, the website has its own address.
 */
final class BinaryStackTest extends HostingTestCase
{
    private const DIR = __DIR__.'/../../../../docs/superpowers/specs/store-scripts/lodestone';
    private const COMMIT = 'c9ebd069341d57748540ae0b0104de1c752f96f6';

    protected function setUp(): void
    {
        parent::setUp();
        $environment = $this->managed($this->environment);
        $environment->update($environment->getName(), $environment->getExpiresAt(), ['cpu' => 2, 'memoryMB' => 4096, 'diskGB' => 20]);
        $subscription = $this->managed($this->subscription);
        $subscription->setLimitOverrides(['maxPublicPorts' => 2, 'maxServices' => 5] + $subscription->getLimitOverrides());
        $this->em->flush();
    }

    private function importSeed(): void
    {
        $tester = new CommandTester((new \Symfony\Bundle\FrameworkBundle\Console\Application($this->client->getKernel()))->find('nexus:store:import'));
        self::assertSame(0, $tester->execute(['dir' => self::DIR, 'id' => 'local.lodestone', '--create' => true]), $tester->getDisplay());
        $this->api('PATCH', '/system/store/items/local.lodestone', $this->operator, ['visibility' => ['mode' => 'all', 'planIds' => []]]);
        $published = $this->api('POST', '/system/store/items/local.lodestone/publish', $this->operator, ['confirm' => true]);
        self::assertSame('succeeded', $published['status'] ?? null, json_encode($published));
    }

    /** @return array<string, mixed> */
    private function install(bool $confirm = true, string $id = 'local.lodestone'): array
    {
        return $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'lodestone', 'kind' => 'catalog', 'confirm' => $confirm, 'catalog' => ['catalogId' => $id, 'inputs' => []]]);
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

    /** @return array<string, mixed> the body of a store entry like the seed, but with its own install script (to make it fail) */
    private function variant(string $install): array
    {
        $seed = json_decode((string) file_get_contents(self::DIR.'/store-item.json'), true, 32, JSON_THROW_ON_ERROR);

        return ['slug' => 'lodestone-x', 'visibility' => ['mode' => 'all', 'planIds' => []], 'scripts' => ['install' => $install, 'healthcheck' => "true\n"]] + $seed;
    }

    public function testTheSeedImportsWithItsStackAndScripts(): void
    {
        $tester = new CommandTester((new \Symfony\Bundle\FrameworkBundle\Console\Application($this->client->getKernel()))->find('nexus:store:import'));
        self::assertSame(0, $tester->execute(['dir' => self::DIR, 'id' => 'local.lodestone', '--create' => true]), $tester->getDisplay());
        self::assertSame(0, $tester->execute(['dir' => self::DIR, 'id' => 'local.lodestone', '--create' => true]), 'a second import updates the draft');
        $item = $this->api('GET', '/system/store/items/local.lodestone', $this->operator);
        $head = $item['head'];
        self::assertSame('binary', $head['source']['type']);
        self::assertSame(['documentRoot' => '.', 'node' => '22'], array_intersect_key($head['stack']['website'], ['documentRoot' => 1, 'node' => 1]));
        self::assertSame([], $head['stack']['requires'], 'no database');
        self::assertSame(['install', 'update', 'healthcheck'], array_keys(array_filter($head['scripts'])));
        foreach (['github.com:443', 'codeload.github.com:443', 'registry.npmjs.org:443'] as $host) {
            self::assertContains($host, $head['egress']);
        }
    }

    public function testThePlanListsWebsiteScriptAndProgramInOneConfirmation(): void
    {
        $this->importSeed();
        $plan = $this->install(false);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame(['plan.stack_website_create', 'plan.stack_address', 'plan.stack_script', 'plan.stack_binary', 'plan.stack_program_address', 'plan.stack_rollback'], array_column($plan['steps'], 'key'));
        self::assertSame(['name' => 'lodestone-web', 'documentRoot' => '.', 'php' => '8.4', 'extensions' => ''], $plan['steps'][0]['params']);
        self::assertSame([], $this->services(), 'the plan creates nothing');
    }

    public function testInstallBuildsTheDashboardInTheWebsiteCellThenDeploysTheProgramAndRequestsItsPort(): void
    {
        $this->importSeed();
        $job = $this->install();
        self::assertSame([202, 'stack.install', 'succeeded'], [$this->statusCode(), $job['type'], $job['status']], json_encode($job));

        $services = $this->services();
        self::assertEqualsCanonicalizing(['lodestone', 'lodestone-web'], array_keys($services), 'no database service');
        self::assertSame(['online', 'online'], [$services['lodestone']->getStatus(), $services['lodestone-web']->getStatus()]);
        self::assertSame($services['lodestone']->getId(), $services['lodestone-web']->getStackParentId());
        self::assertSame($services['lodestone-web']->getId(), $services['lodestone']->getSpec()['stack']['websiteId']);
        self::assertSame('22', $services['lodestone-web']->getSpec()['nodeTools'], 'Node.js for the build');
        self::assertArrayHasKey('binary', $services['lodestone']->getSpec(), 'the template service itself is the binary workload');

        // order of the chain: child job of the website (deploy), then child job of the template service (install script, healthcheck, then the program)
        $stepsOf = function (string $name) use ($job): array {
            $child = $this->em->getRepository(Job::class)->findOneBy(['parentJobId' => $job['id'], 'target' => $this->em->getRepository(Service::class)->findOneBy(['name' => $name])->getEnvironment()->cellId().'/'.$this->em->getRepository(Service::class)->findOneBy(['name' => $name])->getWorkload()]);
            $log = $this->api('GET', '/jobs/'.$child->getId().'/log', $this->owner);

            return array_values(array_filter(array_column($log['entries'], 'step'), static fn (string $step) => in_array($step, ['deploy', 'script_install', 'script_healthcheck'], true)));
        };
        self::assertSame(['deploy'], $stepsOf('lodestone-web'));
        self::assertSame(['script_install', 'script_healthcheck', 'deploy'], $stepsOf('lodestone'));
        self::assertSame(['install', 'healthcheck'], array_column($this->nexusd->hosting->scriptRuns, 'phase'));
        $deploys = $this->nexusd->callsOf('workload.deploy');
        self::assertSame('22', $deploys[0]['php']['node']);
        self::assertSame(['binary', 16662], [$deploys[1]['runtime'], $deploys[1]['port']]);
        $ports = $this->em->getRepository(ServicePort::class)->findAll();
        self::assertSame([['Minecraft', 'tcp', 25565]], array_map(static fn (ServicePort $p) => [$p->getName(), $p->getProtocol(), $p->getTargetPort()], $ports));
    }

    public function testARedeployOfTheProgramDoesNotRebuildTheDashboard(): void
    {
        $this->importSeed();
        $this->install();
        $before = count($this->nexusd->hosting->scriptRuns);
        $id = $this->services()['lodestone']->getId();
        $deploys = count($this->nexusd->callsOf('workload.deploy'));
        $redeploy = $this->api('POST', "/services/{$id}/deployments", $this->owner, []);
        self::assertSame([202, 'succeeded'], [$this->statusCode(), $redeploy['status'] ?? null], json_encode($redeploy));
        self::assertSame($deploys + 1, count($this->nexusd->callsOf('workload.deploy')), 'the program was deployed again');
        self::assertSame($before, count($this->nexusd->hosting->scriptRuns), 'the script runs only with the first deployment');
    }

    public function testAFailingScriptRollsBackTheWebsiteAndTheProgramIsNeverDeployed(): void
    {
        $item = $this->api('POST', '/system/store/items', $this->operator, $this->variant("echo broken >&2\nexit 1\n"));
        self::assertSame(201, $this->statusCode(), json_encode($item));
        $this->api('POST', "/system/store/items/{$item['id']}/publish", $this->operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());

        $job = $this->install(id: $item['id']);
        self::assertSame(['failed', 'store.script_failed'], [$job['status'], $job['error']['code'] ?? null], json_encode($job));
        self::assertSame([], $this->services(), 'website and template service are removed again');
        self::assertCount(1, $this->nexusd->callsOf('workload.deploy'), 'only the website was deployed, never the program');
        self::assertSame([], $this->em->getRepository(Domain::class)->findAll(), 'the automatic address of the website is gone');
        self::assertSame([], $this->em->getRepository(ServicePort::class)->findAll());
    }

    public function testTheCoreAndTheWebsiteEachGetTheirOwnAutomaticAddress(): void
    {
        $this->importSeed();
        $this->install();
        $services = $this->services();
        $core = $services['lodestone'];
        $web = $services['lodestone-web'];

        $coreAddresses = $this->em->getRepository(Domain::class)->findBy(['service' => $core]);
        self::assertCount(1, $coreAddresses, 'the core API got its own automatic address (found on the real host: it had none, so the dashboard could not reach it)');
        $route = $this->nexusd->routes[$coreAddresses[0]->getHostname()] ?? null;
        self::assertNotNull($route, 'the core address is routed after the install');
        self::assertSame([$core->getWorkload(), 16662], [$route['service'], $route['port']], 'the address of the template service is the core API, not the dashboard');

        $addresses = $this->em->getRepository(Domain::class)->findBy(['service' => $web]);
        self::assertCount(1, $addresses, 'the website got its automatic address');
        self::assertNotSame($coreAddresses[0]->getHostname(), $addresses[0]->getHostname());
        $dashboard = $this->nexusd->routes[$addresses[0]->getHostname()] ?? null;
        self::assertNotNull($dashboard);
        self::assertSame([$web->getWorkload(), 80], [$dashboard['service'], $dashboard['port']], 'the website address is the dashboard');
    }

    public function testReconcileGivesAnOlderCoreWithoutAddressItsAddress(): void
    {
        $this->importSeed();
        $this->install();
        $core = $this->services()['lodestone'];
        foreach ($this->em->getRepository(Domain::class)->findBy(['service' => $core]) as $domain) {
            $this->em->remove($domain); // as installed before the fix
        }
        $this->em->flush();

        $addresses = self::getContainer()->get(TemporaryAddresses::class);
        self::assertSame(1, $addresses->backfillStackPrograms());
        self::assertSame(0, $addresses->backfillStackPrograms(), 'idempotent');
        self::assertCount(1, $this->em->getRepository(Domain::class)->findBy(['service' => $core]));
        self::assertCount(1, $this->em->getRepository(Domain::class)->findBy(['service' => $this->services()['lodestone-web']]), 'the website keeps its single address');
    }

    public function testTheShapeIsValidatedForBinaryEntries(): void
    {
        $seed = $this->variant("true\n");
        $this->api('POST', '/system/store/items', $this->operator, ['slug' => 'lode-db'] + ['stack' => ['requires' => [['kind' => 'database', 'engine' => 'mariadb', 'as' => 'DATABASE_URL', 'format' => 'mysql://{user}:{password}@{host}/{db}']]] + $seed['stack']] + $seed);
        self::assertSame(422, $this->statusCode(), 'a program gets no database connection');
        $this->api('POST', '/system/store/items', $this->operator, ['slug' => 'lode-noweb', 'stack' => null] + $seed);
        self::assertSame(422, $this->statusCode(), 'scripts without a stack website would never run');
        $this->api('POST', '/system/store/items', $this->operator, ['slug' => 'lode-noinstall', 'scripts' => ['healthcheck' => "true\n"]] + $seed);
        self::assertSame(422, $this->statusCode(), 'a stack website needs the install script that fills it');
    }

    public function testTheDashboardScriptsPinTheCommitAndPassTheChecker(): void
    {
        $scripts = [];
        foreach (['install', 'update', 'healthcheck'] as $phase) {
            $file = self::DIR."/{$phase}.sh";
            $scripts[$phase] = (string) file_get_contents($file);
            self::assertLessThanOrEqual(65536, strlen($scripts[$phase]));
            $process = proc_open(['/bin/sh', '-n', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $err = stream_get_contents($pipes[2]);
            self::assertSame(0, proc_close($process), "sh -n {$phase}.sh: {$err}");
        }
        $seed = json_decode((string) file_get_contents(self::DIR.'/store-item.json'), true, 32, JSON_THROW_ON_ERROR);
        $findings = (new ScriptChecker())->check($scripts, $seed['egress']);
        self::assertSame([], $findings, 'no errors and no warnings: '.json_encode($findings));

        foreach (['install', 'update'] as $phase) {
            $text = $scripts[$phase];
            self::assertStringContainsString('LODESTONE_COMMIT="'.self::COMMIT.'"', $text);
            self::assertStringContainsString('LODESTONE_TAG="v0.5.1"', $text);
            self::assertStringContainsString('git -C "$SRC" rev-parse HEAD', $text);
            self::assertMatchesRegularExpression('/\[ "\$_head" = "\$LODESTONE_COMMIT" \] \|\| die "Abbruch/', $text, 'a different commit aborts');
            self::assertStringContainsString('--depth 1 --branch "$LODESTONE_TAG"', $text);
            self::assertStringContainsString('npm ci --legacy-peer-deps', $text);
            self::assertStringNotContainsString('--ignore-scripts', $text, 'postinstall (patch-package) must run');
            self::assertStringContainsString('--max-old-space-size', $text);
            self::assertStringContainsString('trap \'rm -rf "$SRC"', $text, 'build tree and caches are removed, also on failure');
            self::assertDoesNotMatchRegularExpression('/(^|\s)(nohup|disown|setsid)\b|&\s*$/m', $text, 'no background processes');
            self::assertStringNotContainsString('set -x', $text);
            self::assertStringContainsString('.opennexus-health', $text);
            self::assertStringContainsString('mv "$NEW" "$LIVE"', $text, 'published by one rename');
        }
        $common = static fn (string $s): string => substr($s, (int) strpos($s, '---COMMON-BEGIN---'), (int) strpos($s, '---COMMON-END---') - (int) strpos($s, '---COMMON-BEGIN---'));
        self::assertSame($common($scripts['install']), $common($scripts['update']), 'install.sh and update.sh share the same block');
        self::assertSame(substr($scripts['install'], (int) strpos($scripts['install'], 'set -eu')), substr($scripts['update'], (int) strpos($scripts['update'], 'set -eu')), 'update is the same flow');
        self::assertStringContainsString('index.html', $scripts['healthcheck']);
        foreach (['github.com:443', 'codeload.github.com:443', 'registry.npmjs.org:443'] as $host) {
            self::assertContains($host, $seed['egress']);
        }
    }
}
