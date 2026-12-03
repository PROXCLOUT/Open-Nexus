<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Entity\Service;
use App\Entity\ServicePort;
use App\Hosting\DbAccess\ExternalDatabaseAccess;
use App\Hosting\Ports\PortReconciler;
use App\Hosting\Ports\ServicePorts;
use App\Nexusd\NexusdException;
use App\System\Settings;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Events;

/**
 * Public TCP/UDP ports of a service: plan limit (default 0 = off), allocation inside the operator's range, operator grants outside it, conflicts,
 * reserved ports, removal with the service, reconcile after a lost port table, and the ports a store template declares.
 */
final class ServicePortsTest extends HostingTestCase
{
    private Service $web;

    protected function setUp(): void
    {
        parent::setUp();
        $this->web = $this->service($this->environment);
    }

    private function base(?Service $service = null): string
    {
        return '/services/'.($service ?? $this->web)->getId().'/ports';
    }

    private function allow(int $max): void
    {
        $subscription = $this->managed($this->subscription);
        $subscription->setLimitOverrides(['maxPublicPorts' => $max] + $subscription->getLimitOverrides());
        $this->em->flush();
    }

    /** @param array<string, mixed> $body @return array<string, mixed> */
    private function open(array $body, bool $operator = false): array
    {
        return $this->api('POST', $this->base(), $operator ? $this->operator : $this->owner, $body);
    }

    private function nexusdPorts(): array
    {
        return $this->nexusd->hosting->servicePorts;
    }

    public function testTheFeatureIsOffUntilThePlanAllowsPorts(): void
    {
        $r = $this->open(['protocol' => 'tcp', 'targetPort' => 25565]);
        self::assertSame(409, $this->statusCode(), json_encode($r));
        self::assertSame('limit.exceeded', $this->problemCode());
        self::assertSame([], $this->nexusdPorts());
        self::assertSame(0, $this->api('GET', $this->base(), $this->owner)['max']);
    }

    public function testNextFreePortOfTheRangeIsAllocatedAndNexusdGetsTheForward(): void
    {
        $this->allow(5);
        $a = $this->open(['protocol' => 'tcp', 'targetPort' => 25565, 'name' => 'Minecraft']);
        self::assertSame(201, $this->statusCode(), json_encode($a));
        self::assertSame([20000, 25565, 'tcp', 'Minecraft'], [$a['publicPort'], $a['targetPort'], $a['protocol'], $a['name']]);
        $b = $this->open(['protocol' => 'udp', 'targetPort' => 19132]);
        self::assertSame(20000, $b['publicPort'], 'tcp and udp are separate numbers');
        $c = $this->open(['protocol' => 'tcp', 'targetPort' => 25575]);
        self::assertSame(20001, $c['publicPort']);

        self::assertSame(['cell' => $this->environment->cellId(), 'service' => $this->web->getWorkload(), 'proto' => 'tcp', 'publicPort' => 20000, 'targetPort' => 25565], $this->nexusdPorts()['tcp/20000']);

        $list = $this->api('GET', $this->base(), $this->owner);
        self::assertSame([3, 5, 20000, 29999, false], [count($list['items']), $list['max'], $list['rangeMin'], $list['rangeMax'], $list['anyPort']]);
        self::assertSame(3, $list['used']);
    }

    public function testHostIsTheNodesPublicAddress(): void
    {
        $this->allow(1);
        $this->managed($this->environment)->getProject()->getNode()->setPublicAddress('203.0.113.9', null, 'play.example.org');
        $this->em->flush();
        $port = $this->open(['protocol' => 'tcp', 'targetPort' => 25565, 'publicPort' => 20123]);
        self::assertSame(['play.example.org', 'play.example.org:20123'], [$port['host'], $port['address']]);
    }

    public function testCustomersStayInsideTheRangeOperatorsMayLeaveIt(): void
    {
        $this->allow(5);
        $this->open(['protocol' => 'tcp', 'targetPort' => 25565, 'publicPort' => 30500]);
        self::assertSame([422, 'port.out_of_range'], [$this->statusCode(), $this->problemCode()]);
        $ok = $this->open(['protocol' => 'tcp', 'targetPort' => 25565, 'publicPort' => 21000]);
        self::assertSame(21000, $ok['publicPort']);

        $granted = $this->open(['protocol' => 'tcp', 'targetPort' => 25566, 'publicPort' => 30500], true);
        self::assertSame(201, $this->statusCode(), json_encode($granted));
        self::assertSame(30500, $granted['publicPort']);
        self::assertTrue($this->api('GET', $this->base(), $this->operator)['anyPort']);
    }

    public function testReservedPortsAreRefusedForEveryone(): void
    {
        $this->allow(9);
        foreach ([22, 25, 80, 443, 1023, 2222, 3306, 5432, 7701, 18080] as $port) {
            foreach ([false, true] as $operator) {
                $this->open(['protocol' => 'tcp', 'targetPort' => 25565, 'publicPort' => $port], $operator);
                self::assertSame([422, 'port.reserved'], [$this->statusCode(), $this->problemCode()], "port {$port}");
            }
        }
        self::assertSame([], $this->nexusdPorts());
        self::assertSame(0, $this->em->getRepository(ServicePort::class)->count([]));
    }

    public function testNexusdMayRefuseAReservedPortAndNothingIsStored(): void
    {
        $this->allow(5);
        $this->nexusd->failures['port.set'] = new NexusdException('ports.forbidden', 400);
        $this->open(['protocol' => 'tcp', 'targetPort' => 25565, 'publicPort' => 21000]);
        self::assertSame([422, 'port.reserved'], [$this->statusCode(), $this->problemCode()]);
        self::assertSame(0, $this->em->getRepository(ServicePort::class)->count([]));
    }

    public function testInvalidInput(): void
    {
        $this->allow(5);
        foreach ([['protocol' => 'sctp', 'targetPort' => 1], ['protocol' => 'tcp', 'targetPort' => 0], ['protocol' => 'tcp', 'targetPort' => 70000], ['protocol' => 'tcp'], ['targetPort' => 25565], ['protocol' => 'tcp', 'targetPort' => 25565, 'publicPort' => 0], ['protocol' => 'tcp', 'targetPort' => 25565, 'publicPort' => 70000]] as $body) {
            $this->open($body);
            self::assertSame(422, $this->statusCode(), json_encode($body));
        }
        self::assertSame([], $this->nexusdPorts());
    }

    public function testConflicts(): void
    {
        $this->allow(5);
        $mine = $this->open(['protocol' => 'tcp', 'targetPort' => 25565, 'publicPort' => 21000]);
        $this->open(['protocol' => 'tcp', 'targetPort' => 25565]);
        self::assertSame([409, 'port.exists'], [$this->statusCode(), $this->problemCode()], 'the same target and protocol twice');

        // another service of the same node cannot take the number
        $second = $this->service($this->environment, 'second');
        $this->api('POST', $this->base($second), $this->owner, ['protocol' => 'tcp', 'targetPort' => 8080, 'publicPort' => 21000]);
        self::assertSame([409, 'port.in_use'], [$this->statusCode(), $this->problemCode()]);
        $other = $this->api('POST', $this->base($second), $this->owner, ['protocol' => 'udp', 'targetPort' => 8080, 'publicPort' => 21000]);
        self::assertSame(201, $this->statusCode(), json_encode($other));

        // the node says no (a holder this table does not know): a chosen number is final, a drawn one is skipped
        $this->nexusd->hosting->servicePorts['tcp/20000'] = ['cell' => 'c-'.str_repeat('0', 26), 'service' => 's-'.str_repeat('0', 26), 'proto' => 'tcp', 'publicPort' => 20000, 'targetPort' => 1];
        $drawn = $this->api('POST', $this->base($second), $this->owner, ['protocol' => 'tcp', 'targetPort' => 9090]);
        self::assertSame(20001, $drawn['publicPort']);
        $this->nexusd->hosting->servicePorts['tcp/22000'] = $this->nexusd->hosting->servicePorts['tcp/20000'];
        $this->api('POST', $this->base($second), $this->owner, ['protocol' => 'tcp', 'targetPort' => 9091, 'publicPort' => 22000]);
        self::assertSame([409, 'port.in_use'], [$this->statusCode(), $this->problemCode()]);
        self::assertSame(21000, $mine['publicPort']);
    }

    public function testRangeIsConfigurableAndCanRunOut(): void
    {
        $this->allow(5);
        static::getContainer()->get(Settings::class)->setJson('ports.public', ['portMin' => 30000, 'portMax' => 30001]);
        self::assertSame(30000, $this->open(['protocol' => 'tcp', 'targetPort' => 1])['publicPort']);
        self::assertSame(30001, $this->open(['protocol' => 'tcp', 'targetPort' => 2])['publicPort']);
        $this->open(['protocol' => 'tcp', 'targetPort' => 3]);
        self::assertSame([409, 'port.exhausted'], [$this->statusCode(), $this->problemCode()]);
        // a damaged setting falls back to the default range
        static::getContainer()->get(Settings::class)->setJson('ports.public', ['portMin' => 80, 'portMax' => 90]);
        self::assertSame([20000, 29999], static::getContainer()->get(ServicePorts::class)->range());
    }

    public function testTheLimitCountsPerSubscription(): void
    {
        $this->allow(1);
        $this->open(['protocol' => 'tcp', 'targetPort' => 1]);
        self::assertSame(201, $this->statusCode());
        $this->open(['protocol' => 'udp', 'targetPort' => 2]);
        self::assertSame([409, 'limit.exceeded'], [$this->statusCode(), $this->problemCode()]);
        $this->allow(2);
        $this->open(['protocol' => 'udp', 'targetPort' => 2]);
        self::assertSame(201, $this->statusCode());
    }

    public function testDatabasesHaveNoPublicPorts(): void
    {
        $this->allow(5);
        $db = new Service($this->managed($this->environment), 'db', 'database', ['engine' => 'mariadb', 'version' => '11', 'databaseName' => 'x', 'sizeMB' => null, 'passwordRotatedAt' => null]);
        $this->em->persist($db);
        $this->em->flush();
        $this->api('POST', $this->base($db), $this->owner, ['protocol' => 'tcp', 'targetPort' => 3306]);
        self::assertSame([422, 'port.service_invalid'], [$this->statusCode(), $this->problemCode()]);
    }

    /** M2: the listeners of the platform inside the cell, and the web port the edge serves, are never published raw. */
    public function testPlatformTargetsAreRefused(): void
    {
        $this->allow(20);
        foreach ([['tcp', 22], ['tcp', 80], ['tcp', 443], ['tcp', 3306], ['tcp', 5432], ['tcp', 6379], ['tcp', 19000], ['tcp', 19999], ['tcp', 40000], ['tcp', 59999], ['udp', 22]] as [$protocol, $target]) {
            foreach ([false, true] as $operator) {
                $this->open(['protocol' => $protocol, 'targetPort' => $target], $operator);
                self::assertSame([422, 'port.target_forbidden'], [$this->statusCode(), $this->problemCode()], "{$protocol}/{$target}");
            }
        }
        self::assertSame([], $this->nexusdPorts());
        self::assertSame(0, $this->em->getRepository(ServicePort::class)->count([]));

        // the web port of an app is served by the edge (TLS, WAF); publishing it raw would bypass both
        $app = new Service($this->managed($this->environment), 'app', 'app', ['runtime' => 'node', 'port' => 3000]);
        $this->em->persist($app);
        $this->em->flush();
        $this->api('POST', $this->base($app), $this->owner, ['protocol' => 'tcp', 'targetPort' => 3000]);
        self::assertSame([422, 'port.target_forbidden'], [$this->statusCode(), $this->problemCode()]);
        $this->api('POST', $this->base($app), $this->owner, ['protocol' => 'tcp', 'targetPort' => 3001]);
        self::assertSame(201, $this->statusCode());

        // UDP 19132 (Minecraft Bedrock) lies in the TCP range of the database admin tool and stays possible
        self::assertSame(201, $this->open(['protocol' => 'udp', 'targetPort' => 19132]) !== [] ? $this->statusCode() : 0);

        // nexusd has the last word (it knows the services of the cell)
        $this->nexusd->failures['port.set'] = new NexusdException('port.target_forbidden', 400);
        $this->open(['protocol' => 'tcp', 'targetPort' => 8123]);
        self::assertSame([422, 'port.target_forbidden'], [$this->statusCode(), $this->problemCode()]);
    }

    /** M3: a number nexusd reserves from its own configuration is skipped when drawn and refused when chosen. */
    public function testPortsNexusdReservesFromItsConfigurationAreSkipped(): void
    {
        $this->allow(5);
        $this->nexusd->hosting->reservedByConfig = [20000, 21000];
        self::assertSame(20001, $this->open(['protocol' => 'tcp', 'targetPort' => 25565])['publicPort'], 'a drawn number is skipped, not an error');
        $this->open(['protocol' => 'tcp', 'targetPort' => 25566, 'publicPort' => 21000]);
        self::assertSame([422, 'port.reserved'], [$this->statusCode(), $this->problemCode()]);
        self::assertSame(1, $this->em->getRepository(ServicePort::class)->count([]));
    }

    /** M3: the range of the service ports never overlaps the one of the external databases, and the two allocators skip each other. */
    public function testRangesAndAllocatorsStayApart(): void
    {
        $settings = static::getContainer()->get(Settings::class);
        $ports = static::getContainer()->get(ServicePorts::class);
        $settings->setJson('ports.public', ['portMin' => 33500, 'portMax' => 34500]); // overlaps the default 33000-33999 of database.external
        self::assertSame([20000, 29999], $ports->range(), 'an overlapping range falls back to the default');
        $settings->setJson('database.external', ['portMin' => 30000, 'portMax' => 30010]);
        $settings->setJson('ports.public', ['portMin' => 30005, 'portMax' => 30020]);
        self::assertSame([20000, 29999], $ports->range());
        $settings->setJson('ports.public', ['portMin' => 30011, 'portMax' => 30020]);
        self::assertSame([30011, 30020], $ports->range());

        // an operator granted a number inside the database range: the database allocator skips it
        $this->allow(5);
        $settings->setJson('database.external', ['portMin' => 33000, 'portMax' => 33999]);
        $settings->setJson('ports.public', ['portMin' => 20000, 'portMax' => 29999]);
        $granted = $this->open(['protocol' => 'tcp', 'targetPort' => 25565, 'publicPort' => 33000], true);
        self::assertSame(33000, $granted['publicPort'], json_encode($granted));
        $db = new Service($this->managed($this->environment), 'maindb', 'database', ['engine' => 'mariadb', 'version' => '11', 'databaseName' => 'x', 'sizeMB' => null, 'passwordRotatedAt' => null]);
        $this->em->persist($db);
        $this->em->flush();
        self::assertSame(33001, static::getContainer()->get(ExternalDatabaseAccess::class)->allocatePort($db));
    }

    /** M5: the limit cannot be exceeded; a row that slips in between the count and the insert is rolled back. */
    public function testTheLimitHoldsEvenWhenAParallelRowSlipsIn(): void
    {
        $this->allow(1);
        $connection = $this->em->getConnection();
        $service = $this->web->getId();
        $slipped = false;
        $this->em->getEventManager()->addEventListener(Events::postFlush, new class($connection, $service, $slipped) {
            public function __construct(private readonly Connection $connection, private readonly string $service, private bool &$done)
            {
            }

            public function postFlush(): void
            {
                if ($this->done) {
                    return;
                }
                $this->done = true; // the competing request commits its row right after our count
                $this->connection->insert('service_ports', ['id' => 'competing-row-000000000001', 'service_id' => $this->service, 'protocol' => 'udp', 'public_port' => 20999, 'target_port' => 7, 'name' => null, 'created_at' => '2026-12-03 10:00:00']);
            }
        });
        $this->open(['protocol' => 'tcp', 'targetPort' => 25565]);
        self::assertSame([409, 'limit.exceeded'], [$this->statusCode(), $this->problemCode()]);
        self::assertSame([], $this->nexusdPorts(), 'nothing reaches the node');
        self::assertSame(0, $this->em->getRepository(ServicePort::class)->count(['targetPort' => 25565]), 'our row is rolled back');
    }

    public function testDeleteClosesThePortAndOthersCannotTouchIt(): void
    {
        $this->allow(5);
        $port = $this->open(['protocol' => 'tcp', 'targetPort' => 25565]);
        $url = $this->base().'/'.$port['id'];

        $this->api('DELETE', $url, $this->other);
        self::assertContains($this->statusCode(), [403, 404], 'a foreign customer');
        self::assertCount(1, $this->nexusdPorts());

        $second = $this->service($this->environment, 'second');
        $this->api('DELETE', $this->base($second).'/'.$port['id'], $this->owner);
        self::assertSame([404, 'port.not_found'], [$this->statusCode(), $this->problemCode()], 'a port of another service');

        $this->api('DELETE', $url, $this->owner);
        self::assertSame(204, $this->statusCode());
        self::assertSame([], $this->nexusdPorts());
        self::assertSame(0, $this->api('GET', $this->base(), $this->owner)['used']);
        $this->api('DELETE', $url, $this->owner);
        self::assertSame(404, $this->statusCode());
    }

    public function testDeleteKeepsTheRowWhenTheNodeCannotBeReached(): void
    {
        $this->allow(5);
        $port = $this->open(['protocol' => 'tcp', 'targetPort' => 25565]);
        $this->nexusd->failures['port.delete'] = new NexusdException('backend.error', 500);
        $this->api('DELETE', $this->base().'/'.$port['id'], $this->owner);
        self::assertGreaterThanOrEqual(500, $this->statusCode());
        self::assertSame(1, $this->em->getRepository(ServicePort::class)->count([]));
        unset($this->nexusd->failures['port.delete']);
        $this->api('DELETE', $this->base().'/'.$port['id'], $this->owner);
        self::assertSame(204, $this->statusCode());
    }

    public function testNothingIsStoredWhenTheNodeCannotBeReached(): void
    {
        $this->allow(5);
        $this->nexusd->failures['port.set'] = new NexusdException('backend.error', 500);
        $this->open(['protocol' => 'tcp', 'targetPort' => 25565]);
        self::assertGreaterThanOrEqual(500, $this->statusCode());
        self::assertSame(0, $this->em->getRepository(ServicePort::class)->count([]));
    }

    public function testTheServiceIsInvisibleToOtherCustomersAndSuspendedEnvironmentsCannotOpenPorts(): void
    {
        $this->allow(5);
        $this->api('GET', $this->base(), $this->other);
        self::assertContains($this->statusCode(), [403, 404]);
        $this->api('POST', $this->base(), $this->other, ['protocol' => 'tcp', 'targetPort' => 25565]);
        self::assertContains($this->statusCode(), [403, 404]);
        self::assertSame([], $this->nexusdPorts());

        $this->managed($this->environment)->setStatus('suspended');
        $this->em->flush();
        $this->open(['protocol' => 'tcp', 'targetPort' => 25565]);
        self::assertSame(409, $this->statusCode());
    }

    public function testAuditEvents(): void
    {
        $this->allow(5);
        $port = $this->open(['protocol' => 'tcp', 'targetPort' => 25565]);
        $this->api('DELETE', $this->base().'/'.$port['id'], $this->owner);
        $actions = $this->em->getConnection()->fetchFirstColumn("SELECT action FROM audit_events WHERE action LIKE 'service.port_%' ORDER BY seq");
        self::assertSame(['service.port_opened', 'service.port_closed'], $actions);
    }

    public function testRemovingTheServiceClosesItsPorts(): void
    {
        $this->allow(5);
        $this->open(['protocol' => 'tcp', 'targetPort' => 25565]);
        $plan = $this->api('DELETE', '/services/'.$this->web->getId(), $this->owner, ['confirm' => true]);
        self::assertContains($this->statusCode(), [200, 202], json_encode($plan));
        self::assertSame([], $this->nexusdPorts());
        self::assertSame(0, $this->em->getRepository(ServicePort::class)->count([]));
    }

    public function testReconcileRepairsALostPortTableAndClosesWhatNobodyWants(): void
    {
        $this->allow(5);
        $this->open(['protocol' => 'tcp', 'targetPort' => 25565]);
        $reconcile = static fn (): int => static::getContainer()->get(PortReconciler::class)->run();
        self::assertSame(0, $reconcile(), 'nothing to do');

        $this->nexusd->hosting->servicePorts = []; // node state lost
        self::assertSame(1, $reconcile());
        self::assertArrayHasKey('tcp/20000', $this->nexusdPorts());

        $this->nexusd->hosting->servicePorts['udp/25000'] = ['cell' => $this->environment->cellId(), 'service' => 's-'.str_repeat('1', 26), 'proto' => 'udp', 'publicPort' => 25000, 'targetPort' => 1];
        self::assertSame(1, $reconcile(), 'a port of a deleted service is closed');
        self::assertArrayNotHasKey('udp/25000', $this->nexusdPorts());

        // a suspended subscription, a quarantined or deleted environment keeps no port open
        $this->managed($this->environment)->setStatus('pending_deletion');
        $this->em->flush();
        self::assertSame(1, $reconcile());
        self::assertSame([], $this->nexusdPorts());
        $this->managed($this->environment)->setStatus('active');
        $this->em->flush();
        self::assertSame(1, $reconcile());
        self::assertArrayHasKey('tcp/20000', $this->nexusdPorts());
    }

    public function testStoreTemplateRequestsItsPortsWithinTheLimits(): void
    {
        $this->allow(1);
        $ports = static::getContainer()->get(ServicePorts::class);
        $declared = [
            ['name' => 'Minecraft', 'protocol' => 'tcp', 'targetPort' => 25565, 'preferredPublicPort' => 30500],
            ['name' => 'Voice', 'protocol' => 'udp', 'targetPort' => 24454],
        ];
        $skipped = $ports->requestAll($this->managed($this->web), $declared);
        $all = $this->em->getRepository(ServicePort::class)->findAll();
        self::assertCount(1, $all);
        self::assertSame(20000, $all[0]->getPublicPort(), 'the wish 30500 is outside the range of a customer: the next free port is taken');
        self::assertSame([['name' => 'Voice', 'reason' => 'limit.exceeded']], $skipped, 'the limit stops the second one, the install does not fail');
        self::assertSame([], $ports->requestAll($this->managed($this->web), array_slice($declared, 0, 1)), 'an update asks again: nothing new');
        $this->allow(3);
        self::assertSame([], $ports->requestAll($this->managed($this->web), $declared));
        self::assertCount(2, $this->em->getRepository(ServicePort::class)->findAll());
    }

    public function testATemplateDeclaresPortsInTheStoreAndTheInstallRequestsThem(): void
    {
        $body = ['slug' => 'mc-server', 'name' => 'Minecraft', 'kind' => 'template', 'category' => 'other', 'visibility' => ['mode' => 'all', 'planIds' => []], 'permissions' => [], 'egress' => [], 'inputs' => [],
            'scripts' => ['install' => "echo ok\n", 'update' => null, 'uninstall' => null, 'healthcheck' => null],
            'ports' => [['name' => 'Minecraft', 'protocol' => 'tcp', 'targetPort' => 25565, 'preferredPublicPort' => 25565], ['name' => 'Voice', 'protocol' => 'udp', 'targetPort' => 24454]]];
        foreach ([['ports' => [['name' => 'x', 'protocol' => 'sctp', 'targetPort' => 1]]], ['ports' => [['name' => 'x', 'protocol' => 'tcp', 'targetPort' => 0]]], ['ports' => [['name' => 'x', 'protocol' => 'tcp', 'targetPort' => 1, 'preferredPublicPort' => 80]]], ['ports' => [['protocol' => 'tcp', 'targetPort' => 1]]]] as $bad) {
            $this->api('POST', '/system/store/items', $this->operator, ['slug' => 'bad-one'] + $bad + $body);
            self::assertSame(422, $this->statusCode(), json_encode($bad));
        }
        $item = $this->api('POST', '/system/store/items', $this->operator, $body);
        self::assertSame(201, $this->statusCode(), json_encode($item));
        $this->api('POST', "/system/store/items/{$item['id']}/publish", $this->operator);
        $published = $this->api('POST', "/system/store/items/{$item['id']}/publish", $this->operator, ['confirm' => true]);
        self::assertSame('succeeded', $published['status'], json_encode($published));

        $this->allow(1); // room for one of the two: the install must not fail because of the other
        $job = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'mc', 'kind' => 'catalog', 'catalog' => ['catalogId' => $item['id'], 'inputs' => []]]);
        self::assertSame([202, 'succeeded'], [$this->statusCode(), $job['status']], json_encode($job));
        $ports = $this->em->getRepository(ServicePort::class)->findAll();
        self::assertCount(1, $ports);
        self::assertSame(['Minecraft', 'tcp', 25565, 25565], [$ports[0]->getName(), $ports[0]->getProtocol(), $ports[0]->getTargetPort(), $ports[0]->getPublicPort()]);
        $log = $this->api('GET', '/jobs/'.$job['id'].'/log', $this->owner);
        $skipped = array_values(array_filter($log['entries'] ?? [], static fn (array $e) => str_starts_with((string) ($e['step'] ?? ''), 'port:')));
        self::assertSame([['port:Voice', 'limit.exceeded']], array_map(static fn (array $e) => [$e['step'], $e['detail']], $skipped));
    }

    public function testABinaryTemplateLikeLodestoneGetsItsPortsAtTheFirstDeploy(): void
    {
        $sum = str_repeat('ab', 32);
        $item = $this->api('POST', '/system/store/items', $this->operator, ['slug' => 'lodestone', 'name' => 'Lodestone', 'kind' => 'template', 'category' => 'other',
            'visibility' => ['mode' => 'all', 'planIds' => []], 'permissions' => [], 'egress' => ['github.com:443'], 'inputs' => [], 'scripts' => [],
            'source' => ['type' => 'binary', 'url' => 'https://github.com/Lodestone-Team/lodestone/releases/download/v0.5.1/lodestone_core_linux_x86_64_v0.5.1', 'sha256' => $sum, 'entrypoint' => 'lodestone', 'args' => [], 'port' => 16662, 'healthPath' => '/api/v1/info', 'tls' => false],
            'ports' => [['name' => 'Minecraft', 'protocol' => 'tcp', 'targetPort' => 25565]]]);
        self::assertSame(201, $this->statusCode(), json_encode($item));
        $this->api('POST', "/system/store/items/{$item['id']}/publish", $this->operator, ['confirm' => true]);

        $this->allow(1);
        $job = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'lode', 'kind' => 'catalog', 'confirm' => true, 'catalog' => ['catalogId' => $item['id'], 'inputs' => []]]);
        self::assertSame([202, 'succeeded'], [$this->statusCode(), $job['status']], json_encode($job));
        $ports = $this->em->getRepository(ServicePort::class)->findAll();
        self::assertCount(1, $ports, 'the program is a workload, not a script: its ports were never requested before');
        self::assertSame(['Minecraft', 'tcp', 25565], [$ports[0]->getName(), $ports[0]->getProtocol(), $ports[0]->getTargetPort()]);
    }

    /** The Lodestone seed (docs/superpowers/specs/store-scripts/lodestone): created by the console import, valid, installs as a program with its game port */
    public function testTheLodestoneSeedImportsInstallsAndOpensItsGamePort(): void
    {
        $dir = \dirname(__DIR__, 4).'/docs/superpowers/specs/store-scripts/lodestone';
        $tester = new \Symfony\Component\Console\Tester\CommandTester((new \Symfony\Bundle\FrameworkBundle\Console\Application($this->client->getKernel()))->find('nexus:store:import'));
        self::assertSame(0, $tester->execute(['dir' => $dir, 'id' => 'local.lodestone', '--create' => true]), $tester->getDisplay());
        self::assertStringContainsString('angelegt', $tester->getDisplay());
        self::assertSame(0, $tester->execute(['dir' => $dir, 'id' => 'local.lodestone', '--create' => true]), 'a second import updates the draft');
        self::assertStringNotContainsString('angelegt', $tester->getDisplay());

        $this->api('PATCH', '/system/store/items/local.lodestone', $this->operator, ['visibility' => ['mode' => 'all', 'planIds' => []]]);
        $published = $this->api('POST', '/system/store/items/local.lodestone/publish', $this->operator, ['confirm' => true]);
        self::assertSame('succeeded', $published['status'] ?? null, json_encode($published));
        $this->allow(1);
        $install = fn () => $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'lodestone', 'kind' => 'catalog', 'confirm' => true, 'catalog' => ['catalogId' => 'local.lodestone', 'inputs' => []]]);
        // real host: Lodestone ran with 1 GB; the entry asks for 4 GB, so a smaller environment is refused before anything is created
        $environment = $this->managed($this->environment);
        $environment->update($environment->getName(), $environment->getExpiresAt(), ['cpu' => 1, 'memoryMB' => 1024, 'diskGB' => 10]);
        $this->em->flush();
        $refused = $install();
        self::assertSame([409, 'service.resources_insufficient', 4096, 1024], [$this->statusCode(), $refused['code'] ?? null, $refused['params']['need'] ?? null, $refused['params']['have'] ?? null], json_encode($refused));
        $environment = $this->managed($this->environment);
        $environment->update($environment->getName(), $environment->getExpiresAt(), ['cpu' => 2, 'memoryMB' => 4096, 'diskGB' => 20]);
        $this->em->flush();
        $job = $install();
        self::assertSame([202, 'succeeded'], [$this->statusCode(), $job['status']], json_encode($job));

        // the entry also brings the dashboard website (stack), deployed first; the program is the deployment of runtime binary (more in BinaryStackTest)
        $deploy = array_values(array_filter($this->nexusd->callsOf('workload.deploy'), static fn (array $d) => ($d['runtime'] ?? '') === 'binary'))[0];
        self::assertSame(['binary', 16662, false, '/api/v1/info'], [$deploy['runtime'], $deploy['port'], $deploy['binary']['tls'], $deploy['healthCheck']['path']], 'Lodestone speaks plain HTTP on 16662 (TLS ends at the edge)');
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $deploy['binary']['sha256']);
        $ports = $this->em->getRepository(ServicePort::class)->findAll();
        self::assertSame([['Minecraft', 'tcp', 25565]], array_map(static fn (ServicePort $p) => [$p->getName(), $p->getProtocol(), $p->getTargetPort()], $ports));
    }
}
