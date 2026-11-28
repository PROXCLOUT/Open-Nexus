<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\AuditEvent;
use App\Entity\Environment;
use App\Entity\EnvironmentVar;
use App\Entity\User;
use App\Security\Role;
use App\Service\EnvStore;
use App\Tests\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Variables shared by all services of an environment: precedence, plan and restart, secrets never leave, authorization. */
final class EnvironmentEnvTest extends ApiTestCase
{
    private const SECRET = 'S3cret-Wert-nie-zeigen';

    private User $owner;
    private Environment $environment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('owner@example.test');
        $this->environment = $this->environment($this->customer('Demo', $this->owner), 'demo', $this->plan('P', limits: ['maxServices' => 5, 'maxDatabases' => 2]));
    }

    private function path(string $suffix = ''): string
    {
        return "/environments/{$this->environment->getId()}/variables".$suffix;
    }

    /** @return array<string, mixed> */
    private function site(string $name): array
    {
        $job = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => $name, 'kind' => 'website', 'website' => ['runtime' => 'static']]);
        self::assertSame('succeeded', $job['status'], json_encode($job));

        return $this->api('GET', '/services/'.$job['resource']['id'], $this->owner);
    }

    /** @return array<string, string> */
    private function effective(string $serviceId): array
    {
        $items = $this->api('GET', "/services/{$serviceId}/env/effective", $this->owner)['items'];

        $sources = array_column($items, 'source', 'key');
        ksort($sources);

        return $sources;
    }

    public function testPlanChangesNothingAndNamesTheServicesThatRestart(): void
    {
        $a = $this->site('web-a');
        $b = $this->site('web-b');
        $this->api('PATCH', "/services/{$b['id']}/env", $this->owner, ['set' => [['key' => 'APP_MODE', 'value' => 'own']]]);

        $plan = $this->api('PATCH', $this->path(), $this->owner, ['set' => [['key' => 'APP_MODE', 'value' => 'shared'], ['key' => 'LOG_LEVEL', 'value' => 'info']]]);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame('environment.env_apply', $plan['action']);
        self::assertSame(['APP_MODE', 'LOG_LEVEL'], $plan['changed']);
        self::assertContains('plan.environment_env_restart', array_column($plan['steps'], 'key'));
        // web-b overrides APP_MODE but not LOG_LEVEL: it is still affected
        self::assertEqualsCanonicalizing(['web-a', 'web-b'], array_column($plan['services'], 'name'));
        self::assertSame([], $this->api('GET', $this->path(), $this->owner)['items'], 'the plan changes nothing');
        self::assertSame([], $this->nexusd->callsOf('workload.restart'));

        // a change of only the overridden key does not touch web-b
        $plan = $this->api('PATCH', $this->path(), $this->owner, ['set' => [['key' => 'APP_MODE', 'value' => 'shared']]]);
        self::assertSame(['web-a'], array_column($plan['services'], 'name'));
        self::assertNotEmpty($a['id']);
    }

    public function testConfirmSavesAndRestartsTheAffectedServicesWithTheNewEnvironment(): void
    {
        $a = $this->site('web-a');
        $b = $this->site('web-b');
        $this->api('PATCH', "/services/{$b['id']}/env", $this->owner, ['set' => [['key' => 'APP_MODE', 'value' => 'own']]]);
        $deploys = count($this->nexusd->callsOf('workload.deploy'));

        $job = $this->api('PATCH', $this->path(), $this->owner, ['confirm' => true, 'set' => [['key' => 'APP_MODE', 'value' => 'shared'], ['key' => 'API_TOKEN', 'value' => self::SECRET, 'secret' => true]]]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame('environment.env_apply', $job['type']);
        self::assertCount($deploys, $this->nexusd->callsOf('workload.deploy'), 'a restart, no new deployment');

        $restarts = $this->nexusd->callsOf('workload.restart');
        self::assertCount(2, $restarts);
        $envs = array_map(static fn (array $c) => (array) $c['env'], $restarts);
        self::assertContains('shared', array_column($envs, 'APP_MODE'), 'web-a gets the shared value');
        self::assertContains('own', array_column($envs, 'APP_MODE'), 'web-b keeps its own value');
        foreach ($envs as $env) {
            self::assertSame(self::SECRET, $env['API_TOKEN'], 'the secret reaches nexusd decrypted');
        }

        self::assertSame(['API_TOKEN' => 'environment', 'APP_MODE' => 'environment'], $this->effective($a['id']));
        self::assertSame(['API_TOKEN' => 'environment', 'APP_MODE' => 'service'], $this->effective($b['id']));
        $rows = array_column($this->api('GET', "/services/{$b['id']}/env/effective", $this->owner)['items'], null, 'key');
        self::assertTrue($rows['APP_MODE']['overrides']);
        self::assertFalse($rows['API_TOKEN']['overrides']);

        // the same values again: nothing to do
        $this->api('PATCH', $this->path(), $this->owner, ['set' => [['key' => 'APP_MODE', 'value' => 'shared']]]);
        $this->assertProblem(409, 'env.no_change');
    }

    public function testSecretsAreEncryptedAtRestAndNeverReturnedOrAudited(): void
    {
        $this->site('web-a');
        $job = $this->api('PATCH', $this->path(), $this->owner, ['confirm' => true, 'set' => [['key' => 'API_TOKEN', 'value' => self::SECRET, 'secret' => true], ['key' => 'PLAIN', 'value' => 'visible']]]);
        self::assertSame('succeeded', $job['status']);

        $list = $this->api('GET', $this->path(), $this->owner);
        $rows = array_column($list['items'], null, 'key');
        self::assertNull($rows['API_TOKEN']['value']);
        self::assertTrue($rows['API_TOKEN']['secret']);
        self::assertSame('visible', $rows['PLAIN']['value']);
        self::assertStringNotContainsString(self::SECRET, json_encode($list));
        self::assertStringNotContainsString(self::SECRET, json_encode($job));
        $plan = $this->api('PATCH', $this->path(), $this->owner, ['set' => [['key' => 'API_TOKEN', 'value' => self::SECRET.'2', 'secret' => true]]]);
        self::assertStringNotContainsString(self::SECRET, json_encode($plan));

        $this->em->clear();
        $stored = $this->em->getRepository(EnvironmentVar::class)->findOneBy(['name' => 'API_TOKEN']);
        self::assertNotSame(self::SECRET, $stored->getValue());
        self::assertStringNotContainsString(self::SECRET, $stored->getValue());
        foreach ($this->em->getRepository(AuditEvent::class)->findAll() as $event) {
            self::assertStringNotContainsString(self::SECRET, json_encode($event->toArray()));
        }

        // a secret can be replaced and removed; unset takes it away from the services
        $this->api('PATCH', $this->path(), $this->owner, ['confirm' => true, 'unset' => ['API_TOKEN']]);
        self::assertSame(['PLAIN'], array_column($this->api('GET', $this->path(), $this->owner)['items'], 'key'));
    }

    /** @return array<string, array{string}> */
    public static function badKeys(): array
    {
        return ['lowercase' => ['api_token'], 'leading digit' => ['1ABC'], 'leading underscore' => ['_ABC'], 'dash' => ['A-B'], 'database url' => ['DATABASE_URL'], 'db prefix' => ['DB_HOST'], 'path' => ['PATH'], 'nexus prefix' => ['NEXUS_X'], 'ld' => ['LD_PRELOAD'], 'empty' => [''], 'too long' => [str_repeat('A', 129)]];
    }

    #[DataProvider('badKeys')]
    public function testInvalidAndReservedNamesAreRefused(string $key): void
    {
        $this->site('web-a');
        $this->api('PATCH', $this->path(), $this->owner, ['confirm' => true, 'set' => [['key' => $key, 'value' => 'x']]]);
        self::assertSame(422, $this->statusCode(), $key);
        self::assertSame([], $this->api('GET', $this->path(), $this->owner)['items']);
    }

    public function testDuplicatesAndContradictionsAreRefused(): void
    {
        $this->api('PATCH', $this->path(), $this->owner, ['set' => [['key' => 'A', 'value' => '1'], ['key' => 'A', 'value' => '2']]]);
        self::assertSame(422, $this->statusCode());
        $this->api('PATCH', $this->path(), $this->owner, ['set' => [['key' => 'A', 'value' => '1']], 'unset' => ['A']]);
        self::assertSame(422, $this->statusCode());
        $this->api('PATCH', $this->path(), $this->owner, []);
        self::assertSame(422, $this->statusCode());
        $this->api('PATCH', $this->path(), $this->owner, ['bogus' => 1, 'set' => [['key' => 'A', 'value' => '1']]]);
        self::assertSame(422, $this->statusCode());
    }

    public function testSystemVariablesWinAndAreListedAsSystem(): void
    {
        $web = $this->site('web-a');
        $db = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'main-db', 'kind' => 'database', 'database' => ['engine' => 'postgres', 'version' => '16']]);
        self::assertSame('succeeded', $db['status']);
        $this->api('PATCH', $this->path(), $this->owner, ['confirm' => true, 'set' => [['key' => 'APP_MODE', 'value' => 'x']]]);

        $sources = $this->effective($web['id']);
        self::assertSame('environment', $sources['APP_MODE']);
        self::assertSame('system', $sources['DB_MAIN_DB_HOST']);
        self::assertSame('system', $sources['DB_MAIN_DB_PASSWORD']);
        $rows = array_column($this->api('GET', "/services/{$web['id']}/env/effective", $this->owner)['items'], null, 'key');
        self::assertNull($rows['DB_MAIN_DB_PASSWORD']['value'], 'a secret of the system is not shown either');
        // databases do not receive shared variables
        self::assertArrayNotHasKey('APP_MODE', $this->effective($db['resource']['id']));
    }

    public function testStoppedServicesAreNotRestartedButTakeTheValuesAlong(): void
    {
        $a = $this->site('web-a');
        $this->api('POST', "/services/{$a['id']}/stop", $this->owner);
        $plan = $this->api('PATCH', $this->path(), $this->owner, ['set' => [['key' => 'A', 'value' => '1']]]);
        self::assertSame([['id' => $a['id'], 'name' => 'web-a', 'status' => 'stopped', 'restart' => false]], $plan['services']);
        self::assertContains('plan.environment_env_apply', array_column($plan['steps'], 'key'));
        $this->api('PATCH', $this->path(), $this->owner, ['confirm' => true, 'set' => [['key' => 'A', 'value' => '1']]]);
        self::assertSame([], $this->nexusd->callsOf('workload.restart'));
        $this->api('POST', "/services/{$a['id']}/start", $this->owner);
        self::assertSame('environment', $this->effective($a['id'])['A']);
    }

    public function testAuthorization(): void
    {
        $service = $this->site('web-a');
        $reader = $this->user('reader@example.test');
        $this->member($reader, $this->environment->getSubscription(), Role::Readonly);
        $stranger = $this->user('stranger@example.test');
        $this->customer('Other', $stranger);

        foreach ([['GET', $this->path(), []], ['PATCH', $this->path(), ['confirm' => true, 'set' => [['key' => 'A', 'value' => '1']]]], ['GET', "/services/{$service['id']}/env/effective", []]] as [$method, $path, $body]) {
            $this->api($method, $path, $stranger, $body);
            self::assertSame(404, $this->statusCode(), "stranger {$method} {$path}");
            $this->api($method, $path, $reader, $body);
            self::assertSame(403, $this->statusCode(), "reader without the capability {$method} {$path}");
        }
        self::assertSame([], $this->nexusd->callsOf('workload.restart'));
        self::assertSame([], $this->api('GET', $this->path(), $this->owner)['items']);
    }

    public function testReservedReasonsAndPatterns(): void
    {
        self::assertNull(EnvStore::reservedReason('APP_MODE'));
        self::assertSame('reserved', EnvStore::reservedReason('DATABASE_URL'));
        self::assertSame('reserved_prefix', EnvStore::reservedReason('DB_PASSWORD'));
        self::assertSame(1, preg_match(EnvStore::ENVIRONMENT_KEY_PATTERN, 'A1_B'));
        self::assertSame(0, preg_match(EnvStore::ENVIRONMENT_KEY_PATTERN, '_A'));
    }
}
