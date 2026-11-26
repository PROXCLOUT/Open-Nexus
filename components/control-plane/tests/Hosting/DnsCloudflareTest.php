<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Entity\DnsRecord;
use App\Entity\DnsZone;
use App\Hosting\Dns\ProviderRecord;
use App\Hosting\Dns\ZoneRecords;

/** ADR-0025 phase 1: Cloudflare as provider behind the existing DNS module (zones by id, import, reconcile, drift, snapshots), against the in-memory provider fake. */
final class DnsCloudflareTest extends HostingTestCase
{
    /** @return array<string, mixed> */
    private function cfProvider(?string $accountId = 'acc1'): array
    {
        $provider = $this->api('POST', '/dns/providers', $this->operator, ['name' => 'CF', 'type' => 'cloudflare', 'apiToken' => 'cf-token-abcdef', 'accountId' => $accountId, 'isDefault' => true]);
        self::assertSame(201, $this->statusCode(), json_encode($provider));

        return $provider;
    }

    /** @return array<string, mixed> */
    private function cfZone(string $domain = 'cf.example'): array
    {
        $job = $this->api('POST', '/dns/zones', $this->owner, ['domain' => $domain, 'subscriptionId' => $this->subscription->getId(), 'applyTemplate' => false]);
        self::assertSame('succeeded', $job['status'], json_encode($job));

        return $this->api('GET', '/dns/zones/'.$job['resource']['id'], $this->owner);
    }

    private function record(string $zoneId, string $name, string $type, string $value, array $more = []): array
    {
        $r = $this->api('POST', "/dns/zones/{$zoneId}/records", $this->owner, ['name' => $name, 'type' => $type, 'value' => $value, 'ttl' => 300] + $more);
        self::assertSame(201, $this->statusCode(), json_encode($r));

        return $this->api('GET', "/dns/zones/{$zoneId}/records/{$r['id']}", $this->owner);
    }

    public function testZonesOfTheAccountAreListedAndImportedWithTheirRecordsAsExternalWithoutWriting(): void
    {
        $provider = $this->cfProvider();
        $zone = $this->lookup->makeZone('shop.example', 'active');
        $this->lookup->seed('shop.example', new ProviderRecord(null, 'shop.example', 'A', '203.0.113.5', 300));
        $this->lookup->seed('shop.example', new ProviderRecord(null, 'shop.example', 'TXT', 'google-site-verification=abc', 3600));
        $this->lookup->seed('shop.example', new ProviderRecord(null, 'shop.example', 'MX', 'mail.shop.example', 3600, 10));
        $this->lookup->makeZone('other.example', 'pending');

        $list = $this->api('GET', "/dns/providers/{$provider['id']}/zones", $this->operator);
        self::assertSame(2, $list['total']);
        self::assertSame([['shop.example', 'active', false], ['other.example', 'pending', false]], array_map(static fn (array $z) => [$z['name'], $z['status'], $z['imported']], $list['items']));
        $this->api('GET', "/dns/providers/{$provider['id']}/zones", $this->owner);
        self::assertSame(403, $this->statusCode(), 'operators only');

        $job = $this->api('POST', "/dns/providers/{$provider['id']}/zones", $this->operator, ['providerZoneId' => $zone->id, 'subscriptionId' => $this->subscription->getId()]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame(3, $job['result']['imported']);
        self::assertSame([], $this->lookup->calls, 'taking a zone over writes nothing');

        $imported = $this->api('GET', '/dns/zones/'.$job['resource']['id'], $this->operator);
        self::assertSame([$zone->id, 'active', 'shop.example', 'in_sync', 'external'], [$imported['providerZoneId'], $imported['providerStatus'], $imported['domain'], $imported['sync']['status'], $imported['delegation']['status']]);
        $records = $this->api('GET', "/dns/zones/{$imported['id']}/records?perPage=50", $this->owner)['items'];
        self::assertSame(['external'], array_values(array_unique(array_column($records, 'origin'))));
        self::assertSame([false, true], [$records[0]['syncEnabled'], $records[0]['isCustom']], 'taken over records are left alone by templates');
        self::assertNull($records[0]['providerRecordId'], 'the provider id is only for operators');
        self::assertNull($this->api('GET', "/dns/zones/{$imported['id']}", $this->owner)['providerZoneId']);

        self::assertTrue($this->api('GET', "/dns/providers/{$provider['id']}/zones", $this->operator)['items'][0]['imported']);
        $this->api('POST', "/dns/providers/{$provider['id']}/zones", $this->operator, ['providerZoneId' => $zone->id, 'subscriptionId' => $this->subscription->getId()]);
        $this->assertProblem(409, 'dns.zone_exists');
        $this->api('GET', "/dns/zones/{$imported['id']}", $this->other);
        self::assertSame(404, $this->statusCode());
    }

    public function testImportOfAnUnknownZoneIdAndOfAProviderWithoutApi(): void
    {
        $provider = $this->cfProvider();
        $this->api('POST', "/dns/providers/{$provider['id']}/zones", $this->operator, ['providerZoneId' => 'z-unknown', 'subscriptionId' => $this->subscription->getId()]);
        $this->assertProblem(422, 'dns.zone_not_at_provider');
        $manual = $this->api('POST', '/dns/providers', $this->operator, ['name' => 'Manual', 'type' => 'manual']);
        $this->api('GET', "/dns/providers/{$manual['id']}/zones", $this->operator);
        $this->assertProblem(422, 'dns.provider_unsupported');
    }

    public function testAMissingZoneIsCreatedInTheAccountAndShowsTheNameserversToSet(): void
    {
        $this->cfProvider('acc1');
        $this->lookup->autoCreateZones = false;
        $zone = $this->cfZone('new.example');
        self::assertContains('createZone new.example', $this->lookup->calls);
        self::assertSame(['pending', 'pending'], [$zone['providerStatus'], $zone['delegation']['status']], 'active at the provider is not the delegation at the registrar');
        self::assertSame(['ada.ns.cloudflare.example', 'bob.ns.cloudflare.example'], $zone['nameservers']);
        self::assertSame([], $this->api('GET', "/dns/zones/{$zone['id']}/records", $this->owner)['items'], 'no NS records of ours at the provider');
    }

    public function testWithoutAnAccountAMissingZoneIsNotCreated(): void
    {
        $this->cfProvider(null);
        $this->lookup->autoCreateZones = false;
        $job = $this->api('POST', '/dns/zones', $this->owner, ['domain' => 'new.example', 'subscriptionId' => $this->subscription->getId()]);
        self::assertSame(['failed', 'dns.zone_not_at_provider'], [$job['status'], $job['error']['code']]);
        self::assertNotContains('createZone new.example', $this->lookup->calls);
    }

    public function testReconcileFlagsDriftNeverOverwritesAndTheOperatorResolvesEachRecord(): void
    {
        $this->cfProvider();
        $zone = $this->cfZone();
        $app = $this->record($zone['id'], 'app', 'A', '203.0.113.9');
        self::assertSame(['applied', null], [$app['state'], $app['drift']]);
        self::assertContains('create app.cf.example|A', $this->lookup->calls);
        $zoneId = $this->lookup->zones['cf.example']->id;
        [$remoteId, $remote] = [array_key_first($this->lookup->remote[$zoneId]), array_values($this->lookup->remote[$zoneId])[0]];

        // someone changes the record in the Cloudflare dashboard, and adds another one there
        $this->lookup->remote[$zoneId][$remoteId] = new ProviderRecord($remoteId, $remote->name, 'A', '198.51.100.9', 300);
        $this->lookup->seed('cf.example', new ProviderRecord(null, 'manual.cf.example', 'TXT', 'by hand', 300));
        $before = $this->lookup->calls;

        $job = $this->api('POST', "/dns/zones/{$zone['id']}/reconcile", $this->owner);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame([1, 1], [$job['result']['drift'], $job['result']['imported']]);
        self::assertSame($before, $this->lookup->calls, 'reconcile writes nothing to the provider');
        self::assertSame('198.51.100.9', $this->lookup->remote[$zoneId][$remoteId]->value, 'the foreign change stays');
        $app = $this->api('GET', "/dns/zones/{$zone['id']}/records/{$app['id']}", $this->owner);
        self::assertSame(['changed', '203.0.113.9'], [$app['drift'], $app['value']]);
        $zoneNow = $this->api('GET', "/dns/zones/{$zone['id']}", $this->owner);
        self::assertSame(['drift', 1], [$zoneNow['sync']['status'], $zoneNow['driftCount']]);
        self::assertNotNull($zoneNow['lastReconciledAt']);
        $external = $this->api('GET', "/dns/zones/{$zone['id']}/records?managedBy=external", $this->owner)['items'];
        self::assertSame(['manual.cf.example'], array_column($external, 'name'));

        $drift = $this->api('GET', "/dns/zones/{$zone['id']}/drift", $this->owner);
        self::assertSame([['app.cf.example', '203.0.113.9', '198.51.100.9']], array_map(static fn (array $d) => [$d['name'], $d['local'], $d['provider']], $drift['different']));
        self::assertSame([[], []], [$drift['onlyAtProvider'], $drift['onlyLocal']]);

        // editing the record while it drifts is refused? no: an edit is a local change that wins on the next write; adopting keeps the provider value
        $job = $this->api('POST', "/dns/zones/{$zone['id']}/records/{$app['id']}/resolve", $this->owner, ['action' => 'adopt']);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $app = $this->api('GET', "/dns/zones/{$zone['id']}/records/{$app['id']}", $this->owner);
        self::assertSame(['198.51.100.9', null], [$app['value'], $app['drift']]);
        $this->api('POST', "/dns/zones/{$zone['id']}/records/{$app['id']}/resolve", $this->owner, ['action' => 'adopt']);
        $this->assertProblem(409, 'dns.no_drift');

        // the record vanishes at the provider: reported as missing, not silently re-created; overwrite restores it
        unset($this->lookup->remote[$zoneId][$remoteId]);
        $this->api('POST', "/dns/zones/{$zone['id']}/reconcile", $this->owner);
        self::assertSame('missing', $this->api('GET', "/dns/zones/{$zone['id']}/records/{$app['id']}", $this->owner)['drift']);
        self::assertSame($before, $this->lookup->calls);
        $job = $this->api('POST', "/dns/zones/{$zone['id']}/records/{$app['id']}/resolve", $this->owner, ['action' => 'overwrite']);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertContains('create app.cf.example|A', array_slice($this->lookup->calls, count($before)));
        self::assertNull($this->api('GET', "/dns/zones/{$zone['id']}/records/{$app['id']}", $this->owner)['drift']);
        self::assertSame('in_sync', $this->api('GET', "/dns/zones/{$zone['id']}", $this->owner)['sync']['status']);
    }

    public function testReconcileIsRefusedForTheOwnPowerDns(): void
    {
        $zone = $this->zone();
        $this->api('POST', "/dns/zones/{$zone['id']}/reconcile", $this->owner);
        $this->assertProblem(409, 'dns.reconcile_unsupported');
        $this->api('GET', "/dns/zones/{$zone['id']}/drift", $this->owner);
        $this->assertProblem(409, 'dns.reconcile_unsupported');
    }

    public function testForeignRecordsOfTheSameNameAreNeverDeletedAndARerunDoesNotDuplicate(): void
    {
        $this->cfProvider();
        $zone = $this->cfZone();
        $zoneId = $this->lookup->zones['cf.example']->id;
        $this->lookup->seed('cf.example', new ProviderRecord(null, 'www.cf.example', 'TXT', 'foreign', 300));
        $ours = $this->record($zone['id'], 'www', 'TXT', 'ours');
        self::assertCount(2, $this->lookup->remote[$zoneId]);

        // a job that ran twice (the first answer got lost): the record is found by its data, not created again
        $stored = $this->em->find(DnsRecord::class, $ours['id']);
        $stored->unlink();
        $stored->requeue();
        $this->em->flush();
        static::getContainer()->get(ZoneRecords::class)->push($this->em->find(DnsZone::class, $zone['id']), [['www.cf.example', 'TXT']]);
        self::assertCount(2, $this->lookup->remote[$zoneId], 'no duplicate');
        self::assertCount(1, array_filter($this->lookup->calls, static fn (string $c) => $c === 'create www.cf.example|TXT'));

        $job = $this->api('DELETE', "/dns/zones/{$zone['id']}/records/{$ours['id']}", $this->owner, ['confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame(['foreign'], array_map(static fn (ProviderRecord $r) => $r->value, array_values($this->lookup->remote[$zoneId])), 'only our record was deleted');
    }

    public function testProviderErrorsAreCodesWithoutProviderTextAndTheZoneRemembersThem(): void
    {
        $this->cfProvider();
        $zone = $this->cfZone();
        $this->lookup->failNext = 'dns.provider_rejected';
        $r = $this->api('POST', "/dns/zones/{$zone['id']}/records", $this->owner, ['name' => 'bad', 'type' => 'A', 'value' => '203.0.113.9']);
        self::assertSame(201, $this->statusCode());
        $job = $this->api('GET', '/jobs/'.$this->em->find(DnsRecord::class, $r['id'])->toArray()['jobId'], $this->owner);
        self::assertSame(['failed', 'dns.provider_rejected'], [$job['status'], $job['error']['code']]);
        self::assertSame('failed', $this->api('GET', "/dns/zones/{$zone['id']}/records/{$r['id']}", $this->owner)['state']);
        self::assertSame('dns.provider_rejected', $this->api('GET', "/dns/zones/{$zone['id']}", $this->owner)['lastSyncError']);
        self::assertStringNotContainsString('cf-token', $this->client->getResponse()->getContent());

        $ok = $this->record($zone['id'], 'good', 'A', '203.0.113.10');
        self::assertSame('applied', $ok['state']);
        self::assertNull($this->api('GET', "/dns/zones/{$zone['id']}", $this->owner)['lastSyncError'], 'a successful write clears it');
    }

    public function testLockedRecordsChangeOnlyByOperatorsAndSyncCanBeSwitchedOffByAnyone(): void
    {
        $zone = $this->zone(template: false);
        $record = $this->record($zone['id'], 'shop', 'A', '203.0.113.9');
        self::assertSame([true, false, 'user'], [$record['isCustom'], $record['isLocked'], $record['origin']]);

        $this->api('PATCH', "/dns/zones/{$zone['id']}/records/{$record['id']}", $this->owner, ['isLocked' => true]);
        self::assertSame(403, $this->statusCode(), 'customers cannot lock');
        $locked = $this->api('PATCH', "/dns/zones/{$zone['id']}/records/{$record['id']}", $this->operator, ['isLocked' => true, 'syncEnabled' => false]);
        self::assertSame([true, false], [$locked['isLocked'], $locked['syncEnabled']]);
        $this->api('PATCH', "/dns/zones/{$zone['id']}/records/{$record['id']}", $this->owner, ['ttl' => 600]);
        $this->assertProblem(409, 'dns.record_locked');
        $this->api('DELETE', "/dns/zones/{$zone['id']}/records/{$record['id']}", $this->owner, ['confirm' => true]);
        $this->assertProblem(409, 'dns.record_locked');
        self::assertSame(600, $this->api('PATCH', "/dns/zones/{$zone['id']}/records/{$record['id']}", $this->operator, ['ttl' => 600])['ttl']);
        $unlocked = $this->api('PATCH', "/dns/zones/{$zone['id']}/records/{$record['id']}", $this->operator, ['isLocked' => false]);
        self::assertSame(false, $unlocked['isLocked']);
        self::assertTrue($this->api('PATCH', "/dns/zones/{$zone['id']}/records/{$record['id']}", $this->owner, ['syncEnabled' => true])['syncEnabled']);
    }

    public function testSnapshotsAreTakenBeforeAReplaceImportAndCanBeRestored(): void
    {
        $zone = $this->zone(template: false);
        $this->record($zone['id'], 'a', 'A', '203.0.113.1');
        $this->record($zone['id'], 'b', 'A', '203.0.113.2');
        $text = "\$ORIGIN alpha.example.\nc 300 IN A 203.0.113.3\n";
        $plan = $this->api('POST', "/dns/zones/{$zone['id']}/import", $this->owner, ['text' => $text, 'mode' => 'replace']);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        $job = $this->api('POST', "/dns/zones/{$zone['id']}/import", $this->owner, ['text' => $text, 'mode' => 'replace', 'confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $names = static fn (array $r) => array_values(array_filter(array_column($r['items'], 'name'), static fn (string $n) => str_starts_with($n, 'a.') || str_starts_with($n, 'b.') || str_starts_with($n, 'c.')));
        self::assertSame(['c.alpha.example'], $names($this->api('GET', "/dns/zones/{$zone['id']}/records?perPage=50", $this->owner)));

        $snapshots = $this->api('GET', "/dns/zones/{$zone['id']}/snapshots", $this->owner);
        self::assertSame(1, $snapshots['total']);
        self::assertSame(['import_replace', 4], [$snapshots['items'][0]['reason'], $snapshots['items'][0]['recordCount']], 'two NS of the zone and two records');
        $this->api('GET', "/dns/zones/{$zone['id']}/snapshots", $this->other);
        self::assertSame(404, $this->statusCode());

        $path = "/dns/zones/{$zone['id']}/snapshots/{$snapshots['items'][0]['id']}/restore";
        $plan = $this->api('POST', $path, $this->owner);
        self::assertSame(['plan.dns_restore_summary', ['add' => 2, 'update' => 0, 'remove' => 1]], [$plan['steps'][0]['key'], $plan['steps'][0]['params']]);
        $job = $this->api('POST', $path, $this->owner, ['confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame(['a.alpha.example', 'b.alpha.example'], $names($this->api('GET', "/dns/zones/{$zone['id']}/records?perPage=50", $this->owner)));
        self::assertSame(2, $this->api('GET', "/dns/zones/{$zone['id']}/snapshots", $this->owner)['total'], 'restoring took a snapshot of its own');
        self::assertArrayHasKey('203.0.113.1', array_flip(array_column($this->api('GET', "/dns/zones/{$zone['id']}/records?type=A&perPage=50", $this->owner)['items'], 'value')));
    }
}
