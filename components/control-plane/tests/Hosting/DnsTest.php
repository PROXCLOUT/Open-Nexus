<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Nexusd\NexusdException;

final class DnsTest extends HostingTestCase
{
    public function testProviderIsOperatorOnlyAndTokenIsWriteOnly(): void
    {
        $this->api('GET', '/dns/providers', $this->owner);
        self::assertSame(403, $this->statusCode());

        $provider = $this->api('POST', '/dns/providers', $this->operator, ['name' => 'CF', 'type' => 'cloudflare', 'apiToken' => 'cf-secret-token-1234']);
        self::assertSame(201, $this->statusCode(), json_encode($provider));
        self::assertTrue($provider['apiTokenSet']);
        self::assertSame('cf-s', $provider['tokenPrefix']);
        self::assertStringNotContainsString('secret-token', json_encode($provider));
        self::assertStringNotContainsString('secret-token', $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('cf-secret-token-1234', json_encode($this->api('GET', '/dns/providers/'.$provider['id'], $this->operator)));

        $this->lookup->rejectedTokens['bad-token'] = 'dns.provider_auth_failed';
        $this->api('POST', '/dns/providers', $this->operator, ['name' => 'Bad', 'type' => 'cloudflare', 'apiToken' => 'bad-token']);
        $this->assertProblem(422, 'dns.provider_auth_failed');
        $this->api('POST', '/dns/providers', $this->operator, ['name' => 'CF', 'type' => 'manual']);
        $this->assertProblem(409, 'dnsprovider.exists');
    }

    public function testPowerDnsProviderCreatesTheDnsCellAndCanBeTested(): void
    {
        $provider = $this->powerDnsProvider();
        self::assertArrayHasKey('dns', $this->nexusd->hosting->platform);
        self::assertTrue($this->api('POST', "/dns/providers/{$provider['id']}/test", $this->operator)['ok']);
        $deleted = $this->api('DELETE', "/dns/providers/{$provider['id']}", $this->operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame('succeeded', $deleted['status']);
    }

    public function testZoneIsCreatedWithTemplateAndSystemRecordsAndProtectedOnesCannotBeEdited(): void
    {
        $zone = $this->zone();
        self::assertSame('in_sync', $zone['sync']['status']);
        self::assertArrayNotHasKey('nodes', $zone['sync'], 'customers never see the nodes');
        self::assertSame(['ns1.nexus.localhost', 'ns2.nexus.localhost'], $zone['nameservers']);
        self::assertArrayHasKey('alpha.example', $this->nexusd->hosting->zones);

        $records = $this->api('GET', "/dns/zones/{$zone['id']}/records?perPage=100", $this->owner);
        $byType = [];
        foreach ($records['items'] as $r) {
            $byType[$r['managedBy']][] = $r['type'].' '.$r['name'];
            self::assertSame('applied', $r['state']);
        }
        self::assertSame(['NS alpha.example', 'NS alpha.example'], $byType['system']);
        self::assertContains('CNAME www.alpha.example', $byType['template']);

        $ns = $records['items'][array_search('system', array_column($records['items'], 'managedBy'), true)];
        self::assertTrue($ns['protected']);
        $this->api('PATCH', "/dns/zones/{$zone['id']}/records/{$ns['id']}", $this->owner, ['value' => 'ns9.evil.example', 'acknowledgeProtected' => true]);
        $this->assertProblem(409, 'dns.record_protected');
        $this->api('DELETE', "/dns/zones/{$zone['id']}/records/{$ns['id']}", $this->owner, ['confirm' => true, 'acknowledgeProtected' => true]);
        $this->assertProblem(409, 'dns.record_protected');
        self::assertSame(1, $this->api('GET', "/dns/zones/{$zone['id']}/records?protected=true&type=NS&perPage=1", $this->owner)['perPage']);
    }

    public function testRecordsAreValidatedConflictsAreRefusedAndChangesGoToNexusd(): void
    {
        $zone = $this->zone(template: false);
        $path = "/dns/zones/{$zone['id']}/records";
        $a = $this->api('POST', $path, $this->owner, ['name' => 'shop', 'type' => 'A', 'value' => '203.0.113.9', 'ttl' => 300]);
        self::assertSame(201, $this->statusCode(), json_encode($a));
        self::assertSame(['shop.alpha.example', 'applied'], [$a['name'], $a['state']]);
        self::assertSame(['203.0.113.9'], $this->nexusd->hosting->zones['alpha.example']['rrsets']['shop.alpha.example|A']['records']);

        $this->api('POST', $path, $this->owner, ['name' => 'shop', 'type' => 'A', 'value' => 'not-an-ip']);
        $this->assertProblem(422, 'dns.record_invalid');
        $this->api('POST', $path, $this->owner, ['name' => 'shop', 'type' => 'CNAME', 'value' => 'other']);
        $this->assertProblem(409, 'dns.record_conflict');
        $this->api('POST', $path, $this->owner, ['name' => '@', 'type' => 'CNAME', 'value' => 'other']);
        $this->assertProblem(409, 'dns.record_conflict');
        $this->api('POST', $path, $this->owner, ['name' => 'shop', 'type' => 'A', 'value' => '203.0.113.9']);
        $this->assertProblem(409, 'dns.record_conflict');
        $this->api('POST', $path, $this->owner, ['name' => 'evil.other.example.', 'type' => 'A', 'value' => '203.0.113.1']);
        $this->assertProblem(422, 'dns.record_invalid');
        $this->api('POST', $path, $this->owner, ['name' => 'x', 'type' => 'A', 'value' => '203.0.113.1', 'proxied' => true]);
        $this->assertProblem(422, 'dns.record_invalid');
        $this->api('POST', $path, $this->owner, ['name' => '@', 'type' => 'MX', 'value' => 'mail']);
        $this->assertProblem(422, 'dns.record_invalid');
        $mx = $this->api('POST', $path, $this->owner, ['name' => '@', 'type' => 'MX', 'value' => 'mail', 'priority' => 10]);
        self::assertSame(['10 mail.alpha.example.'], $this->nexusd->hosting->zones['alpha.example']['rrsets']['alpha.example|MX']['records']);

        $this->api('PATCH', "$path/{$a['id']}", $this->owner, ['value' => '203.0.113.10']);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['203.0.113.10'], $this->nexusd->hosting->zones['alpha.example']['rrsets']['shop.alpha.example|A']['records']);
        $plan = $this->api('DELETE', "$path/{$a['id']}", $this->owner);
        self::assertSame(200, $this->statusCode());
        self::assertTrue($plan['destructive']);
        $this->api('DELETE', "$path/{$a['id']}", $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertArrayNotHasKey('shop.alpha.example|A', $this->nexusd->hosting->zones['alpha.example']['rrsets']);
        $this->api('GET', "$path/{$mx['id']}", $this->owner);
        self::assertSame(200, $this->statusCode());
    }

    public function testRecordFailsAsAJobWhenNexusdFails(): void
    {
        $zone = $this->zone(template: false);
        $this->nexusd->failures['dns.record.set'] = new NexusdException('dns.record_invalid', 400);
        $record = $this->api('POST', "/dns/zones/{$zone['id']}/records", $this->owner, ['name' => 'a', 'type' => 'A', 'value' => '203.0.113.1']);
        self::assertSame(201, $this->statusCode());
        self::assertSame('failed', $record['state']);
        $job = $this->api('GET', '/jobs/'.$record['jobId'], $this->owner);
        self::assertSame('failed', $job['status']);
        self::assertSame('dns.record_invalid', $job['error']['code'] ?? null);
    }

    public function testImportAndExportBind(): void
    {
        $zone = $this->zone(template: false);
        $text = "\$ORIGIN alpha.example.\n\$TTL 1h\n@ IN SOA ns1 hostmaster 1 2 3 4 5\n@ IN NS ns1.nexus.localhost.\n@ 300 IN A 203.0.113.5\nwww IN CNAME @\n@ IN MX 10 mail\n@ IN TXT \"v=spf1 mx\" \"~all\"\n_sip._tcp IN SRV 1 2 5060 sip\n";
        $plan = $this->api('POST', "/dns/zones/{$zone['id']}/import", $this->owner, ['text' => $text]);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame(5, $plan['steps'][0]['params']['count']);
        $this->api('POST', "/dns/zones/{$zone['id']}/import", $this->owner, ['text' => $text, 'confirm' => true]);
        self::assertSame(202, $this->statusCode());
        $rrsets = $this->nexusd->hosting->zones['alpha.example']['rrsets'];
        self::assertSame(['203.0.113.5'], $rrsets['alpha.example|A']['records']);
        self::assertSame(300, $rrsets['alpha.example|A']['ttl']);
        self::assertSame(['"v=spf1 mx~all"'], $rrsets['alpha.example|TXT']['records']);
        self::assertSame(['1 2 5060 sip.alpha.example.'], $rrsets['_sip._tcp.alpha.example|SRV']['records']);

        $this->api('POST', "/dns/zones/{$zone['id']}/import", $this->owner, ['text' => "@ IN BOGUS x\n"]);
        $this->assertProblem(422, 'dns.import_invalid');
        $this->client->request('GET', "/api/v1/dns/zones/{$zone['id']}/export", server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->login($this->owner)]);
        $body = $this->client->getResponse()->getContent();
        self::assertStringContainsString('text/plain', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringContainsString("www.alpha.example. 3600 IN CNAME alpha.example.\n", $body);
        self::assertStringContainsString('alpha.example. 300 IN A 203.0.113.5', $body);
    }

    public function testCheckComparesDelegationAndIsRateLimited(): void
    {
        $zone = $this->zone();
        $this->lookup->ns['alpha.example'] = ['ns1.registrar.example'];
        $check = $this->api('POST', "/dns/zones/{$zone['id']}/check", $this->owner);
        self::assertSame(200, $this->statusCode(), json_encode($check));
        self::assertSame('mismatch', $check['delegation']['status']);
        self::assertSame('dns.delegation_mismatch', $check['diagnosis']['state']);
        $this->api('POST', "/dns/zones/{$zone['id']}/check", $this->owner);
        $this->assertProblem(429, 'dns.check_rate_limited');
        self::assertSame('mismatch', $this->api('GET', "/dns/zones/{$zone['id']}", $this->owner)['delegation']['status']);
    }

    public function testDnssecAndSyncAndDelete(): void
    {
        $zone = $this->zone();
        $this->api('PATCH', "/dns/zones/{$zone['id']}", $this->owner, ['dnssec' => true]);
        self::assertSame(202, $this->statusCode());
        $on = $this->api('GET', "/dns/zones/{$zone['id']}", $this->owner);
        self::assertSame(['enabled' => true, 'status' => 'pending_ds'], array_intersect_key($on['dnssec'], ['enabled' => 1, 'status' => 1]));
        self::assertCount(1, $on['dnssec']['dsRecords']);
        $this->api('PATCH', "/dns/zones/{$zone['id']}", $this->owner, ['dnssec' => false]);
        self::assertSame(202, $this->statusCode());

        $before = $this->nexusd->count('dns.record.set');
        $this->api('POST', "/dns/zones/{$zone['id']}/sync", $this->owner);
        self::assertSame(202, $this->statusCode());
        self::assertGreaterThan($before, $this->nexusd->count('dns.record.set'));

        $plan = $this->api('DELETE', "/dns/zones/{$zone['id']}", $this->owner);
        self::assertSame(200, $this->statusCode());
        self::assertTrue($plan['destructive']);
        $this->api('DELETE', "/dns/zones/{$zone['id']}", $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertArrayNotHasKey('alpha.example', $this->nexusd->hosting->zones);
        $this->api('GET', "/dns/zones/{$zone['id']}", $this->owner);
        self::assertSame(404, $this->statusCode());
    }

    public function testApplyTemplateOnlyAddsWhatIsMissing(): void
    {
        $zone = $this->zone(template: false);
        $plan = $this->api('POST', "/dns/zones/{$zone['id']}/apply-template", $this->owner);
        self::assertSame('plan.dns_template_would_add', $plan['steps'][0]['key']);
        $this->api('POST', "/dns/zones/{$zone['id']}/apply-template", $this->owner, ['confirm' => true]);
        $again = $this->api('POST', "/dns/zones/{$zone['id']}/apply-template", $this->owner);
        self::assertSame('plan.dns_template_skipped', $again['steps'][0]['key']);
    }

    public function testCustomersNeverSeeForeignZones(): void
    {
        $zone = $this->zone();
        $record = $this->api('GET', "/dns/zones/{$zone['id']}/records", $this->owner)['items'][0];
        self::assertSame([], $this->api('GET', '/dns/zones', $this->other)['items']);
        foreach ([['GET', "/dns/zones/{$zone['id']}"], ['GET', "/dns/zones/{$zone['id']}/records"], ['GET', "/dns/zones/{$zone['id']}/records/{$record['id']}"], ['GET', "/dns/zones/{$zone['id']}/export"], ['POST', "/dns/zones/{$zone['id']}/check"], ['POST', "/dns/zones/{$zone['id']}/sync"]] as [$method, $path]) {
            $this->api($method, $path, $this->other);
            self::assertSame(404, $this->statusCode(), "$method $path");
        }
        $this->api('POST', '/dns/zones', $this->other, ['domain' => 'x.example', 'subscriptionId' => $this->subscription->getId()]);
        self::assertSame(404, $this->statusCode(), 'foreign subscription');
        $this->api('POST', '/dns/zones', $this->owner, ['domain' => 'alpha.example', 'subscriptionId' => $this->subscription->getId()]);
        $this->assertProblem(409, 'dns.zone_exists');
        $this->api('POST', '/dns/zones', $this->owner, ['domain' => 'x.nexus.localhost', 'subscriptionId' => $this->subscription->getId()]);
        $this->assertProblem(422, 'dns.domain_invalid');
    }

    public function testCloudflareZoneWritesThroughTheApiAndNeverThroughNexusd(): void
    {
        $this->api('POST', '/dns/providers', $this->operator, ['name' => 'CF', 'type' => 'cloudflare', 'apiToken' => 'cf-token-abcdef', 'isDefault' => true]);
        $job = $this->api('POST', '/dns/zones', $this->owner, ['domain' => 'cf.example', 'subscriptionId' => $this->subscription->getId()]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $zone = $this->api('GET', '/dns/zones/'.$job['resource']['id'], $this->owner);
        self::assertSame(['external', 'not_applicable'], [$zone['delegation']['status'], $zone['sync']['status']]);
        self::assertSame(0, $this->nexusd->count('dns.zone.set'));
        self::assertNotEmpty($this->lookup->written['cf.example']);
        $record = $this->api('POST', "/dns/zones/{$zone['id']}/records", $this->owner, ['name' => 'app', 'type' => 'A', 'value' => '203.0.113.7', 'proxied' => true]);
        self::assertSame([201, true], [$this->statusCode(), $record['proxied']]);
    }
}
