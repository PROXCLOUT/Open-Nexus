<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Entity\AuditEvent;
use App\Entity\Service;
use App\Hosting\PortForwards;
use App\Plan\Access;

/**
 * ADR-0024: databases are reachable locally only; external access needs the operator's switch per subscription, then a customer
 * switch per database with a mandatory source allowlist. Switching the subscription off closes every port.
 */
final class DatabaseExternalAccessTest extends HostingTestCase
{
    private function database(string $engine = 'mariadb', string $name = 'main-db'): Service
    {
        $service = new Service($this->managed($this->environment), $name, 'database', ['engine' => $engine, 'version' => '1', 'databaseName' => 'main_db', 'connection' => ['host' => $name, 'port' => $engine === 'postgres' ? 5432 : 3306, 'database' => 'main_db', 'username' => 'main_db']]);
        $service->setStatus('online');
        $this->em->persist($service);
        $this->em->flush();
        $this->nexusd->services[$this->environment->cellId()][$service->getWorkload()] = ['kind' => 'database', 'state' => 'running', 'health' => 'healthy', 'revision' => null, 'restarts' => 0, 'env' => []];

        return $service;
    }

    private function path(Service $service): string
    {
        return "/services/{$service->getId()}/database/external-access";
    }

    private function allow(array $overrides = ['externalDatabase' => true]): void
    {
        $this->api('PUT', '/subscriptions/'.$this->subscription->getId().'/access-overrides', $this->operator, ['overrides' => $overrides]);
        self::assertSame(200, $this->statusCode());
    }

    /** @return list<string> roles of the published ports of the node */
    private function publishedRoles(): array
    {
        $forwards = static::getContainer()->get(PortForwards::class)->forwards($this->environment->getProject()->getNode());

        return array_values(array_unique(array_column($forwards, 'role')));
    }

    /** @return list<array<string, mixed>> */
    private function dbForwards(): array
    {
        return array_values(array_filter($this->nexusd->hosting->ports, static fn (array $f) => $f['role'] === 'db'));
    }

    public function testDefaultIsLocalOnlyAndNothingIsPublished(): void
    {
        $service = $this->database();
        $state = $this->api('GET', $this->path($service), $this->owner);
        self::assertSame([false, false, false, null, null], [$state['allowed'], $state['allowAnySource'], $state['enabled'], $state['host'], $state['port']]);
        self::assertSame(['ssh' => true, 'externalDatabase' => false, 'externalDatabaseAny' => false], array_intersect_key($this->subscription->effectiveAccess(), array_flip(['ssh', 'externalDatabase', 'externalDatabaseAny'])));
        self::assertNotContains('db', $this->publishedRoles());

        // the customer cannot switch it on without the operator
        $this->api('PUT', $this->path($service), $this->owner, ['enabled' => true, 'sources' => ['203.0.113.7'], 'confirm' => true]);
        self::assertSame(403, $this->statusCode());
        self::assertSame(0, $this->nexusd->count('database.access.set'));
        self::assertSame([], $this->dbForwards());

        // a customer must not change the switch (operator capability)
        $this->api('PUT', '/subscriptions/'.$this->subscription->getId().'/access-overrides', $this->owner, ['overrides' => ['externalDatabase' => true]]);
        self::assertSame(403, $this->statusCode());
        self::assertFalse($this->managed($this->subscription)->effectiveAccess()['externalDatabase']);
    }

    /** Even a stored "enabled" state publishes nothing while the subscription is not allowed: the operator's switch wins */
    public function testStoredStateWithoutPermissionPublishesNothing(): void
    {
        $service = $this->database();
        $service->setSpec($service->getSpec() + ['externalAccess' => ['enabled' => true, 'port' => 33001, 'sources' => ['0.0.0.0/0']]]);
        $this->em->flush();

        self::assertNotContains('db', $this->publishedRoles());
        self::assertFalse($this->api('GET', $this->path($service), $this->owner)['enabled']);
    }

    public function testOtherCustomersCannotSeeOrChangeIt(): void
    {
        $service = $this->database();
        $this->api('GET', $this->path($service), $this->other);
        self::assertSame(404, $this->statusCode());
        $this->api('PUT', $this->path($service), $this->other, ['enabled' => false, 'confirm' => true]);
        self::assertSame(404, $this->statusCode());
    }

    public function testEnableNeedsAnAllowlistAndPublishesOnlyThose(): void
    {
        $service = $this->database();
        $this->allow();
        self::assertTrue($this->api('GET', $this->path($service), $this->owner)['allowed']);

        $bad = ['none' => [], 'any' => ['0.0.0.0/0'], 'ipv6' => ['2001:db8::/32'], 'loopback' => ['127.0.0.1'], 'private text' => ['abc'], 'too many' => array_map(static fn (int $i) => "203.0.113.{$i}", range(1, 21))];
        foreach ($bad as $name => $sources) {
            $this->api('PUT', $this->path($service), $this->owner, ['enabled' => true, 'sources' => $sources, 'confirm' => true]);
            self::assertSame(422, $this->statusCode(), $name);
        }
        self::assertSame(0, $this->nexusd->count('database.access.set'));

        $plan = $this->api('PUT', $this->path($service), $this->owner, ['enabled' => true, 'sources' => ['203.0.113.7', '198.51.100.0/24']]);
        self::assertSame(200, $this->statusCode());
        self::assertSame('database.external_access.enable', $plan['action']);
        self::assertSame(0, $this->nexusd->count('database.access.set'), 'a plan changes nothing');

        $job = $this->api('PUT', $this->path($service), $this->owner, ['enabled' => true, 'sources' => ['203.0.113.7', '198.51.100.0/24'], 'confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame(true, $this->nexusd->callsOf('database.access.set')[0]['external']);

        $forwards = $this->dbForwards();
        self::assertCount(1, $forwards);
        self::assertSame(['tcp', 3306, ['198.51.100.0/24', '203.0.113.7/32'], $this->environment->cellId()], [$forwards[0]['proto'], $forwards[0]['cellPort'], $forwards[0]['from'], $forwards[0]['cell']]);
        self::assertGreaterThanOrEqual(33000, $forwards[0]['hostPort']);
        self::assertLessThanOrEqual(33999, $forwards[0]['hostPort']);

        $state = $this->api('GET', $this->path($service), $this->owner);
        self::assertTrue($state['enabled']);
        self::assertSame($forwards[0]['hostPort'], $state['port']);
        self::assertStringStartsWith('mysql://main_db@db.', $state['connectionString']);
        self::assertStringContainsString('ssl-mode=REQUIRED', $state['connectionString']);
        self::assertSame('required', $state['tls']);
        self::assertStringNotContainsString('pw-', json_encode($state));
    }

    public function testEveryServiceGetsItsOwnPortAndPostgresUsesSslMode(): void
    {
        $this->allow();
        $a = $this->database('mariadb', 'db-a');
        $b = $this->database('postgres', 'db-b');
        foreach ([$a, $b] as $service) {
            $this->api('PUT', $this->path($service), $this->owner, ['enabled' => true, 'sources' => ['203.0.113.7'], 'confirm' => true]);
            self::assertSame(202, $this->statusCode());
        }
        $ports = array_column($this->dbForwards(), 'hostPort');
        self::assertCount(2, array_unique($ports));
        self::assertContains(5432, array_column($this->dbForwards(), 'cellPort'));
        self::assertStringContainsString('sslmode=require', $this->api('GET', $this->path($b), $this->owner)['connectionString']);
    }

    public function testAnySourceNeedsItsOwnOperatorSwitch(): void
    {
        $service = $this->database();
        $this->allow();
        $this->api('PUT', $this->path($service), $this->owner, ['enabled' => true, 'sources' => ['0.0.0.0/0'], 'confirm' => true]);
        self::assertSame(422, $this->statusCode());

        $this->allow(['externalDatabase' => true, 'externalDatabaseAny' => true]);
        $this->api('PUT', $this->path($service), $this->owner, ['enabled' => true, 'sources' => ['0.0.0.0/0'], 'confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame(['0.0.0.0/0'], $this->dbForwards()[0]['from']);

        // withdrawing "any" closes the database that used it
        $this->allow(['externalDatabase' => true]);
        self::assertSame([], $this->dbForwards());
        self::assertFalse($this->api('GET', $this->path($service), $this->owner)['enabled']);
    }

    public function testSwitchingTheSubscriptionOffClosesEveryPortAndIsAudited(): void
    {
        $this->allow();
        $a = $this->database('mariadb', 'db-a');
        $b = $this->database('postgres', 'db-b');
        foreach ([$a, $b] as $service) {
            $this->api('PUT', $this->path($service), $this->owner, ['enabled' => true, 'sources' => ['203.0.113.7'], 'confirm' => true]);
        }
        self::assertCount(2, $this->dbForwards());

        $this->allow(['externalDatabase' => false]);
        self::assertSame([], $this->dbForwards(), 'the last published list has no database port');
        self::assertNotContains('db', $this->publishedRoles());
        $calls = $this->nexusd->callsOf('database.access.set');
        self::assertSame([true, true, false, false], array_column($calls, 'external'), 'the engines are reset to local-only');
        foreach ([$a, $b] as $service) {
            self::assertArrayNotHasKey('externalAccess', $this->em->find(Service::class, $service->getId())->getSpec());
        }
        $actions = array_map(static fn (AuditEvent $e) => $e->toArray()['action'] ?? '', $this->em->getRepository(AuditEvent::class)->findAll());
        self::assertContains('subscription.access_overrides.set', $actions);
        self::assertContains('subscription.close_external_databases', $actions);
        self::assertContains('database.external_access', $actions);
    }

    public function testCustomerCanSwitchOffAtAnyTime(): void
    {
        $service = $this->database();
        $this->allow();
        $this->api('PUT', $this->path($service), $this->owner, ['enabled' => true, 'sources' => ['203.0.113.7'], 'confirm' => true]);
        self::assertCount(1, $this->dbForwards());
        $plan = $this->api('PUT', $this->path($service), $this->owner, ['enabled' => false]);
        self::assertSame('database.external_access.disable', $plan['action']);
        self::assertCount(1, $this->dbForwards());
        $this->api('PUT', $this->path($service), $this->owner, ['enabled' => false, 'confirm' => true]);
        self::assertSame([], $this->dbForwards());
        self::assertFalse($this->api('GET', $this->path($service), $this->owner)['enabled']);
    }

    public function testAFailingPortLeavesTheDatabaseLocal(): void
    {
        $service = $this->database();
        $this->allow();
        $this->nexusd->failures['node.ports.set'] = new \App\Nexusd\NexusdException('backend.error', 500);
        $job = $this->api('PUT', $this->path($service), $this->owner, ['enabled' => true, 'sources' => ['203.0.113.7'], 'confirm' => true]);
        self::assertNotSame('succeeded', $job['status']);
        unset($this->nexusd->failures['node.ports.set']);
        self::assertSame([true, false], array_column($this->nexusd->callsOf('database.access.set'), 'external'));
        self::assertFalse($this->api('GET', $this->path($service), $this->owner)['enabled']);
    }

    public function testNonDatabaseServicesAreRefusedAndThePlanDefaultIsOff(): void
    {
        $web = new Service($this->managed($this->environment), 'web', 'website', ['runtime' => 'static']);
        $this->em->persist($web);
        $this->em->flush();
        $this->api('GET', $this->path($web), $this->owner);
        self::assertSame(409, $this->statusCode());

        self::assertFalse(Access::effective(null, null)['externalDatabase']);
        self::assertFalse(Access::parse(null)['externalDatabase']);
        self::assertTrue(Access::effective(['externalDatabase' => true], null)['externalDatabase'], 'a plan can carry the default');
        self::assertFalse(Access::effective(['externalDatabase' => true], ['externalDatabase' => false])['externalDatabase'], 'the subscription override wins');
    }
}
