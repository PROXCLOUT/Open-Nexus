<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Entity\MailDomain;
use App\Entity\Mailbox;
use App\Hosting\Mail\MailPasswords;

final class MailTest extends HostingTestCase
{
    /** @return array<string, mixed> */
    private function server(): array
    {
        $job = $this->api('POST', '/mail/servers', $this->operator, ['name' => 'Mail 1', 'type' => 'local-cell', 'hostname' => 'mail.nexus-host.example', 'isDefault' => true]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status'], json_encode($job));

        return $this->api('GET', '/mail/servers/'.$job['resource']['id'], $this->operator);
    }

    /** @return array<string, mixed> */
    private function domain(string $name = 'alpha.example'): array
    {
        $this->api('GET', '/mail/servers', $this->operator)['total'] === 0 && $this->server();
        $job = $this->api('POST', '/mail/domains', $this->owner, ['domain' => $name, 'subscriptionId' => $this->subscription->getId()]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status'], json_encode($job));

        return $this->api('GET', '/mail/domains/'.$job['resource']['id'], $this->owner);
    }

    /** @return array<string, mixed> */
    private function mailbox(array $domain, string $local = 'info', array $extra = []): array
    {
        $job = $this->api('POST', "/mail/domains/{$domain['id']}/mailboxes", $this->owner, ['localPart' => $local, 'password' => 'a-very-long-secret-password'] + $extra);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status'], json_encode($job));

        return $this->api('GET', "/mail/domains/{$domain['id']}/mailboxes/{$job['resource']['id']}", $this->owner);
    }

    public function testServerCreatesTheMailCellAndPublishesOnlyItsPorts(): void
    {
        $server = $this->server();
        self::assertSame(['online', 'local-cell'], [$server['status'], $server['type']]);
        self::assertArrayHasKey('mail', $this->nexusd->hosting->platform);
        self::assertSame([25, 465, 587, 993], array_column($this->nexusd->hosting->ports, 'hostPort'));
        self::assertSame(['mail'], array_unique(array_column($this->nexusd->hosting->ports, 'role')));

        $this->api('GET', '/mail/servers', $this->owner);
        self::assertSame(403, $this->statusCode());
        $this->api('PATCH', '/mail/servers/'.$server['id'], $this->operator, ['relay' => ['mode' => 'smarthost', 'host' => 'smtp.relay.example', 'password' => 'relay-secret']]);
        $updated = json_decode($this->client->getResponse()->getContent(), true);
        self::assertSame([200, true], [$this->statusCode(), $updated['relay']['passwordSet']]);
        self::assertStringNotContainsString('relay-secret', $this->client->getResponse()->getContent());
        $check = $this->api('POST', "/mail/servers/{$server['id']}/check", $this->operator);
        self::assertContains('port25_outbound', array_column($check['checks'], 'id'));
        self::assertSame('2', (string) $this->api('GET', "/mail/servers/{$server['id']}/queue", $this->operator)['active']);

        $this->api('DELETE', '/mail/servers/'.$server['id'], $this->operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
    }

    public function testDomainWithOurZoneGetsProtectedMailRecordsAndDkim(): void
    {
        $zone = $this->zone();
        $domain = $this->domain();
        self::assertSame(['active', true, 'nx1'], [$domain['status'], $domain['dnsManaged'], $domain['dkim']['selector']]);
        self::assertSame('PUBKEY-nx1', $domain['dkim']['publicKey']);
        self::assertArrayNotHasKey('privateKey', $domain['dkim']);

        $records = $this->api('GET', "/dns/zones/{$zone['id']}/records?managedBy=mail&perPage=50", $this->owner)['items'];
        $byName = [];
        foreach ($records as $r) {
            self::assertTrue($r['protected']);
            self::assertSame('mail', $r['protectedReason']);
            $byName[$r['name'].' '.$r['type']] = $r['value'];
        }
        self::assertSame('mail.nexus-host.example', $byName['alpha.example MX']);
        self::assertArrayHasKey('nx1._domainkey.alpha.example TXT', $byName);
        self::assertStringStartsWith('v=DMARC1; p=none', $byName['_dmarc.alpha.example TXT']);
        self::assertSame(['10 mail.nexus-host.example.'], $this->nexusd->hosting->zones['alpha.example']['rrsets']['alpha.example|MX']['records']);

        $mx = array_values(array_filter($records, static fn (array $r) => $r['type'] === 'MX'))[0];
        $this->api('PATCH', "/dns/zones/{$zone['id']}/records/{$mx['id']}", $this->owner, ['value' => 'evil.example']);
        $this->assertProblem(409, 'dns.record_protected');
        $this->api('POST', '/mail/domains', $this->owner, ['domain' => 'alpha.example', 'subscriptionId' => $this->subscription->getId()]);
        $this->assertProblem(409, 'mail.domain_exists');
        $this->api('PATCH', "/dns/zones/{$zone['id']}", $this->owner, ['mailManaged' => false]);
        $this->assertProblem(409, 'dns.zone_in_use');
        $this->api('DELETE', "/dns/zones/{$zone['id']}", $this->owner, ['confirm' => true]);
        $this->assertProblem(409, 'dns.zone_in_use');
    }

    public function testDomainWithoutOurZoneListsTheRecordsToSet(): void
    {
        $domain = $this->domain('foreign.example');
        self::assertFalse($domain['dnsManaged']);
        self::assertSame('pending_dns', $domain['dkim']['status']);
        $types = array_map(static fn (array $r) => $r['type'].' '.$r['name'], $domain['requiredDnsRecords']);
        self::assertContains('MX foreign.example', $types);
        self::assertContains('TXT _dmarc.foreign.example', $types);
    }

    public function testDeliverabilityIsCheckedAgainstPublicDnsAndRateLimited(): void
    {
        $this->zone();
        $domain = $this->domain();
        $result = $this->api('POST', "/mail/domains/{$domain['id']}/deliverability/check", $this->owner);
        self::assertSame(200, $this->statusCode(), json_encode($result));
        self::assertSame('red', $result['status']);
        $by = array_column($result['checks'], 'status', 'id');
        self::assertSame(['red', 'red', 'yellow', 'red'], [$by['spf'], $by['dkim'], $by['dmarc'], $by['mx']]);
        $this->api('POST', "/mail/domains/{$domain['id']}/deliverability/check", $this->owner);
        $this->assertProblem(429, 'mail.check_rate_limited');

        $managed = $this->em->find(MailDomain::class, $domain['id']);
        $managed->setDeliverability('unknown', []);
        $this->lookup->records['alpha.example|TXT'] = ['v=spf1 mx ~all'];
        $this->lookup->records['nx1._domainkey.alpha.example|TXT'] = ['v=DKIM1; k=rsa; p=PUBKEY-nx1'];
        $this->lookup->records['_dmarc.alpha.example|TXT'] = ['v=DMARC1; p=none'];
        $this->lookup->records['alpha.example|MX'] = ['10 mail.nexus-host.example'];
        $fresh = static::getContainer()->get(\App\Hosting\Mail\MailDomains::class)->check($this->em->find(MailDomain::class, $domain['id']));
        self::assertSame('green', $fresh['status']);
        self::assertSame('green', $this->api('GET', '/mail/deliverability', $this->owner)['items'][0]['status']);
    }

    public function testDkimRotationPublishesTheNewKeyAndSwitchesWithOurDns(): void
    {
        $zone = $this->zone();
        $domain = $this->domain();
        $plan = $this->api('POST', "/mail/domains/{$domain['id']}/dkim/rotate", $this->owner);
        self::assertSame(200, $this->statusCode());
        self::assertContains('plan.mail_dkim_dns_automatic', array_column($plan['steps'], 'key'));
        $this->api('POST', "/mail/domains/{$domain['id']}/dkim/rotate", $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        $rotated = $this->api('GET', "/mail/domains/{$domain['id']}", $this->owner);
        self::assertSame(['nx2', 'nx1', 'active'], [$rotated['dkim']['selector'], $rotated['dkim']['previousSelector'], $rotated['dkim']['status']]);
        self::assertArrayHasKey('nx2._domainkey.alpha.example|TXT', $this->nexusd->hosting->zones['alpha.example']['rrsets']);
        self::assertSame('nx2', end($this->nexusd->callsOf('mail.domain.set'))['dkim']['selector'], 'p-mail signs with the new selector now');
    }

    public function testMailboxPasswordsAreOnlyHashedAndOneTimePasswordsGoThroughTheJob(): void
    {
        $domain = $this->domain();
        $box = $this->mailbox($domain);
        self::assertSame(['info@alpha.example', true], [$box['address'], $box['passwordSet']]);
        self::assertStringNotContainsString('a-very-long-secret-password', json_encode($box));
        $set = $this->nexusd->callsOf('mail.mailbox.set')[0];
        self::assertStringStartsWith('{ARGON2ID}$argon2id$', $set['passwordHash']);
        self::assertTrue(MailPasswords::verify('a-very-long-secret-password', $set['passwordHash']));
        self::assertArrayNotHasKey('password', $set);
        self::assertStringNotContainsString('a-very-long-secret-password', json_encode($this->em->getConnection()->fetchAllAssociative('SELECT * FROM mailboxes')));
        self::assertStringNotContainsString('a-very-long-secret-password', json_encode($this->em->getConnection()->fetchAllAssociative('SELECT * FROM jobs')));
        self::assertStringNotContainsString('a-very-long-secret-password', json_encode($this->em->getConnection()->fetchAllAssociative('SELECT * FROM audit_events')));

        $job = $this->api('POST', "/mail/domains/{$domain['id']}/mailboxes", $this->owner, ['localPart' => 'sales', 'oneTimePassword' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $first = $this->api('GET', '/jobs/'.$job['id'], $this->owner);
        $secret = $first['result']['secrets']['password'] ?? null;
        self::assertSame(20, strlen((string) $secret));
        $again = $this->api('GET', '/jobs/'.$job['id'], $this->owner);
        self::assertEmpty((array) ($again['result']['secrets'] ?? []), 'shown once');
        $sales = $this->em->getRepository(Mailbox::class)->findOneBy(['localPart' => 'sales']);
        self::assertTrue(MailPasswords::verify($secret, $sales->getPasswordHash()));
        self::assertTrue($this->api('GET', "/mail/domains/{$domain['id']}/mailboxes/{$sales->getId()}", $this->owner)['mustChangePassword']);

        $this->api('POST', "/mail/domains/{$domain['id']}/mailboxes", $this->owner, ['localPart' => 'x', 'password' => 'short']);
        self::assertSame(422, $this->statusCode());
        $this->api('POST', "/mail/domains/{$domain['id']}/mailboxes", $this->owner, ['localPart' => 'info', 'password' => 'a-very-long-secret-password']);
        $this->assertProblem(409, 'mail.mailbox_exists');
        $this->api('POST', "/mail/domains/{$domain['id']}/mailboxes/{$box['id']}/password", $this->owner, ['password' => 'another-long-password-1']);
        self::assertSame(202, $this->statusCode());
        self::assertNotSame($set['passwordHash'], $this->nexusd->callsOf('mail.mailbox.set')[2]['passwordHash']);
    }

    public function testMailboxLifecycleQuotaAutoresponderAndAppPasswords(): void
    {
        $domain = $this->domain();
        $this->api('PATCH', "/mail/domains/{$domain['id']}", $this->owner, ['maxMailboxes' => 1]);
        $box = $this->mailbox($domain);
        $this->api('POST', "/mail/domains/{$domain['id']}/mailboxes", $this->owner, ['localPart' => 'two', 'password' => 'a-very-long-secret-password']);
        $this->assertProblem(409, 'limit.exceeded');
        $path = "/mail/domains/{$domain['id']}/mailboxes/{$box['id']}";

        $patched = $this->api('PATCH', $path, $this->owner, ['quotaMB' => 2048, 'displayName' => 'Info']);
        self::assertSame([200, 2048, 'Info'], [$this->statusCode(), $patched['quotaMB'], $patched['displayName']]);
        $this->api('PUT', $path.'/autoresponder', $this->owner, ['enabled' => true, 'subject' => 'Away', 'body' => 'Back soon']);
        self::assertSame(200, $this->statusCode());
        $last = $this->nexusd->callsOf('mail.mailbox.set');
        self::assertSame('Away', end($last)['autoresponder']['subject']);
        $this->api('PUT', $path.'/autoresponder', $this->owner, ['enabled' => true]);
        self::assertSame(422, $this->statusCode());

        $app = $this->api('POST', $path.'/app-passwords', $this->owner, ['name' => 'Phone']);
        self::assertSame(201, $this->statusCode());
        self::assertSame(19, strlen($app['password']));
        $list = $this->api('GET', $path.'/app-passwords', $this->owner);
        self::assertStringNotContainsString($app['password'], json_encode($list));
        self::assertSame(substr($app['password'], 0, 4), $list['items'][0]['prefix']);
        $this->client->request('DELETE', '/api/v1'.$path.'/app-passwords/'.$app['id'], server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->login($this->owner)]);
        self::assertSame(204, $this->statusCode());

        $plan = $this->api('DELETE', $path, $this->owner);
        self::assertTrue($plan['destructive']);
        $this->api('DELETE', $path, $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        $gone = $this->api('GET', $path, $this->owner);
        self::assertSame('pending_deletion', $gone['status']);
        self::assertNotNull($gone['purgeAfter']);
    }

    public function testAliasesValidateConflictsAndLoops(): void
    {
        $domain = $this->domain();
        $this->mailbox($domain, 'info');
        $path = "/mail/domains/{$domain['id']}/aliases";
        $alias = $this->api('POST', $path, $this->owner, ['source' => 'sales', 'destinations' => ['info@alpha.example']]);
        self::assertSame(201, $this->statusCode(), json_encode($alias));
        self::assertSame('sales@alpha.example', $alias['address']);
        self::assertSame(['alpha.example'], [$this->nexusd->hosting->aliases['alpha.example/sales']['domain']]);
        $this->api('POST', $path, $this->owner, ['source' => 'info', 'destinations' => ['x@alpha.example']]);
        $this->assertProblem(409, 'mail.alias_conflict');
        $this->api('POST', $path, $this->owner, ['source' => 'sales', 'destinations' => ['x@alpha.example']]);
        $this->assertProblem(409, 'mail.alias_exists');
        $this->api('POST', $path, $this->owner, ['source' => 'ext', 'destinations' => ['x@elsewhere.example']]);
        $this->assertProblem(422, 'mail.forwarding_external_forbidden');
        $this->api('POST', $path, $this->owner, ['source' => 'self', 'destinations' => ['self@alpha.example']]);
        $this->assertProblem(422, 'mail.alias_loop');
        $this->api('POST', $path, $this->owner, ['source' => 'a', 'destinations' => ['sales@alpha.example']]);
        $this->api('PATCH', "$path/{$alias['id']}", $this->owner, ['destinations' => ['a@alpha.example']]);
        $this->assertProblem(422, 'mail.alias_loop');

        $this->client->request('DELETE', '/api/v1'.$path.'/'.$alias['id'], server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->login($this->owner)]);
        self::assertSame(204, $this->statusCode());
        self::assertArrayNotHasKey('alpha.example/sales', $this->nexusd->hosting->aliases);
    }

    public function testSpamClientSetupAndSettings(): void
    {
        $domain = $this->domain();
        $spam = $this->api('PUT', "/mail/domains/{$domain['id']}/spam", $this->owner, ['level' => 'strict', 'action' => 'reject', 'allowList' => ['Friend@Example.com'], 'blockList' => []]);
        self::assertSame(['strict', ['friend@example.com']], [$spam['level'], $spam['allowList']]);
        $last = $this->nexusd->callsOf('mail.domain.set');
        self::assertSame('strict', end($last)['spam']['level']);
        $this->api('PUT', "/mail/domains/{$domain['id']}/spam", $this->owner, ['level' => 'insane', 'action' => 'reject']);
        self::assertSame(422, $this->statusCode());
        $setup = $this->api('GET', "/mail/domains/{$domain['id']}/client-setup", $this->owner);
        self::assertSame([993, 'tls', 587, 'starttls'], [$setup['imap']['port'], $setup['imap']['security'], $setup['smtp']['port'], $setup['smtp']['security']]);
        $patched = $this->api('PATCH', "/mail/domains/{$domain['id']}", $this->owner, ['dmarcPolicy' => 'quarantine', 'catchAll' => 'info@alpha.example']);
        self::assertSame(['quarantine', 'info@alpha.example'], [$patched['dmarcPolicy'], $patched['catchAll']]);
    }

    public function testDomainDeletionMarksMailboxesAndRemovesOurRecords(): void
    {
        $zone = $this->zone();
        $domain = $this->domain();
        $this->mailbox($domain);
        $plan = $this->api('DELETE', '/mail/domains/'.$domain['id'], $this->owner);
        self::assertTrue($plan['destructive']);
        $this->api('DELETE', '/mail/domains/'.$domain['id'], $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        $deleted = $this->api('GET', '/mail/domains/'.$domain['id'], $this->owner);
        self::assertSame('pending_deletion', $deleted['status']);
        self::assertSame([], $this->api('GET', "/dns/zones/{$zone['id']}/records?managedBy=mail", $this->owner)['items']);
        self::assertSame('pending_deletion', $this->api('GET', "/mail/domains/{$domain['id']}/mailboxes", $this->owner)['items'][0]['status']);
        $this->api('POST', "/mail/domains/{$domain['id']}/mailboxes", $this->owner, ['localPart' => 'new', 'password' => 'a-very-long-secret-password']);
        $this->assertProblem(409, 'mail.domain_not_active');
    }

    public function testReplicationIsPlannedAndNeedsAnotherNode(): void
    {
        $primary = $this->server();
        $second = $this->api('POST', '/mail/servers', $this->operator, ['name' => 'Mail 2', 'type' => 'local-cell', 'hostname' => 'mail2.nexus-host.example']);
        $standbyId = $second['resource']['id'];
        $this->api('PUT', "/mail/servers/{$primary['id']}/replication", $this->operator, ['standbyServerId' => $standbyId, 'confirm' => true]);
        $this->assertProblem(422, 'mail.replication_same_node');
        $plan = $this->api('PUT', "/mail/servers/{$primary['id']}/replication", $this->operator, ['standbyServerId' => null]);
        self::assertSame('plan.mail_replication_off', $plan['steps'][0]['key']);
    }

    public function testApprovalTargetsOfMailPurge(): void
    {
        $domain = $this->domain();
        $box = $this->mailbox($domain);
        $approvals = static::getContainer()->get(\App\Auth\Approvals::class);
        $this->authenticator($this->operator);
        $challenge = fn (string $type, string $id) => $this->api('POST', '/auth/approval-challenge', $this->operator, ['op' => 'mail.purge', 'target' => ['type' => $type, 'id' => $id]]);
        $c1 = $challenge('mailDomain', $domain['id']);
        self::assertSame(200, $this->statusCode(), json_encode($c1));
        $stored = $this->em->getRepository(\App\Entity\Challenge::class)->findAll();
        self::assertSame('p-mail/alpha.example', end($stored)->getData()['target']);
        $challenge('mailbox', $box['id']);
        self::assertSame(200, $this->statusCode());
        $stored = $this->em->getRepository(\App\Entity\Challenge::class)->findAll();
        self::assertSame('p-mail/alpha.example/info', end($stored)->getData()['target']);
        $challenge('mailbox', $domain['id']);
        self::assertSame(404, $this->statusCode());
        $this->api('POST', '/auth/approval-challenge', $this->operator, ['op' => 'mail.purge', 'target' => ['type' => 'node', 'id' => 'x']]);
        $this->assertProblem(422, 'approval.target_invalid');
        self::assertNotNull($approvals);
    }

    public function testCustomersNeverSeeForeignMail(): void
    {
        $domain = $this->domain();
        $box = $this->mailbox($domain);
        $alias = $this->api('POST', "/mail/domains/{$domain['id']}/aliases", $this->owner, ['source' => 'sales', 'destinations' => ['info@alpha.example']]);
        self::assertSame([], $this->api('GET', '/mail/domains', $this->other)['items']);
        self::assertSame([], $this->api('GET', '/mail/deliverability', $this->other)['items']);
        $d = "/mail/domains/{$domain['id']}";
        foreach ([
            ['GET', $d], ['PATCH', $d], ['DELETE', $d], ['POST', $d.'/dkim/rotate'], ['GET', $d.'/client-setup'], ['GET', $d.'/spam'], ['PUT', $d.'/spam'],
            ['GET', $d.'/mailboxes'], ['POST', $d.'/mailboxes'], ['GET', $d.'/mailboxes/'.$box['id']], ['PATCH', $d.'/mailboxes/'.$box['id']], ['DELETE', $d.'/mailboxes/'.$box['id']],
            ['POST', $d.'/mailboxes/'.$box['id'].'/password'], ['GET', $d.'/mailboxes/'.$box['id'].'/app-passwords'], ['POST', $d.'/mailboxes/'.$box['id'].'/app-passwords'],
            ['GET', $d.'/mailboxes/'.$box['id'].'/autoresponder'], ['PUT', $d.'/mailboxes/'.$box['id'].'/autoresponder'],
            ['GET', $d.'/aliases'], ['POST', $d.'/aliases'], ['PATCH', $d.'/aliases/'.$alias['id']], ['DELETE', $d.'/aliases/'.$alias['id']], ['POST', $d.'/deliverability/check'],
        ] as [$method, $path]) {
            $this->api($method, $path, $this->other, ['enabled' => true]);
            self::assertSame(404, $this->statusCode(), "$method $path");
        }
        $this->api('POST', '/mail/domains', $this->other, ['domain' => 'x.example', 'subscriptionId' => $this->subscription->getId()]);
        self::assertSame(404, $this->statusCode(), 'foreign subscription');
    }
}
