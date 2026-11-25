<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Entity\Node;
use App\Entity\AuditEvent;
use App\Hosting\Mail\MailRelayTester;
use App\Node\PublicAddress;
use App\Domain\DnsTarget;

/** Public addresses of a server (for mail and DNS), their use in DNS records and the outbound relay (Smarthost). */
final class PublicAddressTest extends HostingTestCase
{
    private function node(): array
    {
        $nodes = $this->api('GET', '/system/nodes', $this->operator)['items'];

        return $nodes[0];
    }

    /** @return list<array<string, mixed>> */
    private function events(string $action): array
    {
        return array_values(array_filter(array_map(static fn (AuditEvent $e) => $e->toArray(), $this->em->getRepository(AuditEvent::class)->findAll()), static fn (array $e) => ($e['action'] ?? null) === $action));
    }

    private function mailServer(string $hostname = 'mail.nexus-host.example'): array
    {
        $job = $this->api('POST', '/mail/servers', $this->operator, ['name' => 'Mail 1', 'type' => 'local-cell', 'hostname' => $hostname, 'isDefault' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));

        return $this->api('GET', '/mail/servers/'.$job['resource']['id'], $this->operator);
    }

    /** @return list<array{string, bool}> */
    private static function addresses(): array
    {
        return [['203.0.113.7', false], ['198.51.100.2', false], ['8.8.8.8', true], ['10.0.0.1', false], ['192.168.1.5', false], ['127.0.0.1', false], ['169.254.1.1', false], ['100.64.0.9', false], ['0.0.0.0', false], ['256.1.1.1', false], ['93.184.216.34', true]];
    }

    public function testIPv4IsPublicOnly(): void
    {
        foreach (self::addresses() as [$ip, $public]) {
            self::assertSame($public, PublicAddress::isPublicIPv4($ip), $ip);
        }
        foreach ([['2606:4700:4700::1111', true], ['2001:db8::1', false], ['fd00::1', false], ['fe80::1', false], ['::1', false], ['not-an-ip', false]] as [$ip, $public]) {
            self::assertSame($public, PublicAddress::isPublicIPv6($ip), $ip);
        }
    }

    public function testNodeStoresValidatedPublicAddressesAndAuditsThem(): void
    {
        $node = $this->node();
        self::assertNull($node['publicIPv4']);
        $updated = $this->api('PATCH', '/system/nodes/'.$node['id'], $this->operator, ['publicIPv4' => '8.8.8.8', 'publicIPv6' => '2606:4700:4700::1111', 'publicHostname' => 'Mail.Example.Org.']);
        self::assertSame([200, '8.8.8.8', '2606:4700:4700::1111', 'mail.example.org'], [$this->statusCode(), $updated['publicIPv4'], $updated['publicIPv6'], $updated['publicHostname']]);

        foreach ([['publicIPv4', '10.0.0.5'], ['publicIPv4', '192.168.0.1'], ['publicIPv4', 'abc'], ['publicIPv6', 'fd00::1'], ['publicHostname', 'no_host']] as [$field, $value]) {
            $this->api('PATCH', '/system/nodes/'.$node['id'], $this->operator, [$field => $value]);
            $this->assertProblem(422, 'validation.failed');
        }
        // unchanged after the rejections; null clears
        self::assertSame('8.8.8.8', $this->api('GET', '/system/nodes/'.$node['id'], $this->operator)['publicIPv4']);
        $cleared = $this->api('PATCH', '/system/nodes/'.$node['id'], $this->operator, ['publicIPv6' => null]);
        self::assertNull($cleared['publicIPv6']);

        self::assertCount(2, $this->events('node.public_address.changed'));

        $this->api('PATCH', '/system/nodes/'.$node['id'], $this->owner, ['publicIPv4' => '8.8.4.4']);
        self::assertSame(403, $this->statusCode());
    }

    public function testCheckComparesHostnameAndPtrOnlyThroughDns(): void
    {
        $node = $this->node();
        $this->api('PATCH', '/system/nodes/'.$node['id'], $this->operator, ['publicIPv4' => '8.8.8.8', 'publicHostname' => 'mail.example.org']);

        $empty = $this->api('POST', "/system/nodes/{$node['id']}/public-address/check", $this->operator);
        self::assertSame([200, false, ['missing', 'missing']], [$this->statusCode(), $empty['ok'], array_column($empty['checks'], 'status')]);

        $this->lookup->records['mail.example.org|A'] = ['8.8.8.8'];
        $this->lookup->ptr['8.8.8.8'] = ['mail.example.org'];
        $ok = $this->api('POST', "/system/nodes/{$node['id']}/public-address/check", $this->operator);
        self::assertSame([true, ['hostname_ipv4', 'ptr_ipv4'], ['ok', 'ok']], [$ok['ok'], array_column($ok['checks'], 'id'), array_column($ok['checks'], 'status')]);

        $this->lookup->records['mail.example.org|A'] = ['104.16.0.1']; // a Cloudflare proxy address instead of ours
        $this->lookup->ptr['8.8.8.8'] = ['dyn-8-8-8-8.provider.example'];
        $bad = $this->api('POST', "/system/nodes/{$node['id']}/public-address/check", $this->operator);
        self::assertSame([false, ['mismatch', 'mismatch']], [$bad['ok'], array_column($bad['checks'], 'status')]);
    }

    public function testMailRecordsUseTheNodeAddressesAndTheMailHostIsNotProxied(): void
    {
        $node = $this->node();
        $this->api('PATCH', '/system/nodes/'.$node['id'], $this->operator, ['publicIPv4' => '8.8.8.8', 'publicIPv6' => '2606:4700:4700::1111']);

        $this->api('POST', '/dns/providers', $this->operator, ['name' => 'CF', 'type' => 'cloudflare', 'apiToken' => 'cf-token-abcdef', 'isDefault' => true]);
        $job = $this->api('POST', '/dns/zones', $this->owner, ['domain' => 'cf.example', 'subscriptionId' => $this->subscription->getId()]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $zone = $this->api('GET', '/dns/zones/'.$job['resource']['id'], $this->owner);

        $server = $this->mailServer('mail.cf.example');
        self::assertSame('8.8.8.8', $server['publicIp']);
        $records = $this->api('GET', "/dns/zones/{$zone['id']}/records?managedBy=mail&perPage=50", $this->owner)['items'];
        $byKey = [];
        foreach ($records as $r) {
            $byKey[$r['name'].' '.$r['type']] = $r;
        }
        self::assertSame('8.8.8.8', $byKey['mail.cf.example A']['value']);
        self::assertSame('2606:4700:4700::1111', $byKey['mail.cf.example AAAA']['value']);
        self::assertFalse($byKey['mail.cf.example A']['proxied'], 'the mail host is DNS only');
        $written = array_values(array_filter($this->lookup->written['cf.example'], static fn (array $r) => $r['name'] === 'mail.cf.example' && $r['type'] === 'A'));
        self::assertNotSame([], $written);
        self::assertFalse($written[0]['proxied'], 'Cloudflare gets proxied: false');

        // the domain: MX to the mail host, SPF with the node addresses
        $job = $this->api('POST', '/mail/domains', $this->owner, ['domain' => 'cf.example', 'subscriptionId' => $this->subscription->getId()]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $domain = $this->api('GET', '/mail/domains/'.$job['resource']['id'], $this->owner);
        $byType = [];
        foreach ($domain['requiredDnsRecords'] as $r) {
            $byType[$r['type'].' '.$r['name']] = $r['value'];
        }
        self::assertSame('mail.cf.example', $byType['MX cf.example']);
        self::assertSame('v=spf1 mx ip4:8.8.8.8 ip6:2606:4700:4700::1111 ~all', $byType['TXT cf.example']);

        // a changed address rewrites the mail host (and the old one is gone)
        $this->api('PATCH', '/system/nodes/'.$node['id'], $this->operator, ['publicIPv4' => '8.8.4.4']);
        $records = $this->api('GET', "/dns/zones/{$zone['id']}/records?managedBy=mail&perPage=50", $this->owner)['items'];
        $a = array_values(array_filter($records, static fn (array $r) => $r['name'] === 'mail.cf.example' && $r['type'] === 'A'));
        self::assertSame(['8.8.4.4'], array_column($a, 'value'));
    }

    public function testEnvironmentIsTheFallbackAndTheNodeWinsForDnsTarget(): void
    {
        $target = static::getContainer()->get(DnsTarget::class);
        $before = $target->describe();
        $node = $this->node();
        $this->api('PATCH', '/system/nodes/'.$node['id'], $this->operator, ['publicIPv4' => '8.8.8.8']);
        self::assertSame(['type' => 'A', 'value' => '8.8.8.8'], $target->describe());
        $this->api('PATCH', '/system/nodes/'.$node['id'], $this->operator, ['publicIPv4' => null]);
        self::assertSame($before, $target->describe());
    }

    public function testRelayCredentialsAreNeverReturnedOrAuditedAndTheRelayCanBeTested(): void
    {
        $server = $this->mailServer();
        $this->api('POST', "/mail/servers/{$server['id']}/relay/test", $this->operator, ['to' => 'op@example.test']);
        $this->assertProblem(409, 'mailserver.relay_not_set');

        $updated = $this->api('PATCH', '/mail/servers/'.$server['id'], $this->operator, ['relay' => ['mode' => 'smarthost', 'host' => 'smtp.relay.example', 'port' => 465, 'username' => 'apikey', 'password' => 'relay-secret-xyz']]);
        self::assertSame(200, $this->statusCode());
        self::assertTrue($updated['relay']['passwordSet']);
        $raw = $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('relay-secret-xyz', $raw);
        self::assertArrayNotHasKey('password', $updated['relay']);

        $this->api('GET', '/mail/servers/'.$server['id'], $this->operator);
        self::assertStringNotContainsString('relay-secret-xyz', $this->client->getResponse()->getContent());

        $tester = static::getContainer()->get(MailRelayTester::class);
        $entity = $this->em->find(\App\Entity\MailServer::class, $server['id']);
        self::assertSame('smtps://apikey:relay-secret-xyz@smtp.relay.example:465', $tester->dsn($entity));
        self::assertNotSame('relay-secret-xyz', $entity->getRelay()['password'], 'stored encrypted');

        foreach ($this->em->getRepository(AuditEvent::class)->findAll() as $event) {
            self::assertStringNotContainsString('relay-secret-xyz', json_encode($event->toArray()), $event->toArray()['action'] ?? '');
        }
        self::assertCount(1, $this->events('mail.relay.updated'));

        $this->api('POST', "/mail/servers/{$server['id']}/relay/test", $this->operator, ['to' => 'other@example.test']);
        $this->assertProblem(422, 'validation.failed');
        $this->api('POST', "/mail/servers/{$server['id']}/relay/test", $this->owner, ['to' => 'op@example.test']);
        self::assertSame(403, $this->statusCode());
    }
}
