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
        $node = $this->api('GET', '/system/nodes', $this->operator)['items'][0];
        $this->api('PATCH', '/system/nodes/'.$node['id'], $this->operator, ['publicIPv4' => '8.8.8.8']); // no MX to a server nobody can reach (tunnel only)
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
        self::assertSame(['red', 'red', 'yellow', 'yellow'], [$by['spf'], $by['dkim'], $by['dmarc'], $by['mx']]);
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

    /** @return array<string, mixed> */
    private function settings(array $changes, ?array $current = null): array
    {
        $current ??= $this->api('GET', '/mail/settings', $this->operator);

        return $this->api('PATCH', '/mail/settings', $this->operator, ['version' => $current['version']] + $changes);
    }

    public function testGlobalSettingsAreVersionedValidatedAndPushedToTheMailCell(): void
    {
        $this->domain();
        $s = $this->api('GET', '/mail/settings', $this->operator);
        self::assertSame([0, 25, false, true, false], [$s['version'], $s['maxMessageSizeMB'], $s['greylisting'], $s['antivirus']['lockedForCustomers'], $s['webmail']['enabled']]);
        $this->api('GET', '/mail/settings', $this->owner);
        self::assertSame(403, $this->statusCode());

        $saved = $this->settings(['maxMessageSizeMB' => 40, 'greylisting' => true, 'webmail' => ['enabled' => true, 'url' => 'webmail.host.example', 'productName' => 'Post']], $s);
        self::assertSame([1, 40, true, 'online'], [$saved['version'], $saved['maxMessageSizeMB'], $saved['greylisting'], $saved['status']['webmail']]);
        self::assertSame('1.6.9', $saved['webmail']['version']);
        self::assertTrue($this->nexusd->hosting->webmail['enabled']);
        self::assertSame(['webmail.host.example', 'Post'], [$this->nexusd->hosting->webmail['hostname'], $this->nexusd->hosting->webmail['productName']]);
        $domainCalls = $this->nexusd->callsOf('mail.domain.set');
        self::assertSame([40, true], [end($domainCalls)['maxMessageMB'], end($domainCalls)['greylisting']]);

        $this->api('PATCH', '/mail/settings', $this->operator, ['version' => 0, 'greylisting' => false]);
        $this->assertProblem(409, 'settings.version_conflict');
        foreach ([['maxMessageSizeMB' => 500], ['webmail' => ['url' => 'not a host']], ['webmail' => ['logoUrl' => 'http://x.example/l.png']], ['webmail' => ['productName' => '<b>x</b>']], ['spam' => ['defaultLevel' => 'wild']], ['antivirus' => ['action' => 'ignore']]] as $bad) {
            $this->api('PATCH', '/mail/settings', $this->operator, ['version' => 1] + $bad);
            self::assertSame(422, $this->statusCode(), json_encode($bad));
        }
        $this->api('PATCH', '/mail/settings', $this->owner, ['version' => 1, 'greylisting' => true]);
        self::assertSame(403, $this->statusCode());
    }

    public function testSpamLevelsVirusScanLockAndStatistics(): void
    {
        $domain = $this->domain();
        $d = "/mail/domains/{$domain['id']}";
        $spam = $this->api('GET', "$d/spam", $this->owner);
        self::assertSame([true, true], [$spam['virusScan'], $spam['virusScanLocked']]);
        $this->api('PUT', "$d/spam", $this->owner, ['level' => 'custom', 'score' => 2, 'action' => 'mark']);
        self::assertSame(422, $this->statusCode(), 'score below 3');
        $this->api('PUT', "$d/spam", $this->owner, ['level' => 'custom', 'action' => 'mark']);
        self::assertSame(422, $this->statusCode(), 'custom needs a score');
        $custom = $this->api('PUT', "$d/spam", $this->owner, ['level' => 'custom', 'score' => 9.5, 'action' => 'mark', 'allowList' => [], 'blockList' => ['bad.example']]);
        self::assertSame(['custom', 9.5, 'mark'], [$custom['level'], $custom['score'], $custom['action']]);
        $calls = $this->nexusd->callsOf('mail.domain.set');
        self::assertSame([9.5, true], [end($calls)['spam']['score'], end($calls)['spam']['virusScan']]);

        // locked by the operator: the customer cannot switch it off
        $this->api('PUT', "$d/spam", $this->owner, ['level' => 'balanced', 'action' => 'junk_folder', 'virusScan' => false]);
        $this->assertProblem(422, 'mail.virus_scan_locked');
        $this->settings(['antivirus' => ['lockedForCustomers' => false]]);
        $off = $this->api('PUT', "$d/spam", $this->owner, ['level' => 'balanced', 'action' => 'junk_folder', 'virusScan' => false]);
        self::assertSame([false, false], [$off['virusScan'], $off['virusScanLocked']]);
        $calls = $this->nexusd->callsOf('mail.domain.set');
        self::assertFalse(end($calls)['spam']['virusScan']);
        // the operator switching virus scanning off globally wins over the domain
        $this->settings(['antivirus' => ['enabled' => false]]);
        $calls = $this->nexusd->callsOf('mail.domain.set');
        self::assertFalse(end($calls)['antivirus']['enabled']);

        $stats = $this->api('GET', "$d/spam/stats?days=7", $this->owner);
        self::assertCount(7, $stats['days']);
        self::assertSame(['date', 'ham', 'spam', 'virus'], array_keys($stats['days'][0]));
        self::assertLessThan($stats['days'][6]['date'], $stats['days'][0]['date']);
        $this->api('GET', "$d/spam/stats?days=400", $this->owner);
        self::assertSame(422, $this->statusCode());
        $server = $this->api('GET', '/mail/servers', $this->operator)['items'][0];
        self::assertCount(14, $this->api('GET', "/mail/servers/{$server['id']}/spam/stats", $this->operator)['days']);
        $this->api('GET', "/mail/servers/{$server['id']}/spam/stats", $this->owner);
        self::assertSame(403, $this->statusCode());
    }

    public function testQuarantineCustomersReleaseSpamButOnlyOperatorsReleaseViruses(): void
    {
        $domain = $this->domain();
        $q = "/mail/domains/{$domain['id']}/quarantine";
        $list = $this->api('GET', $q, $this->owner);
        self::assertSame([2, 14], [$list['total'], $list['retentionDays']]);
        $byReason = array_column($list['items'], null, 'reason');
        self::assertSame([null, null, false], [$byReason['virus']['subject'], $byReason['virus']['virusName'], $byReason['virus']['canRelease']], 'customers see no virus name and cannot release');
        self::assertSame([true, 'Win now'], [$byReason['spam']['canRelease'], $byReason['spam']['subject']]);
        $op = array_column($this->api('GET', $q, $this->operator)['items'], null, 'reason');
        self::assertSame('Win.Test.EICAR_HDB-1', $op['virus']['virusName']);
        self::assertCount(1, $this->api('GET', $q.'?reason=spam', $this->owner)['items']);

        $this->api('POST', "$q/Q0000VIRU1/release", $this->owner);
        $this->assertProblem(403, 'mail.quarantine_virus_operator_only');
        $released = $this->api('POST', "$q/Q0000SPAM1/release", $this->owner);
        self::assertTrue($released['released']);
        $this->api('POST', "$q/Q0000SPAM1/release", $this->owner);
        $this->assertProblem(404, 'mail.quarantine_not_found');
        $this->client->request('DELETE', '/api/v1'.$q.'/Q0000VIRU1', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->login($this->owner)]);
        self::assertSame(204, $this->statusCode());
        self::assertSame([], $this->api('GET', $q, $this->owner)['items']);
        $this->api('GET', $q, $this->other);
        self::assertSame(404, $this->statusCode());
    }

    public function testQueueIsATableWithPlannedDeleteAndFlush(): void
    {
        $server = $this->server();
        $base = "/mail/servers/{$server['id']}/queue";
        $list = $this->api('GET', $base.'/messages', $this->operator);
        self::assertSame(2, $list['total']);
        self::assertSame('F6G7H8I9J0', $list['items'][0]['id'], 'newest first');
        self::assertSame(['id', 'from', 'to', 'sizeBytes', 'queuedAt', 'ageSeconds', 'status', 'reason', 'attempts'], array_keys($list['items'][0]));
        self::assertSame(['A1B2C3D4E5'], array_column($this->api('GET', $base.'/messages?status=deferred', $this->operator)['items'], 'id'));
        self::assertSame(['F6G7H8I9J0'], array_column($this->api('GET', $base.'/messages?q=remote.example', $this->operator)['items'], 'id'));
        self::assertSame(['A1B2C3D4E5'], array_column($this->api('GET', $base.'/messages?sort=sizeBytes&perPage=1&page=2', $this->operator)['items'], 'id'));
        $this->api('GET', $base.'/messages', $this->owner);
        self::assertSame(403, $this->statusCode());

        $retry = $this->api('POST', $base.'/actions', $this->operator, ['action' => 'retry', 'ids' => ['A1B2C3D4E5']]);
        self::assertSame(['retry', 1], [$retry['action'], $retry['affected']]);
        // delete and flush are planned first: nothing happens without `confirm`
        $plan = $this->api('POST', $base.'/actions', $this->operator, ['action' => 'delete', 'ids' => ['A1B2C3D4E5']]);
        self::assertSame(['mail.queue.delete', true], [$plan['action'], $plan['destructive']]);
        self::assertCount(1, $this->nexusd->hosting->queueActions);
        $done = $this->api('POST', $base.'/actions', $this->operator, ['action' => 'delete', 'ids' => ['A1B2C3D4E5'], 'confirm' => true]);
        self::assertSame(1, $done['affected']);
        self::assertSame(1, $this->api('GET', $base.'/messages', $this->operator)['total']);
        $flush = $this->api('POST', $base.'/actions', $this->operator, ['action' => 'flush']);
        self::assertSame('mail.queue.flush', $flush['action']);
        self::assertSame(1, $this->api('POST', $base.'/actions', $this->operator, ['action' => 'flush', 'confirm' => true])['affected']);

        foreach ([['action' => 'explode', 'ids' => ['A1B2C3D4E5']], ['action' => 'retry'], ['action' => 'retry', 'ids' => ['bad id; rm']], ['action' => 'flush', 'ids' => ['A1B2C3D4E5']]] as $bad) {
            $this->api('POST', $base.'/actions', $this->operator, $bad);
            self::assertSame(422, $this->statusCode(), json_encode($bad));
        }
        $this->api('POST', $base.'/actions', $this->owner, ['action' => 'retry', 'ids' => ['A1B2C3D4E5']]);
        self::assertSame(403, $this->statusCode());
    }

    public function testForwardingAndGroupwareSetup(): void
    {
        $domain = $this->domain();
        $box = $this->mailbox($domain);
        $f = "/mail/domains/{$domain['id']}/mailboxes/{$box['id']}/forward";
        $initial = $this->api('GET', $f, $this->owner);
        self::assertSame([false, true], [$initial['enabled'], $initial['keepCopy']]);
        $this->api('PUT', $f, $this->owner, ['enabled' => true, 'destinations' => ['me@elsewhere.example'], 'keepCopy' => true]);
        $this->assertProblem(422, 'mail.forwarding_external_forbidden');
        $this->api('PUT', $f, $this->owner, ['enabled' => true, 'destinations' => ['info@alpha.example']]);
        $this->assertProblem(422, 'mail.alias_loop');
        $this->api('PATCH', "/mail/domains/{$domain['id']}", $this->owner, ['allowExternalForwarding' => true]);
        $set = $this->api('PUT', $f, $this->owner, ['enabled' => true, 'destinations' => ['Me@Elsewhere.example'], 'keepCopy' => false]);
        self::assertSame([true, ['me@elsewhere.example'], false], [$set['enabled'], $set['destinations'], $set['keepCopy']]);
        self::assertSame(['me@elsewhere.example'], $this->nexusd->hosting->mailboxes['alpha.example/info']['forward']);
        self::assertFalse($this->nexusd->hosting->mailboxes['alpha.example/info']['forwardKeepCopy']);
        $off = $this->api('PUT', $f, $this->owner, ['enabled' => false]);
        self::assertSame([false, []], [$off['enabled'], $off['destinations']]);
        self::assertArrayNotHasKey('forward', $this->nexusd->hosting->mailboxes['alpha.example/info']);

        $g = "/mail/domains/{$domain['id']}/mailboxes/{$box['id']}/groupware";
        self::assertFalse($this->api('GET', $g, $this->owner)['enabled']);
        $this->settings(['webmail' => ['enabled' => true, 'calendarEnabled' => true, 'contactsEnabled' => false]]);
        $dav = $this->api('GET', $g, $this->owner);
        self::assertSame([true, 'info@alpha.example', 'app_password', null], [$dav['enabled'], $dav['username'], $dav['passwordHint'], $dav['carddavUrl']]);
        self::assertSame('https://mail.nexus-host.example/dav/info@alpha.example/calendar/', $dav['caldavUrl']);
    }

    /** Real host 2026-11-26: mail.webmail.set failed, the panel still showed "online". */
    public function testWebmailStatusShowsTheRealApplyResult(): void
    {
        $this->domain();
        $this->nexusd->failures['mail.webmail.set'] = new \App\Nexusd\NexusdException('backend.error', 500);
        $this->api('PATCH', '/mail/settings', $this->operator, ['version' => 0, 'webmail' => ['enabled' => true]]);
        self::assertSame(502, $this->statusCode());
        $s = $this->api('GET', '/mail/settings', $this->operator);
        self::assertSame(['error', true], [$s['status']['webmail'], $s['webmail']['enabled']]);
        unset($this->nexusd->failures['mail.webmail.set']);
        $ok = $this->settings(['webmail' => ['productName' => 'Post']], $s);
        self::assertSame('online', $ok['status']['webmail']);
    }

    /** Real host 2026-11-26: the smarthost was saved in the panel, but Postfix kept delivering directly (queue "deferred: timeout"). */
    public function testChangingTheRelayIsPushedToTheDomainsOfTheServer(): void
    {
        $domain = $this->domain();
        $before = count($this->nexusd->callsOf('mail.domain.set'));
        $this->api('PATCH', '/mail/servers/'.$domain['serverId'], $this->operator, ['relay' => ['mode' => 'smarthost', 'host' => 'in-v3.relay.example', 'port' => 587, 'username' => 'u', 'password' => 'relay-secret']]);
        self::assertSame(200, $this->statusCode());
        $calls = $this->nexusd->callsOf('mail.domain.set');
        self::assertCount($before + 1, $calls);
        $last = end($calls);
        self::assertSame([$domain['domain'], 'smarthost', 'in-v3.relay.example', 'relay-secret'], [$last['domain'], $last['relay']['mode'], $last['relay']['host'], $last['relay']['password']]);
    }

    /** Operator report: `webmail.<DOMAIN>` (as the hint says) was rejected. It now resolves per mail domain, only the documented token is accepted. */
    public function testWebmailAddressPatternResolvesPerMailDomain(): void
    {
        $this->asSupport($this->operator);
        $domain = $this->domain();
        $box = $this->mailbox($domain);
        $saved = $this->settings(['webmail' => ['enabled' => true, 'url' => 'webmail.<DOMAIN>']]);
        self::assertSame(200, $this->statusCode(), json_encode($saved));
        self::assertSame(['webmail.<domain>', ['webmail.alpha.example']], [$saved['webmail']['url'], $saved['webmail']['resolvedHostnames']]);
        $pushed = $this->nexusd->hosting->webmail;
        self::assertSame([null, ['webmail.alpha.example']], [$pushed['hostname'], $pushed['hostnames']]);

        $session = $this->api('POST', "/mail/domains/{$domain['id']}/mailboxes/{$box['id']}/webmail-session", $this->owner);
        self::assertStringStartsWith('https://webmail.alpha.example/?_nxsso=', $session['url']);
        // the link customers see is resolved for their domain, never the raw pattern
        self::assertSame('https://webmail.alpha.example/', $this->api('GET', "/mail/domains/{$domain['id']}/client-setup", $this->owner)['webmailUrl']);
        self::assertSame('https://webmail.alpha.example/', $this->api('GET', "/mail/domains/{$domain['id']}", $this->owner)['webmailUrl']);

        // a fixed hostname keeps working and sends no list
        $fixed = $this->settings(['webmail' => ['url' => 'webmail.host.example']]);
        self::assertSame(['webmail.host.example'], $fixed['webmail']['resolvedHostnames']);
        self::assertArrayNotHasKey('hostnames', $this->nexusd->hosting->webmail);

        foreach (['<DOMAIN>', '<domain>.example.com', 'webmail.<SERVER>', 'webmail.<DOMAIN>.<DOMAIN>', 'web<DOMAIN>', 'webmail.{domain}', 'webmail.<DOMAIN'] as $bad) {
            $this->api('PATCH', '/mail/settings', $this->operator, ['version' => $fixed['version'], 'webmail' => ['url' => $bad]]);
            self::assertSame(422, $this->statusCode(), $bad);
        }
    }

    public function testWebmailSessionIsOneTimeHashedAndNeverContainsThePassword(): void
    {
        $this->asSupport($this->operator);
        $domain = $this->domain();
        $box = $this->mailbox($domain);
        $path = "/mail/domains/{$domain['id']}/mailboxes/{$box['id']}/webmail-session";
        $this->api('POST', $path, $this->owner);
        $this->assertProblem(409, 'mail.webmail_disabled');
        $this->settings(['webmail' => ['enabled' => true]]);

        $session = $this->api('POST', $path, $this->owner);
        self::assertSame(201, $this->statusCode(), json_encode($session));
        self::assertMatchesRegularExpression('#^/webmail/[A-Za-z0-9_-]{43}/$#', $session['url']);
        self::assertTrue($session['devNotice']);
        self::assertLessThanOrEqual(125, strtotime($session['expiresAt']) - time());
        $token = explode('/', $session['url'])[2];
        $logins = $this->nexusd->hosting->webmailLogins;
        self::assertSame([hash('sha256', $token)], array_keys($logins), 'the cell learns the hash, not the token');
        self::assertSame(['info@alpha.example', 120], [$logins[hash('sha256', $token)]['address'], $logins[hash('sha256', $token)]['expiresInSeconds']]);
        self::assertStringNotContainsString($token, json_encode($logins));
        self::assertStringNotContainsString('a-very-long-secret-password', json_encode([$session, $logins]));

        // the relay of the development mode shows the notice
        $this->client->request('GET', $session['url']);
        self::assertSame(200, $this->statusCode());
        self::assertStringContainsString('Entwicklungsmodus', $this->client->getResponse()->getContent());
        $this->client->request('GET', '/webmail/'.str_repeat('a', 43).'/');
        self::assertSame(404, $this->statusCode());

        // with an address of its own the link points to Roundcube and carries the token
        $this->settings(['webmail' => ['url' => 'webmail.host.example']]);
        $real = $this->api('POST', $path, $this->owner);
        self::assertStringStartsWith('https://webmail.host.example/?_nxsso=', $real['url']);
        self::assertFalse($real['devNotice']);

        // strangers see nothing, an operator needs a support grant for `mail`
        $this->api('POST', $path, $this->other);
        self::assertSame(404, $this->statusCode());
        $this->api('POST', $path, $this->operator);
        $this->assertProblem(403, 'support.access_required');
        $grant = "/subscriptions/{$this->subscription->getId()}/support-access";
        $this->api('POST', $grant, $this->owner, ['scope' => ['type' => 'subscription'], 'reason' => 'Webmail-Problem prüfen', 'durationMinutes' => 30, 'contentTypes' => ['logs']]);
        $this->api('POST', $path, $this->operator);
        $this->assertProblem(403, 'support.access_required');
        $this->api('POST', $grant, $this->owner, ['scope' => ['type' => 'subscription'], 'reason' => 'Webmail-Problem prüfen', 'durationMinutes' => 30, 'contentTypes' => ['mail']]);
        self::assertSame(201, $this->statusCode());
        $this->api('POST', $path, $this->operator);
        self::assertSame(201, $this->statusCode());
    }

    public function testWithoutAnyMailServerTheApiSaysSoAndOperatorsSetItUp(): void
    {
        $this->api('POST', '/mail/domains', $this->owner, ['domain' => 'alpha.example', 'subscriptionId' => $this->subscription->getId()]);
        self::assertSame(409, $this->statusCode());
        self::assertSame('mail.no_server', json_decode($this->client->getResponse()->getContent(), true)['code']);

        // customers cannot set it up, operators can: one local server with the defaults, the host name from the base domain
        $this->api('POST', '/mail/servers/local', $this->owner, []);
        self::assertSame(403, $this->statusCode());
        $job = $this->api('POST', '/mail/servers/local', $this->operator, []);
        self::assertSame([202, 'succeeded'], [$this->statusCode(), $job['status']], json_encode($job));
        $server = $this->api('GET', '/mail/servers/'.$job['resource']['id'], $this->operator);
        self::assertSame(['p-mail', 'local-cell', true, 'online'], [$server['name'], $server['type'], $server['isDefault'], $server['status']]);
        self::assertStringStartsWith('mail.', $server['hostname']);
        self::assertArrayHasKey('mail', $this->nexusd->hosting->platform);
        self::assertSame([25, 465, 587, 993], array_column($this->nexusd->hosting->ports, 'hostPort'));

        $this->api('POST', '/mail/servers/local', $this->operator, []);
        self::assertSame(409, $this->statusCode());
        $domain = $this->api('POST', '/mail/domains', $this->owner, ['domain' => 'alpha.example', 'subscriptionId' => $this->subscription->getId()]);
        self::assertSame([202, 'succeeded'], [$this->statusCode(), $domain['status']], json_encode($domain));
    }

    public function testAnOfflineServerStaysAnUnavailableServerNotAMissingOne(): void
    {
        $server = $this->server();
        $this->em->getRepository(\App\Entity\MailServer::class)->find($server['id'])->setStatus('error');
        $this->em->flush();
        $this->api('POST', '/mail/domains', $this->owner, ['domain' => 'alpha.example', 'subscriptionId' => $this->subscription->getId()]);
        self::assertSame(422, $this->statusCode());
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
            ['GET', $d.'/mailboxes/'.$box['id'].'/forward'], ['PUT', $d.'/mailboxes/'.$box['id'].'/forward'], ['POST', $d.'/mailboxes/'.$box['id'].'/webmail-session'], ['GET', $d.'/mailboxes/'.$box['id'].'/groupware'],
            ['GET', $d.'/spam/stats'], ['GET', $d.'/quarantine'], ['POST', $d.'/quarantine/X1234567/release'], ['DELETE', $d.'/quarantine/X1234567'],
            ['GET', $d.'/aliases'], ['POST', $d.'/aliases'], ['PATCH', $d.'/aliases/'.$alias['id']], ['DELETE', $d.'/aliases/'.$alias['id']], ['POST', $d.'/deliverability/check'],
        ] as [$method, $path]) {
            $this->api($method, $path, $this->other, ['enabled' => true]);
            self::assertSame(404, $this->statusCode(), "$method $path");
        }
        $this->api('POST', '/mail/domains', $this->other, ['domain' => 'x.example', 'subscriptionId' => $this->subscription->getId()]);
        self::assertSame(404, $this->statusCode(), 'foreign subscription');
    }
}
