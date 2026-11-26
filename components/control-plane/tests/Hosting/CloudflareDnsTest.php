<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Hosting\Dns\CloudflareDns;
use App\Hosting\Dns\ProviderException;
use App\Hosting\Dns\ProviderRecord;
use App\Tests\Support\FakeCloudflareApi;
use PHPUnit\Framework\TestCase;

/** The Cloudflare client against a stateful fake of the API (pages, 429, 5xx, duplicates): never the network. */
final class CloudflareDnsTest extends TestCase
{
    private const TOKEN = 'cf-token-valid';
    private const UUID = '11111111-2222-3333-4444-555555555555';

    private FakeCloudflareApi $api;
    private CloudflareDns $cf;
    /** @var list<int> */
    private array $slept = [];

    protected function setUp(): void
    {
        $this->api = new FakeCloudflareApi();
        $this->slept = [];
        $this->cf = new CloudflareDns($this->api->client(), function (int $us): void {
            $this->slept[] = $us;
        });
    }

    public function testZonesAreReadPageByPageAndTheTokenOnlyTravelsInTheHeader(): void
    {
        foreach (['a.example', 'b.example', 'c.example', 'd.example', 'e.example'] as $name) {
            $this->api->addZone($name, $name === 'e.example' ? 'pending' : 'active');
        }
        $zones = $this->cf->zones('cloudflare', self::TOKEN, 'acc1');
        self::assertCount(5, $zones);
        self::assertSame(['a.example', 'b.example', 'c.example', 'd.example', 'e.example'], array_map(static fn ($z) => $z->name, $zones));
        self::assertSame('pending', $zones[4]->status);
        self::assertSame(['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'], $zones[0]->nameservers);
        self::assertSame(3, $this->api->count('GET', '#^/zones$#'), 'three pages of two');
        foreach ($this->api->log as $call) {
            self::assertSame(self::TOKEN, $call['auth']);
            self::assertStringNotContainsString(self::TOKEN, http_build_query($call['query']), 'never in the URL');
        }
    }

    public function testWrongTokenIsAnAuthFailureWithoutProviderText(): void
    {
        try {
            $this->cf->zones('cloudflare', 'wrong-token', null);
            self::fail('expected a failure');
        } catch (ProviderException $e) {
            self::assertSame('dns.provider_auth_failed', $e->getMessage());
            self::assertSame(10000, $e->providerCode);
            self::assertStringNotContainsString('wrong-token', $e->getMessage().$e->getTraceAsString());
            self::assertSame([], $this->slept, '403 is not retried');
        }
        $checks = $this->cf->verify('cloudflare', 'wrong-token', null);
        self::assertSame([false, 'dns.provider_auth_failed'], [$checks[0]['ok'], $checks[0]['code']]);
        self::assertTrue($this->cf->verify('cloudflare', self::TOKEN, 'acc1')[0]['ok']);
    }

    public function testRateLimitIsRetriedWithRetryAfterThenSucceeds(): void
    {
        $this->api->addZone('a.example');
        $this->api->queue = [429];
        $zone = $this->cf->findZone('cloudflare', self::TOKEN, 'a.example');
        self::assertSame('a.example', $zone?->name);
        self::assertSame([1_000_000], $this->slept, 'waited the Retry-After of one second');
        self::assertSame(2, $this->api->count('GET', '#^/zones$#'));
    }

    public function testServerErrorsAreRetriedWithBackoffAndThenGiveUp(): void
    {
        $this->api->queue = [502, 500, 503, 500];
        try {
            $this->cf->zones('cloudflare', self::TOKEN, null);
            self::fail('expected a failure');
        } catch (ProviderException $e) {
            self::assertSame('dns.provider_unreachable', $e->getMessage());
            self::assertTrue($e->retryable());
        }
        self::assertSame([500_000, 1_000_000, 2_000_000], $this->slept);
        self::assertCount(4, $this->api->log, 'the first try and three retries');
    }

    public function testPersistentRateLimitIsReportedAsSuch(): void
    {
        $this->api->queue = [429, 429, 429, 429];
        try {
            $this->cf->zones('cloudflare', self::TOKEN, null);
            self::fail('expected a failure');
        } catch (ProviderException $e) {
            self::assertSame('dns.provider_rate_limited', $e->getMessage());
            self::assertTrue($e->retryable());
        }
    }

    public function testTransportErrorsAreRetried(): void
    {
        $this->api->addZone('a.example');
        $this->api->queue = ['transport', 'transport'];
        self::assertSame('a.example', $this->cf->findZone('cloudflare', self::TOKEN, 'a.example')?->name);
        self::assertCount(2, $this->slept);
    }

    public function testRecordsOfAllTypesRoundTripAndTxtComesBackUnquoted(): void
    {
        $zone = $this->api->addZone('a.example');
        $id = $zone['id'];
        $in = [
            new ProviderRecord(null, 'a.example', 'A', '203.0.113.7', 300),
            new ProviderRecord(null, 'a.example', 'AAAA', '2001:db8::1', 300),
            new ProviderRecord(null, 'www.a.example', 'CNAME', 'a.example', 1, null, null, null, true),
            new ProviderRecord(null, 'a.example', 'MX', 'mail.a.example', 3600, 10),
            new ProviderRecord(null, 'a.example', 'TXT', 'v=spf1 mx -all', 3600, null, null, null, null, 'spf'),
            new ProviderRecord(null, '_sip._tcp.a.example', 'SRV', 'sip.a.example', 3600, 10, 5, 5060),
            new ProviderRecord(null, 'a.example', 'CAA', '0 issue "letsencrypt.org"', 3600),
        ];
        foreach ($in as $record) {
            $created = $this->cf->createRecord('cloudflare', self::TOKEN, $id, $record);
            self::assertNotNull($created->id);
            self::assertTrue($created->sameData($record), $record->type.': '.$created->key().' vs '.$record->key());
        }
        $listed = $this->cf->listRecords('cloudflare', self::TOKEN, $id, $unsupported);
        self::assertCount(7, $listed);
        $byType = [];
        foreach ($listed as $r) {
            $byType[$r->type] = $r;
        }
        self::assertSame('v=spf1 mx -all', $byType['TXT']->value, 'the quotes of Cloudflare are removed');
        self::assertSame('spf', $byType['TXT']->comment);
        self::assertTrue($byType['CNAME']->proxied);
        self::assertSame([10, 5, 5060, 'sip.a.example'], [$byType['SRV']->priority, $byType['SRV']->weight, $byType['SRV']->port, $byType['SRV']->value]);
        self::assertSame('0 issue "letsencrypt.org"', $byType['CAA']->value);
        self::assertSame(4, $this->api->count('GET', '#/dns_records$#'), 'seven records in pages of two');
    }

    public function testUnsupportedTypesAreCountedNotReturned(): void
    {
        $zone = $this->api->addZone('a.example');
        $this->api->addRecord($zone['id'], ['type' => 'HTTPS', 'name' => 'a.example', 'content' => '1 . alpn=h2']);
        $this->api->addRecord($zone['id'], ['type' => 'A', 'name' => 'a.example', 'content' => '203.0.113.1']);
        $records = $this->cf->listRecords('cloudflare', self::TOKEN, $zone['id'], $unsupported);
        self::assertCount(1, $records);
        self::assertSame(1, $unsupported);
    }

    public function testCreateIsIdempotentAndNeverDuplicatesOnRetry(): void
    {
        $zone = $this->api->addZone('a.example');
        $record = new ProviderRecord(null, 'a.example', 'A', '203.0.113.7', 300);
        $first = $this->cf->createRecord('cloudflare', self::TOKEN, $zone['id'], $record);
        $again = $this->cf->createRecord('cloudflare', self::TOKEN, $zone['id'], $record); // the job ran twice
        self::assertSame($first->id, $again->id);
        self::assertCount(1, $this->api->records[$zone['id']]);
    }

    public function testUpdateAndDeleteAndDeleteOfAGoneRecord(): void
    {
        $zone = $this->api->addZone('a.example');
        $created = $this->cf->createRecord('cloudflare', self::TOKEN, $zone['id'], new ProviderRecord(null, 'a.example', 'A', '203.0.113.7', 300));
        $updated = $this->cf->updateRecord('cloudflare', self::TOKEN, $zone['id'], (string) $created->id, new ProviderRecord(null, 'a.example', 'A', '203.0.113.8', 600, null, null, null, false, 'moved'));
        self::assertSame(['203.0.113.8', 600, 'moved'], [$updated->value, $updated->ttl, $updated->comment]);
        $this->cf->deleteRecord('cloudflare', self::TOKEN, $zone['id'], (string) $created->id);
        self::assertSame([], $this->api->records[$zone['id']]);
        $this->cf->deleteRecord('cloudflare', self::TOKEN, $zone['id'], (string) $created->id); // 404 = already gone: no error
        $this->addToAssertionCount(1);
    }

    public function testUnknownZoneIsZoneNotAtProvider(): void
    {
        self::assertNull($this->cf->findZone('cloudflare', self::TOKEN, 'nope.example'));
        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('dns.zone_not_at_provider');
        $this->cf->zone('cloudflare', self::TOKEN, 'z-unknown');
    }

    public function testZoneIsCreatedPendingWithItsNameservers(): void
    {
        $zone = $this->cf->createZone('cloudflare', self::TOKEN, 'acc1', 'New.Example');
        self::assertSame(['new.example', 'pending', ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'], 'acc1'], [$zone->name, $zone->status, $zone->nameservers, $zone->accountId]);
        $body = array_values(array_filter($this->api->log, static fn (array $c) => $c['method'] === 'POST'))[0]['body'];
        self::assertSame(['name' => 'new.example', 'account' => ['id' => 'acc1'], 'type' => 'full'], $body);
    }

    public function testSetRrsetsWritesNothingWhenNothingChangedAndOnlyTheDifference(): void
    {
        $zone = $this->api->addZone('a.example');
        $rrset = ['name' => '*.apps.a.example', 'type' => 'CNAME', 'ttl' => 300, 'records' => ['edge.a.example'], 'proxied' => true];
        $this->cf->setRrsets('cloudflare', self::TOKEN, 'a.example', [$rrset]);
        self::assertCount(1, $this->api->records[$zone['id']]);
        $writes = static fn (FakeCloudflareApi $a): int => count(array_filter($a->log, static fn (array $c) => in_array($c['method'], ['POST', 'PUT', 'DELETE'], true) && str_contains($c['path'], 'dns_records')));
        self::assertSame(1, $writes($this->api));

        $this->cf->setRrsets('cloudflare', self::TOKEN, 'a.example', [$rrset]); // identical: no write
        self::assertSame(1, $writes($this->api));

        $this->cf->setRrsets('cloudflare', self::TOKEN, 'a.example', [['records' => ['edge2.a.example']] + $rrset]); // new target: replaced
        $records = array_values($this->api->records[$zone['id']]);
        self::assertCount(1, $records);
        self::assertSame('edge2.a.example', $records[0]['content']);

        $this->cf->deleteRrsets('cloudflare', self::TOKEN, 'a.example', [['name' => '*.apps.a.example', 'type' => 'CNAME']]);
        self::assertSame([], $this->api->records[$zone['id']]);
    }

    public function testSetRrsetsOfAnUnknownZoneFailsWithTheZoneCode(): void
    {
        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('dns.zone_not_at_provider');
        $this->cf->setRrsets('cloudflare', self::TOKEN, 'nope.example', [['name' => 'x.nope.example', 'type' => 'A', 'ttl' => 300, 'records' => ['203.0.113.1']]]);
    }

    public function testTunnelsAndTheirConfigurationAreReadAndWrittenBackWithOtherKeysUntouched(): void
    {
        $this->api->addTunnel(self::UUID, 'edge');
        $this->api->addTunnel('00000000-0000-0000-0000-000000000009', 'gone', 'other-account');
        $tunnels = $this->cf->tunnels('cloudflare', self::TOKEN, 'acc1');
        self::assertSame([[self::UUID, 'edge', 'healthy']], array_map(static fn ($t) => [$t->id, $t->name, $t->status], $tunnels));

        $config = $this->cf->tunnelConfiguration('cloudflare', self::TOKEN, 'acc1', self::UUID);
        self::assertSame([['service' => 'http_status:404']], $config['ingress']);
        $config['ingress'] = [['hostname' => 'a.example', 'service' => 'http://127.0.0.1:18080'], ['service' => 'http_status:404']];
        $config['warp-routing'] = ['enabled' => false];
        $this->cf->putTunnelConfiguration('cloudflare', self::TOKEN, 'acc1', self::UUID, $config);
        self::assertSame($config, $this->cf->tunnelConfiguration('cloudflare', self::TOKEN, 'acc1', self::UUID));
        $put = array_values(array_filter($this->api->log, static fn (array $c) => $c['method'] === 'PUT'))[0];
        self::assertSame(['config' => $config], $put['body']);

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('dns.zone_not_at_provider');
        $this->cf->tunnelConfiguration('cloudflare', self::TOKEN, 'acc1', '00000000-0000-0000-0000-000000000009'); // another account's tunnel
    }
}
