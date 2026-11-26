<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Hosting\Dns\ProviderRecord;

/** ADR-0025 phase 4: Cloudflare Tunnel hostnames = a DNS record and a route, set and watched separately, never over existing records or routes. */
final class DnsTunnelTest extends HostingTestCase
{
    private const UUID = '11111111-2222-3333-4444-555555555555';
    private const OTHER = '99999999-8888-7777-6666-555555555555';
    private const TARGET = self::UUID.'.cfargotunnel.com';

    /** @var array<string, mixed> */
    private array $provider;
    /** @var array<string, mixed> */
    private array $zone;
    /** @var array<string, mixed> */
    private array $tunnel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = $this->api('POST', '/dns/providers', $this->operator, ['name' => 'CF', 'type' => 'cloudflare', 'apiToken' => 'cf-token-abcdef', 'accountId' => 'acc1', 'isDefault' => true]);
        $job = $this->api('POST', '/dns/zones', $this->owner, ['domain' => 'cf.example', 'subscriptionId' => $this->subscription->getId(), 'applyTemplate' => false]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $this->zone = $this->api('GET', '/dns/zones/'.$job['resource']['id'], $this->owner);
        $this->lookup->addTunnel(self::UUID, 'edge-tunnel');
        $this->lookup->tunnels[self::UUID]['config']['ingress'] = [['hostname' => 'foreign.cf.example', 'service' => 'http://192.0.2.10:8000'], ['service' => 'http_status:404']];
        $sync = $this->api('POST', '/dns/tunnels/sync', $this->operator);
        self::assertSame('succeeded', $sync['status'], json_encode($sync));
        $this->tunnel = $this->api('GET', '/dns/tunnels', $this->operator)['items'][0];
    }

    /** @return array<string, mixed> the finished job */
    private function assign(string $hostname, ?string $service = null): array
    {
        $job = $this->api('POST', "/dns/tunnels/{$this->tunnel['id']}/hostnames", $this->operator, ['hostname' => $hostname, 'confirm' => true] + ($service === null ? [] : ['service' => $service]));
        self::assertSame(202, $this->statusCode(), json_encode($job));

        return $job;
    }

    /** @return list<array<string, mixed>> */
    private function ingress(): array
    {
        return $this->lookup->tunnels[self::UUID]['config']['ingress'];
    }

    private function hostnameRow(string $hostname): ?array
    {
        foreach ($this->api('GET', '/dns/tunnels', $this->operator)['items'][0]['hostnames'] as $h) {
            if ($h['hostname'] === $hostname) {
                return $h;
            }
        }

        return null;
    }

    public function testTunnelsAreReadFromTheAccountAndAssignedToACustomerWhoSeesThemReadOnly(): void
    {
        self::assertSame(['edge-tunnel', self::UUID, 'healthy', self::TARGET, $this->provider['id']], [$this->tunnel['name'], $this->tunnel['tunnelId'], $this->tunnel['status'], $this->tunnel['cnameTarget'], $this->tunnel['providerId']]);
        self::assertSame(['dns.tunnel.read', 'dns.tunnel.manage'], $this->tunnel['permissions']);
        self::assertSame([], $this->api('GET', '/dns/tunnels', $this->owner)['items'], 'not assigned: not visible');
        $this->api('POST', '/dns/tunnels/sync', $this->owner);
        self::assertSame(403, $this->statusCode(), 'tunnel permissions are separate from DNS permissions');

        $assigned = $this->api('PATCH', "/dns/tunnels/{$this->tunnel['id']}", $this->operator, ['customerId' => $this->customerA->getId()]);
        self::assertSame($this->customerA->getId(), $assigned['customerId']);
        $mine = $this->api('GET', '/dns/tunnels', $this->owner)['items'];
        self::assertSame([['dns.tunnel.read']], array_column($mine, 'permissions'));
        self::assertSame([], $this->api('GET', '/dns/tunnels', $this->other)['items']);
        $this->api('PATCH', "/dns/tunnels/{$this->tunnel['id']}", $this->owner, ['customerId' => null]);
        self::assertSame(403, $this->statusCode());
        $this->api('PATCH', "/dns/tunnels/{$this->tunnel['id']}", $this->operator, ['subscriptionId' => $this->foreign->getSubscription()->getId()]);
        self::assertSame(422, $this->statusCode(), 'a subscription of another customer');
        $this->api('POST', "/dns/tunnels/{$this->tunnel['id']}/hostnames", $this->owner, ['hostname' => 'a.cf.example']);
        self::assertSame(403, $this->statusCode());
    }

    public function testAHostnameGetsTheCnameAndTheRouteAndForeignRoutesStay(): void
    {
        $plan = $this->api('POST', "/dns/tunnels/{$this->tunnel['id']}/hostnames", $this->operator, ['hostname' => 'Shop.CF.example.']);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame(['plan.dns_tunnel_dns', 'plan.dns_tunnel_route'], array_column($plan['steps'], 'key'), 'two separate changes');
        self::assertSame(['shop.cf.example', self::TARGET], [$plan['steps'][0]['params']['hostname'], $plan['steps'][0]['params']['target']]);
        self::assertSame([], $this->lookup->calls, 'the plan writes nothing');

        $job = $this->assign('shop.cf.example');
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $records = $this->api('GET', "/dns/zones/{$this->zone['id']}/records?managedBy=ingress", $this->owner)['items'];
        self::assertSame([['shop.cf.example', 'CNAME', self::TARGET, true, true]], array_map(static fn (array $r) => [$r['name'], $r['type'], $r['value'], $r['proxied'], $r['protected']], $records));
        self::assertSame(['foreign.cf.example', 'shop.cf.example', null], array_map(static fn (array $r) => $r['hostname'] ?? null, $this->ingress()), 'the route sits before the catch-all, the foreign one is untouched');
        self::assertSame('http://127.0.0.1:18080', $this->ingress()[1]['service']);
        self::assertSame('http_status:404', $this->ingress()[2]['service']);
        $row = $this->hostnameRow('shop.cf.example');
        self::assertSame(['ok', 'ok'], [$row['dnsState'], $row['ingressState']]);
        self::assertNotNull($row['lastSyncAt']);
        self::assertSame(1, count(array_filter($this->lookup->calls, static fn (string $c) => str_starts_with($c, 'putTunnelConfiguration'))));

        $this->api('POST', "/dns/tunnels/{$this->tunnel['id']}/hostnames", $this->operator, ['hostname' => 'shop.cf.example', 'confirm' => true]);
        $this->assertProblem(409, 'dns.tunnel_hostname_assigned');
    }

    public function testNothingExistingIsOverwritten(): void
    {
        $zoneId = $this->lookup->zones['cf.example']->id;
        // a different record at the name
        $this->api('POST', "/dns/zones/{$this->zone['id']}/records", $this->owner, ['name' => 'a', 'type' => 'A', 'value' => '203.0.113.9']);
        $this->api('POST', "/dns/tunnels/{$this->tunnel['id']}/hostnames", $this->operator, ['hostname' => 'a.cf.example', 'confirm' => true]);
        $this->assertProblem(409, 'dns.tunnel_dns_conflict');
        self::assertSame('A', $this->lastProblem()['params']['type']);
        // a CNAME to another tunnel
        $this->api('POST', "/dns/zones/{$this->zone['id']}/records", $this->owner, ['name' => 'b', 'type' => 'CNAME', 'value' => self::OTHER.'.cfargotunnel.com']);
        $this->api('POST', "/dns/tunnels/{$this->tunnel['id']}/hostnames", $this->operator, ['hostname' => 'b.cf.example']);
        $this->assertProblem(409, 'dns.tunnel_hostname_in_use');
        // a hostname that is routed by another tunnel of the account
        $this->lookup->addTunnel(self::OTHER, 'second');
        $this->lookup->tunnels[self::OTHER]['config']['ingress'] = [['hostname' => 'dup.cf.example', 'service' => 'http://x:1'], ['service' => 'http_status:404']];
        $this->api('POST', '/dns/tunnels/sync', $this->operator);
        $this->api('POST', "/dns/tunnels/{$this->tunnel['id']}/hostnames", $this->operator, ['hostname' => 'dup.cf.example']);
        $this->assertProblem(409, 'dns.tunnel_hostname_in_use');
        // the same hostname with a different route in this very tunnel
        $this->api('POST', "/dns/tunnels/{$this->tunnel['id']}/hostnames", $this->operator, ['hostname' => 'foreign.cf.example']);
        $this->assertProblem(409, 'dns.tunnel_route_conflict');
        // outside every zone, and a zone of another Cloudflare account
        $this->api('POST', "/dns/tunnels/{$this->tunnel['id']}/hostnames", $this->operator, ['hostname' => 'x.nowhere.example']);
        $this->assertProblem(422, 'dns.tunnel_zone_missing');
        $second = $this->api('POST', '/dns/providers', $this->operator, ['name' => 'CF2', 'type' => 'cloudflare', 'apiToken' => 'cf-token-second', 'accountId' => 'acc2']);
        $job = $this->api('POST', '/dns/zones', $this->owner, ['domain' => 'cf2.example', 'subscriptionId' => $this->subscription->getId(), 'providerId' => $second['id'], 'applyTemplate' => false]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $this->api('POST', "/dns/tunnels/{$this->tunnel['id']}/hostnames", $this->operator, ['hostname' => 'www.cf2.example']);
        $this->assertProblem(422, 'dns.tunnel_zone_account');
        // invalid input
        foreach ([['hostname' => 'not a host'], ['hostname' => 'ok.cf.example', 'service' => 'ftp://x'], ['hostname' => 'ok.cf.example', 'service' => 'javascript:1']] as $body) {
            $this->api('POST', "/dns/tunnels/{$this->tunnel['id']}/hostnames", $this->operator, $body);
            self::assertSame(422, $this->statusCode(), json_encode($body));
        }

        self::assertSame([['foreign.cf.example', 'http://192.0.2.10:8000'], [null, 'http_status:404']], array_map(static fn (array $r) => [$r['hostname'] ?? null, $r['service']], $this->ingress()), 'no route was touched');
        self::assertCount(2, $this->lookup->remote[$zoneId] ?? [], 'only the two records of the customer');
        self::assertSame([], array_filter($this->lookup->calls, static fn (string $c) => str_starts_with($c, 'putTunnelConfiguration')));
    }

    public function testARecordThatAlreadyPointsToThisTunnelIsAdoptedNotRewritten(): void
    {
        $this->api('POST', "/dns/zones/{$this->zone['id']}/records", $this->owner, ['name' => 'adopted', 'type' => 'CNAME', 'value' => self::TARGET]);
        $callsBefore = count($this->lookup->calls);
        $plan = $this->api('POST', "/dns/tunnels/{$this->tunnel['id']}/hostnames", $this->operator, ['hostname' => 'adopted.cf.example']);
        self::assertSame('yes', $plan['steps'][0]['params']['existing']);
        $job = $this->assign('adopted.cf.example');
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame([], array_filter(array_slice($this->lookup->calls, $callsBefore), static fn (string $c) => str_starts_with($c, 'create') || str_starts_with($c, 'update')), 'the record is left as it is');
        self::assertSame(['ok', 'ok'], [$this->hostnameRow('adopted.cf.example')['dnsState'], $this->hostnameRow('adopted.cf.example')['ingressState']]);
    }

    public function testDnsAndRouteAreMonitoredSeparately(): void
    {
        $this->assign('shop.cf.example');
        // somebody removes the route in the Cloudflare dashboard; the DNS record is still there
        $this->lookup->tunnels[self::UUID]['config']['ingress'] = [['hostname' => 'foreign.cf.example', 'service' => 'http://192.0.2.10:8000'], ['service' => 'http_status:404']];
        $this->lookup->tunnels[self::UUID]['status'] = 'degraded';
        $job = $this->api('POST', '/dns/tunnels/sync', $this->operator);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $tunnel = $this->api('GET', '/dns/tunnels', $this->operator)['items'][0];
        self::assertSame('degraded', $tunnel['status']);
        $row = $tunnel['hostnames'][0];
        self::assertSame(['ok', 'missing'], [$row['dnsState'], $row['ingressState']]);

        $this->lookup->tunnels[self::UUID]['config']['ingress'] = [['hostname' => 'shop.cf.example', 'service' => 'http://other:1'], ['service' => 'http_status:404']];
        $this->api('POST', '/dns/tunnels/sync', $this->operator);
        self::assertSame('drift', $this->hostnameRow('shop.cf.example')['ingressState']);
    }

    public function testAFailedWriteLeavesAnErrorStateNotADuplicateAndCanBeUnassigned(): void
    {
        $this->lookup->failNext = 'dns.provider_rejected';
        $job = $this->assign('shop.cf.example');
        $job = $this->api('GET', '/jobs/'.$job['id'], $this->operator);
        self::assertSame(['failed', 'dns.provider_rejected'], [$job['status'], $job['error']['code']]);
        $row = $this->hostnameRow('shop.cf.example');
        self::assertSame(['error', 'error', 'dns.provider_rejected'], [$row['dnsState'], $row['ingressState'], $row['lastError']]);
        self::assertSame([], array_filter($this->lookup->calls, static fn (string $c) => str_starts_with($c, 'putTunnelConfiguration')), 'no route without the DNS record');

        $plan = $this->api('DELETE', "/dns/tunnels/{$this->tunnel['id']}/hostnames/{$row['id']}", $this->operator);
        self::assertSame([true, ['plan.dns_tunnel_unroute', 'plan.dns_tunnel_undns']], [$plan['destructive'], array_column($plan['steps'], 'key')]);
        $done = $this->api('DELETE', "/dns/tunnels/{$this->tunnel['id']}/hostnames/{$row['id']}", $this->operator, ['confirm' => true]);
        self::assertSame('succeeded', $done['status'], json_encode($done));
        self::assertNull($this->hostnameRow('shop.cf.example'));
    }

    public function testUnassigningRemovesOnlyOurRouteAndRecord(): void
    {
        $this->lookup->seed('cf.example', new ProviderRecord(null, 'shop.cf.example', 'TXT', 'foreign txt at the same name', 300));
        $this->assign('shop.cf.example');
        $zoneId = $this->lookup->zones['cf.example']->id;
        self::assertCount(2, $this->lookup->remote[$zoneId]);
        $row = $this->hostnameRow('shop.cf.example');
        $done = $this->api('DELETE', "/dns/tunnels/{$this->tunnel['id']}/hostnames/{$row['id']}", $this->operator, ['confirm' => true]);
        self::assertSame('succeeded', $done['status'], json_encode($done));
        self::assertSame(['foreign.cf.example', null], array_map(static fn (array $r) => $r['hostname'] ?? null, $this->ingress()), 'the foreign route and the catch-all stay');
        self::assertSame(['TXT'], array_map(static fn (ProviderRecord $r) => $r->type, array_values($this->lookup->remote[$zoneId])), 'only our CNAME is gone at the provider');
        self::assertSame([], $this->api('GET', "/dns/zones/{$this->zone['id']}/records?managedBy=ingress", $this->owner)['items']);
        $this->api('DELETE', "/dns/tunnels/{$this->tunnel['id']}/hostnames/{$row['id']}", $this->operator, ['confirm' => true]);
        self::assertSame(404, $this->statusCode());
    }

    public function testTheCnameOfATunnelIsAProtectedRecord(): void
    {
        $this->assign('shop.cf.example');
        $record = $this->api('GET', "/dns/zones/{$this->zone['id']}/records?managedBy=ingress", $this->owner)['items'][0];
        $this->api('DELETE', "/dns/zones/{$this->zone['id']}/records/{$record['id']}", $this->owner, ['confirm' => true]);
        $this->assertProblem(409, 'dns.record_protected');
    }
}
