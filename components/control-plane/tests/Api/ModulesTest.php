<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Job;
use App\Entity\SystemSetting;
use App\Job\RunJob;
use App\Job\RunJobHandler;
use App\Module\Modules;
use App\Nexusd\NexusdException;
use App\Tests\ApiTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** Module switches (HP-10): one server-side mechanism, enforced as 404 on the routes, in jobs, tick commands and nexusd operations; audited. */
require_once dirname(__DIR__, 2).'/migrations/Version20270101000100.php';

final class ModulesTest extends ApiTestCase
{
    private ?\App\Entity\User $operator = null;

    private function operator(): \App\Entity\User
    {
        return $this->operator ??= $this->user('ops@example.test', operator: true);
    }

    private function off(string $module): void
    {
        $operator = $this->operator();
        $this->api('PUT', '/system/modules/'.$module, $operator, ['enabled' => false]);
        self::assertSame(200, $this->statusCode());
    }

    public function testTheDefaultsOfANewInstallationAreTheOperatorDecision(): void
    {
        self::assertSame(
            ['mail' => true, 'containers' => true, 'monitoring' => true, 'ai' => true, 'integrations' => true, 'billing' => false, 'wordpress' => false, 'dns' => false, 'stacks' => false],
            Modules::DEFAULTS,
        );
        // without `nexus.modules.all_on` (production) a module without an entry has its default
        $settings = static::getContainer()->get(\App\System\Settings::class);
        $production = new Modules($settings, false);
        self::assertSame(Modules::DEFAULTS, $production->states());
        $production->set('billing', true);
        self::assertTrue($production->enabled('billing'));
        self::assertFalse($production->enabled('dns'));
    }

    public function testOperatorsListAndSwitchAndEveryChangeIsAudited(): void
    {
        $operator = $this->operator();
        $owner = $this->user('owner@example.test');
        $this->customer('Demo', $owner);

        $list = $this->api('GET', '/system/modules', $operator);
        self::assertSame(array_keys(Modules::DEFAULTS), array_column($list['items'], 'id'));
        $this->api('GET', '/system/modules', $owner);
        self::assertSame(403, $this->statusCode(), 'operator only');
        $this->api('PUT', '/system/modules/billing', $owner, ['enabled' => false]);
        self::assertSame(403, $this->statusCode());

        $m = $this->api('PUT', '/system/modules/wordpress', $operator, ['enabled' => false]);
        self::assertSame(['wordpress', false, false], [$m['id'], $m['enabled'], $m['default']]);
        $this->api('PUT', '/system/modules/wordpress', $operator, ['enabled' => false]); // no change: no second event
        $this->api('PUT', '/system/modules/wordpress', $operator, ['enabled' => true]);
        $c = $this->em->getConnection();
        self::assertSame(1, (int) $c->fetchOne("SELECT COUNT(*) FROM audit_events WHERE action = 'module.disabled'"));
        self::assertSame(1, (int) $c->fetchOne("SELECT COUNT(*) FROM audit_events WHERE action = 'module.enabled'"));

        $this->api('PUT', '/system/modules/nope', $operator, ['enabled' => true]);
        $this->assertProblem(404, 'module.not_found');
        $this->api('PUT', '/system/modules/mail', $operator, ['enabled' => 'yes']);
        self::assertSame(422, $this->statusCode());
        $this->autoReauth = false;
        $this->api('PUT', '/system/modules/mail', $operator, ['enabled' => false]);
        $this->assertProblem(403, 'auth.reauth_required', 'switching needs a fresh confirmation');
    }

    public function testMeCarriesTheModulesForThePanel(): void
    {
        $operator = $this->operator();
        $this->off('billing');
        $me = $this->api('GET', '/me', $operator);
        self::assertFalse($me['modules']['billing']);
        self::assertTrue($me['modules']['mail']);
        self::assertFalse($me['billingEnabled']);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function routes(): iterable
    {
        yield 'billing' => ['billing', 'GET', '/billing/overview'];
        yield 'mail' => ['mail', 'GET', '/mail/domains'];
        yield 'dns' => ['dns', 'GET', '/dns/zones'];
        yield 'monitoring' => ['monitoring', 'GET', '/monitors'];
        yield 'integrations' => ['integrations', 'GET', '/automations'];
        yield 'ai' => ['ai', 'GET', '/ai/usage'];
        yield 'wordpress' => ['wordpress', 'GET', '/environments/abc/wordpress'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routes')]
    public function testTheRoutesOfADisabledModuleAnswer404WithTheModule(string $module, string $method, string $path): void
    {
        $operator = $this->operator();
        $this->api($method, $path, $operator);
        self::assertNotSame('module.disabled', json_decode($this->client->getResponse()->getContent(), true)['code'] ?? null, 'on: the module answers');
        $this->off($module);
        $this->api($method, $path, $operator);
        $this->assertProblem(404, 'module.disabled');
        self::assertSame($module, json_decode($this->client->getResponse()->getContent(), true)['params']['module']);
    }

    public function testAPublicRouteOfADisabledModuleIsJustAbsent(): void
    {
        $this->off('billing');
        $this->rawApi('POST', '/billing/webhooks/stripe', ['id' => 'evt_1']);
        $this->assertProblem(404, 'module.disabled');
    }

    public function testSwitchingAModuleOnAgainFindsItAsItWas(): void
    {
        $operator = $this->operator();
        $this->off('monitoring');
        $this->api('GET', '/monitors', $operator);
        self::assertSame(404, $this->statusCode());
        $this->api('PUT', '/system/modules/monitoring', $operator, ['enabled' => true]);
        $this->api('GET', '/monitors', $operator);
        self::assertSame(200, $this->statusCode());
    }

    public function testAQueuedJobOfADisabledModuleFailsInsteadOfRunning(): void
    {
        $this->off('wordpress');
        $job = new Job('wordpress.scan', null, null, [], 'system', null, 'x');
        $this->em->persist($job);
        $this->em->flush();
        (static::getContainer()->get(RunJobHandler::class))(new RunJob($job->getId()));
        $this->em->refresh($job);
        self::assertSame('failed', $job->toArray()['status']);
        self::assertSame('module.disabled', $job->toArray()['error']['code'] ?? null);
    }

    public function testTickCommandsDoNothingWhileTheirModuleIsOff(): void
    {
        $this->off('billing');
        $this->off('integrations');
        $application = new Application($this->client->getKernel());
        foreach (['nexus:billing:run', 'nexus:integrations:tick', 'nexus:automations:tick'] as $name) {
            $tester = new CommandTester($application->find($name));
            self::assertSame(0, $tester->execute([]));
            self::assertStringContainsString('switched off', $tester->getDisplay(), $name);
        }
    }

    public function testNexusdOperationsThatBelongToOneModuleAreRefused(): void
    {
        $this->off('wordpress');
        $modules = static::getContainer()->get(Modules::class);
        $dir = sys_get_temp_dir().'/nexus-modules-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $http = new \Symfony\Component\HttpClient\MockHttpClient(static fn () => new \Symfony\Component\HttpClient\Response\MockResponse('{}'), 'http://localhost');
        $client = new \App\Nexusd\NexusdClient($http, new \App\Nexusd\Signer($dir.'/key.pem', $dir), new \App\Nexusd\Actor($this->createStub(\Symfony\Bundle\SecurityBundle\Security::class), new \Symfony\Component\HttpFoundation\RequestStack()), null, null, fn (string $op) => $modules->guardOp($op));
        try {
            $client->call('wp.scan', []);
            self::fail('refused before anything is sent');
        } catch (\App\Api\ProblemException $e) {
            self::assertSame([404, 'module.disabled'], [$e->status, $e->errorCode]);
        } catch (NexusdException) {
            self::fail('the guard comes first');
        }
    }

    public function testNoNewContainerServiceWhileContainersAreOff(): void
    {
        $owner = $this->user('owner@example.test');
        $customer = $this->customer('Demo', $owner);
        $environment = $this->production($this->project($this->subscription($customer, 'Abo'), 'shop'));
        $this->off('containers');
        $body = ['name' => 'api', 'kind' => 'app', 'app' => ['runtime' => 'container', 'source' => ['type' => 'git', 'url' => 'https://example.org/a.git'], 'port' => 8080]];
        $this->api('POST', '/environments/'.$environment->getId().'/services', $owner, $body);
        $this->assertProblem(404, 'module.disabled');
    }

    public function testTheMigrationKeepsADefaultOffModuleThatHoldsDataAndLeavesTheRestOff(): void
    {
        $c = $this->em->getConnection();
        $run = function () use ($c): array {
            $c->executeStatement("DELETE FROM system_settings WHERE name = 'modules'");
            $migration = new \DoctrineMigrations\Version20270101000100($c, new \Psr\Log\NullLogger());
            $migration->postUp(new \Doctrine\DBAL\Schema\Schema());
            $raw = $c->fetchOne("SELECT value FROM system_settings WHERE name = 'modules'");

            return $raw === false ? [] : json_decode($raw, true);
        };
        self::assertSame([], $run(), 'a new installation: nothing stored, the defaults apply');

        $this->em->persist(new SystemSetting('billing.connector', json_encode(['enabled' => true])));
        $this->em->flush();
        self::assertSame(['billing' => true], $run(), 'a billing connector that is on stays on');

        $c->executeStatement("UPDATE system_settings SET value = '{\"enabled\":false}' WHERE name = 'billing.connector'");
        self::assertSame([], $run(), 'unused billing stays off');

        $c->executeStatement("INSERT INTO system_settings (name, value) VALUES ('modules', '{\"dns\":false}')");
        $migration = new \DoctrineMigrations\Version20270101000100($c, new \Psr\Log\NullLogger());
        $migration->postUp(new \Doctrine\DBAL\Schema\Schema());
        self::assertSame('{"dns":false}', $c->fetchOne("SELECT value FROM system_settings WHERE name = 'modules'"), 'a stored decision is never overwritten');
    }
}
