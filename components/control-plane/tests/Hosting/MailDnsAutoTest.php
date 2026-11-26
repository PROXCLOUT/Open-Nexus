<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Hosting\Dns\ProviderRecord;
use App\Hosting\Mail\MailSpf;

/** Mail DNS set automatically in a Cloudflare zone of the account, SPF merged with a relay (Mailjet), tunnel-only servers, and never a call with an empty id. */
final class MailDnsAutoTest extends HostingTestCase
{
    private function publicAddress(?string $ipv4): void
    {
        $node = $this->api('GET', '/system/nodes', $this->operator)['items'][0];
        $this->api('PATCH', '/system/nodes/'.$node['id'], $this->operator, ['publicIPv4' => $ipv4]);
        self::assertSame(200, $this->statusCode());
    }

    /** @return array<string, mixed> */
    private function mailServer(bool $relay): array
    {
        $job = $this->api('POST', '/mail/servers', $this->operator, ['name' => 'Mail 1', 'type' => 'local-cell', 'hostname' => 'mail.pipercode.dev', 'isDefault' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $server = $this->api('GET', '/mail/servers/'.$job['resource']['id'], $this->operator);
        $relay && $this->api('PATCH', '/mail/servers/'.$server['id'], $this->operator, ['relay' => ['mode' => 'smarthost', 'host' => 'in-v3.mailjet.com', 'port' => 587, 'username' => 'u', 'password' => 'relay-secret']]);

        return $server;
    }

    /** @return array<string, mixed> */
    private function enable(string $domain = 'pipercode.dev'): array
    {
        $job = $this->api('POST', '/mail/domains', $this->owner, ['domain' => $domain, 'subscriptionId' => $this->subscription->getId()]);
        self::assertSame('succeeded', $job['status'], json_encode($job));

        return $this->api('GET', '/mail/domains/'.$job['resource']['id'], $this->owner);
    }

    /** @return list<ProviderRecord> */
    private function remote(string $name, string $type): array
    {
        $zone = $this->lookup->zones['pipercode.dev'];

        return array_values(array_filter($this->lookup->remote[$zone->id] ?? [], static fn (ProviderRecord $r) => $r->name === $name && $r->type === $type));
    }

    private function cloudflareWithMailjetSpf(): void
    {
        $this->api('POST', '/dns/providers', $this->operator, ['name' => 'CF', 'type' => 'cloudflare', 'apiToken' => 'cf-token-abcdef', 'accountId' => 'acc1']);
        $this->lookup->makeZone('pipercode.dev', 'active');
        $this->lookup->seed('pipercode.dev', new ProviderRecord(null, 'pipercode.dev', 'TXT', 'v=spf1 include:spf.mailjet.com ~all', 300));
    }

    public function testEnablingTheDomainTakesTheCloudflareZoneAndSetsEveryRecordWithOneMergedSpf(): void
    {
        $this->cloudflareWithMailjetSpf();
        $this->publicAddress('8.8.8.8');
        $this->mailServer(true);
        $domain = $this->enable();

        self::assertTrue($domain['dnsManaged'], json_encode($domain));
        $spf = $this->remote('pipercode.dev', 'TXT');
        self::assertCount(1, array_filter($spf, static fn (ProviderRecord $r) => str_starts_with($r->value, 'v=spf1')), 'never two SPF records');
        self::assertSame('v=spf1 include:spf.mailjet.com mx ip4:8.8.8.8 ~all', array_values(array_filter($spf, static fn (ProviderRecord $r) => str_starts_with($r->value, 'v=spf1')))[0]->value, 'the relay include stays, mx and the address are added');
        self::assertSame(['mail.pipercode.dev'], array_map(static fn (ProviderRecord $r) => $r->value, $this->remote('pipercode.dev', 'MX')));
        self::assertCount(1, $this->remote('_dmarc.pipercode.dev', 'TXT'));
        self::assertCount(1, $this->remote('nx1._domainkey.pipercode.dev', 'TXT'));
        self::assertSame('active', $domain['dkim']['status']);

        $zones = $this->api('GET', '/dns/zones', $this->owner)['items'];
        self::assertSame(['pipercode.dev'], array_column($zones, 'domain'), 'the zone was taken over into the subscription');
        $records = $this->api('GET', "/dns/zones/{$zones[0]['id']}/records?managedBy=mail&perPage=50", $this->owner)['items'];
        self::assertCount(4, $records);
        self::assertSame([true], array_values(array_unique(array_column($records, 'protected'))), 'protected against accidental deletion');
    }

    public function testPublishingAgainChangesNothingAndTheCheckAcceptsTheRelay(): void
    {
        $this->cloudflareWithMailjetSpf();
        $this->publicAddress('8.8.8.8');
        $this->mailServer(true);
        $domain = $this->enable();
        $writes = static fn (array $calls): int => count(array_filter($calls, static fn (string $c) => !str_starts_with($c, 'put')));
        $before = $writes($this->lookup->calls);

        $plan = $this->api('POST', "/mail/domains/{$domain['id']}/dns", $this->owner);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame(['unchanged'], array_values(array_unique(array_map(static fn (array $s) => $s['params']['action'], $plan['steps']))));
        $job = $this->api('POST', "/mail/domains/{$domain['id']}/dns", $this->owner, ['confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame($before, $writes($this->lookup->calls), 'a repeated run writes nothing: no duplicates');
        self::assertCount(1, array_filter($this->remote('pipercode.dev', 'TXT'), static fn (ProviderRecord $r) => str_starts_with($r->value, 'v=spf1')));

        // public DNS as Mailjet needs it: relay include only, no mx of ours — still valid when the mail goes through the relay
        $this->lookup->records['pipercode.dev|TXT'] = ['v=spf1 include:spf.mailjet.com ~all'];
        $this->lookup->records['nx1._domainkey.pipercode.dev|TXT'] = ['v=DKIM1; k=rsa; p=PUBKEY-nx1'];
        $this->lookup->records['_dmarc.pipercode.dev|TXT'] = ['v=DMARC1; p=none'];
        $this->lookup->records['pipercode.dev|MX'] = ['10 mail.pipercode.dev'];
        $check = $this->api('POST', "/mail/domains/{$domain['id']}/deliverability/check", $this->owner);
        self::assertSame('green', $check['status'], json_encode($check));
        self::assertSame('green', array_column($check['checks'], 'status', 'id')['spf']);
    }

    public function testAServerBehindOnlyATunnelGetsNoMxAndTheCheckSaysSoInsteadOfPlainRed(): void
    {
        $this->cloudflareWithMailjetSpf();
        $this->mailServer(true); // no public address on the node: reachable only through the Cloudflare Tunnel
        $domain = $this->enable();
        self::assertSame([], $this->remote('pipercode.dev', 'MX'), 'no MX to an unreachable host');
        $plan = $this->api('POST', "/mail/domains/{$domain['id']}/dns", $this->owner);
        self::assertContains('skipped_unreachable', array_map(static fn (array $s) => $s['params']['action'], $plan['steps']));

        $check = $this->api('POST', "/mail/domains/{$domain['id']}/deliverability/check", $this->owner);
        $mx = array_values(array_filter($check['checks'], static fn (array $c) => $c['id'] === 'mx'))[0];
        self::assertSame(['yellow', 'mail.incoming_unreachable', 'error_state.mail.incoming_unreachable.cause'], [$mx['status'], $mx['diagnosis']['state'], $mx['diagnosis']['causeKey']]);
        self::assertNull($mx['diagnosis']['nextStep']['call']);
    }

    public function testWithoutAManageableZoneTheRecordsAreOnlyListedAndNoCallHasAnEmptyId(): void
    {
        $this->mailServer(false);
        $domain = $this->enable('foreign.example');
        self::assertFalse($domain['dnsManaged']);
        $this->api('POST', "/mail/domains/{$domain['id']}/dns", $this->owner);
        $this->assertProblem(409, 'mail.dns_not_manageable');
        self::assertNotEmpty($domain['requiredDnsRecords']);

        $check = $this->api('POST', "/mail/domains/{$domain['id']}/deliverability/check", $this->owner);
        $diagnoses = array_filter(array_column($check['checks'], 'diagnosis'));
        self::assertNotEmpty($diagnoses);
        foreach ($diagnoses as $d) {
            self::assertNull($d['nextStep']['call'], $d['state'].' offers no call when nothing can be written');
        }
    }

    public function testWithAManageableZoneTheOneFixIsPublishAndNeverAnEmptyZoneId(): void
    {
        $this->cloudflareWithMailjetSpf();
        $this->publicAddress('8.8.8.8');
        $this->mailServer(false);
        $domain = $this->enable();
        $check = $this->api('POST', "/mail/domains/{$domain['id']}/deliverability/check", $this->owner);
        foreach (array_filter(array_column($check['checks'], 'diagnosis')) as $d) {
            if ($d['nextStep']['call'] !== null) {
                self::assertSame(['publishMailDomainDns', "/mail/domains/{$domain['id']}/dns"], [$d['nextStep']['call']['operationId'], $d['nextStep']['call']['path']]);
                self::assertStringNotContainsString('//', $d['nextStep']['call']['path']);
            }
        }
    }

    public function testSpfMergeKeepsIncludesAddsMissingPartsAndStaysWithinTenLookups(): void
    {
        self::assertSame('v=spf1 include:spf.mailjet.com mx ip4:1.2.3.4 ~all', MailSpf::merge('v=spf1 include:spf.mailjet.com ~all', ['mx', 'ip4:1.2.3.4', 'include:spf.mailjet.com'])['value']);
        self::assertSame('v=spf1 mx ip4:1.2.3.4 ~all', MailSpf::merge(null, ['mx', 'ip4:1.2.3.4'])['value']);
        self::assertSame('v=spf1 mx -all', MailSpf::merge('v=spf1 mx -all', ['mx'])['value'], 'an existing strict policy stays');
        $nine = 'v=spf1 '.implode(' ', array_map(static fn (int $i) => "include:i{$i}.example", range(1, 10))).' ~all';
        $merged = MailSpf::merge($nine, ['mx', 'ip4:1.2.3.4']);
        self::assertSame(10, $merged['lookups']);
        self::assertStringNotContainsString(' mx', $merged['value'], 'a lookup mechanism that would exceed ten is not added');
        self::assertStringContainsString('ip4:1.2.3.4', $merged['value'], 'ip4 costs no lookup');
        self::assertSame('include:spf.mailjet.com', MailSpf::relayInclude('in-v3.mailjet.com'));
        self::assertNull(MailSpf::relayInclude('smtp.unknown.example'));
        self::assertTrue(MailSpf::allows('v=spf1 include:spf.brevo.com ~all', false, 'include:spf.brevo.com'));
        self::assertFalse(MailSpf::allows('v=spf1 -all', true, null));
    }
}
