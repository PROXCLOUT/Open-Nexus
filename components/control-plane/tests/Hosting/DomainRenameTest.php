<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Domain\DomainRenamer;
use App\Entity\DnsZone;
use App\Entity\Domain;
use App\Hosting\Dns\ZoneRecords;
use App\Tests\Support\FakeDnsResolver;

/** `renameDomain` (plan, proof, route switch, 301 redirect, DNS records, cleanup) and `Domain.dnsZoneId`. */
final class DomainRenameTest extends HostingTestCase
{
    private function envBase(): string
    {
        return '/environments/'.$this->environment->getId().'/domains';
    }

    /** @return array<string, mixed> a verified, routed domain of customer A */
    private function domain(string $hostname = 'shop.alpha.example'): array
    {
        $service = $this->service($this->environment);
        $domain = $this->api('POST', $this->envBase(), $this->owner, ['hostname' => $hostname, 'serviceId' => $service->getId()]);
        self::assertSame(201, $this->statusCode(), json_encode($domain));
        $this->em->find(Domain::class, $domain['id'])->markVerified();
        $this->em->flush();
        $this->api('PATCH', '/domains/'.$domain['id'], $this->owner, ['serviceId' => $service->getId()]); // routes it

        return $this->api('GET', '/domains/'.$domain['id'], $this->owner);
    }

    private function dns(): FakeDnsResolver
    {
        return static::getContainer()->get(FakeDnsResolver::class);
    }

    public function testPlanListsTheStepsAndChangesNothing(): void
    {
        $domain = $this->domain();
        $plan = $this->api('POST', '/domains/'.$domain['id'].'/rename', $this->owner, ['hostname' => 'www.alpha.example']);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame(
            ['plan.domain_rename_verify', 'plan.domain_rename_certificate', 'plan.domain_rename_route_switch', 'plan.domain_rename_redirect', 'plan.domain_rename_impact'],
            array_column($plan['steps'], 'key'),
        );
        self::assertSame(30, $plan['steps'][3]['params']['days']);
        self::assertSame(['www.alpha.example', 'shop.alpha.example'], [$plan['steps'][0]['params']['hostname'], $plan['steps'][0]['params']['oldHostname']]);
        self::assertFalse($plan['destructive']);

        $now = $this->api('POST', '/domains/'.$domain['id'].'/rename', $this->owner, ['hostname' => 'www.alpha.example', 'redirectDays' => 0]);
        self::assertContains('plan.domain_rename_old_route_remove', array_column($now['steps'], 'key'));
        self::assertTrue($now['destructive']);
        self::assertSame('shop.alpha.example', $this->api('GET', '/domains/'.$domain['id'], $this->owner)['hostname']);
        self::assertCount(0, $this->em->getRepository(\App\Entity\Job::class)->findBy(['type' => 'domain.rename']));
    }

    public function testErrorsAndIsolation(): void
    {
        $domain = $this->domain();
        $this->api('POST', $this->envBase(), $this->owner, ['hostname' => 'taken.alpha.example']);
        $this->api('POST', '/domains/'.$domain['id'].'/rename', $this->owner, ['hostname' => 'Taken.Alpha.Example.']);
        $this->assertProblem(409, 'domain.exists');
        $this->api('POST', '/domains/'.$domain['id'].'/rename', $this->owner, ['hostname' => 'shop.alpha.example']);
        $this->assertProblem(409, 'domain.exists');
        $this->api('POST', '/domains/'.$domain['id'].'/rename', $this->owner, ['hostname' => 'x.nexus.localhost']);
        $this->assertProblem(422, 'domain.reserved');
        $this->api('POST', '/domains/'.$domain['id'].'/rename', $this->owner, ['hostname' => 'not a host']);
        self::assertSame(422, $this->statusCode());
        $this->api('POST', '/domains/'.$domain['id'].'/rename', $this->owner, ['hostname' => 'a.alpha.example', 'redirectDays' => 400]);
        self::assertSame(422, $this->statusCode());

        // customer B never sees, plans or renames customer A's domain
        foreach ([[], ['confirm' => true]] as $extra) {
            $this->api('POST', '/domains/'.$domain['id'].'/rename', $this->other, ['hostname' => 'b.beta.example'] + $extra);
            self::assertSame(404, $this->statusCode());
        }
        // and a name that customer A wants is not B's to take over via the redirect of A
        self::assertSame('shop.alpha.example', $this->em->find(Domain::class, $domain['id'])->getHostname());
        self::assertSame([], $this->nexusd->callsOf('route.delete'));
    }

    public function testRenameWaitsForTheProofThenSwitchesAndRedirects(): void
    {
        $domain = $this->domain();
        $job = $this->api('POST', '/domains/'.$domain['id'].'/rename', $this->owner, ['hostname' => 'www.alpha.example', 'confirm' => true]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status']);
        self::assertSame('awaiting_verification', $job['result']['status']);

        // the old name keeps serving; the customer is told what to prove for the NEW name
        $waiting = $this->api('GET', '/domains/'.$domain['id'], $this->owner);
        self::assertSame(['shop.alpha.example', 'www.alpha.example'], [$waiting['hostname'], $waiting['pendingRename']['hostname']]);
        self::assertSame('_opennexus-challenge.www.alpha.example', $waiting['verification']['txtName']);
        self::assertArrayHasKey('shop.alpha.example', $this->nexusd->routes);
        self::assertArrayNotHasKey('www.alpha.example', $this->nexusd->routes);

        $this->api('POST', '/domains/'.$domain['id'].'/verify', $this->owner);
        self::assertSame(202, $this->statusCode());
        self::assertSame('shop.alpha.example', $this->api('GET', '/domains/'.$domain['id'], $this->owner)['hostname'], 'no proof yet');

        $this->dns()->records['_opennexus-challenge.www.alpha.example'] = [$waiting['verification']['txtValue']];
        $job = $this->api('POST', '/domains/'.$domain['id'].'/verify', $this->owner);
        self::assertSame('renamed', $job['result']['status'], json_encode($job));
        self::assertSame('active', $job['result']['redirect']);

        $renamed = $this->api('GET', '/domains/'.$domain['id'], $this->owner);
        self::assertSame(['www.alpha.example', null, 'verified', 'active'], [$renamed['hostname'], $renamed['pendingRename'], $renamed['verification']['status'], $renamed['certificate']]);
        self::assertSame('shop.alpha.example', $renamed['previousHostnames'][0]['hostname']);
        $until = new \DateTimeImmutable($renamed['previousHostnames'][0]['redirectUntil']);
        self::assertEqualsWithDelta(time() + 30 * 86400, $until->getTimestamp(), 120);

        $routes = $this->nexusd->routes;
        self::assertArrayNotHasKey('redirect', $routes['www.alpha.example']);
        self::assertSame(['to' => 'https://www.alpha.example', 'status' => 301], array_intersect_key($routes['shop.alpha.example']['redirect'], ['to' => 1, 'status' => 1]));
        self::assertContains('domain.renamed', array_column($this->items('/notifications', $this->owner), 'key'));

        $this->api('POST', $this->envBase(), $this->owner, ['hostname' => 'shop.alpha.example']);
        $this->assertProblem(409, 'domain.exists'); // still redirecting: taken

        // the redirect ends in nexus:reconcile after redirectUntil, not before
        $renamer = static::getContainer()->get(DomainRenamer::class);
        self::assertSame(0, $renamer->expireRedirects(new \DateTimeImmutable('+29 days')));
        self::assertArrayHasKey('shop.alpha.example', $this->nexusd->routes);
        self::assertSame(1, $renamer->expireRedirects(new \DateTimeImmutable('+31 days')));
        self::assertArrayNotHasKey('shop.alpha.example', $this->nexusd->routes);
        self::assertArrayHasKey('www.alpha.example', $this->nexusd->routes);
        $after = $this->api('GET', '/domains/'.$domain['id'], $this->owner);
        self::assertSame([['hostname' => 'shop.alpha.example', 'redirectUntil' => null]], $after['previousHostnames'], 'the history stays');
        self::assertSame(0, $renamer->expireRedirects(new \DateTimeImmutable('+40 days')));

        // once the redirect ended the name is free again
        $this->api('POST', $this->envBase(), $this->owner, ['hostname' => 'shop.alpha.example']);
        self::assertSame(201, $this->statusCode());
    }

    public function testReconcileContinuesAPendingRenameWhenTheProofArrives(): void
    {
        $domain = $this->domain();
        $this->api('POST', '/domains/'.$domain['id'].'/rename', $this->owner, ['hostname' => 'www.alpha.example', 'redirectDays' => 0, 'confirm' => true]);
        $token = $this->api('GET', '/domains/'.$domain['id'], $this->owner)['verification']['txtValue'];
        $renamer = static::getContainer()->get(DomainRenamer::class);
        self::assertSame(1, $renamer->resume());
        self::assertSame('shop.alpha.example', $this->api('GET', '/domains/'.$domain['id'], $this->owner)['hostname']);

        $this->dns()->records['_opennexus-challenge.www.alpha.example'] = [$token];
        $renamer->resume();
        $this->em->clear();
        $renamed = $this->api('GET', '/domains/'.$domain['id'], $this->owner);
        self::assertSame('www.alpha.example', $renamed['hostname']);
        self::assertNull($renamed['previousHostnames'][0]['redirectUntil']);
        self::assertArrayNotHasKey('shop.alpha.example', $this->nexusd->routes, 'redirectDays 0: the old route is gone');
        self::assertArrayHasKey('www.alpha.example', $this->nexusd->routes);
    }

    public function testAProofThatNeverComesExpiresAfterSevenDays(): void
    {
        $domain = $this->domain();
        $this->api('POST', '/domains/'.$domain['id'].'/rename', $this->owner, ['hostname' => 'www.alpha.example', 'confirm' => true]);
        static::getContainer()->get(DomainRenamer::class)->resume(new \DateTimeImmutable('+8 days'));
        $this->em->clear();
        $after = $this->api('GET', '/domains/'.$domain['id'], $this->owner);
        self::assertSame(['shop.alpha.example', null, 'verified'], [$after['hostname'], $after['pendingRename'], $after['verification']['status']]);
        self::assertContains('domain.verification_failed', array_column($this->items('/notifications', $this->owner), 'key'));
    }

    public function testManagedDnsRecordsMoveWithTheNameAndTheZoneLinkFollows(): void
    {
        $zone = $this->zone('alpha.example', false);
        $domain = $this->domain();
        self::assertSame($zone['id'], $domain['dnsZoneId']);

        $records = static::getContainer()->get(ZoneRecords::class);
        $entity = $this->em->find(DnsZone::class, $zone['id']);
        $records->add($entity, 'shop.alpha.example', 'TXT', 'v=spf1 -all', null, [], 'mail');
        $records->add($entity, 'mail._domainkey.shop.alpha.example', 'TXT', 'k=rsa; p=AAA', null, [], 'mail');
        $records->add($entity, 'shop.alpha.example', 'TXT', 'customer-own', null, [], 'user');
        $this->em->flush();

        $plan = $this->api('POST', '/domains/'.$domain['id'].'/rename', $this->owner, ['hostname' => 'www.alpha.example']);
        $dnsStep = array_values(array_filter($plan['steps'], static fn (array $s) => $s['key'] === 'plan.domain_rename_dns_records'))[0];
        self::assertSame([2, 'alpha.example'], [$dnsStep['params']['count'], $dnsStep['params']['zone']]);

        $job = $this->api('POST', '/domains/'.$domain['id'].'/rename', $this->owner, ['hostname' => 'www.alpha.example', 'confirm' => true]);
        $this->dns()->records['_opennexus-challenge.www.alpha.example'] = [$this->api('GET', '/domains/'.$domain['id'], $this->owner)['verification']['txtValue']];
        $job = $this->api('POST', '/domains/'.$domain['id'].'/verify', $this->owner);
        self::assertSame(2, $job['result']['dnsRecordsMoved'], json_encode($job));

        $names = array_map(static fn ($r) => $r['name'].'|'.$r['value'], $this->items('/dns/zones/'.$zone['id'].'/records', $this->owner));
        self::assertContains('www.alpha.example|v=spf1 -all', $names);
        self::assertContains('mail._domainkey.www.alpha.example|k=rsa; p=AAA', $names);
        self::assertContains('shop.alpha.example|customer-own', $names, 'the customer own records stay');
        self::assertNotContains('shop.alpha.example|v=spf1 -all', $names);
        self::assertSame($zone['id'], $this->api('GET', '/domains/'.$domain['id'], $this->owner)['dnsZoneId']);
    }

    public function testDnsZoneIdLinksDomainsAndZonesInAllDirections(): void
    {
        // zone first, then the domain (the domain itself and a subdomain of the registrable parent)
        $zone = $this->zone('alpha.example', false);
        $service = $this->service($this->environment);
        $sub = $this->api('POST', $this->envBase(), $this->owner, ['hostname' => 'blog.alpha.example', 'serviceId' => $service->getId()]);
        self::assertSame($zone['id'], $sub['dnsZoneId']);
        self::assertSame($zone['id'], $this->api('GET', '/domains/'.$sub['id'], $this->owner)['dnsZoneId']);
        self::assertContains($zone['id'], array_column($this->items('/domains', $this->owner), 'dnsZoneId'));

        // no zone: null
        $none = $this->api('POST', $this->envBase(), $this->owner, ['hostname' => 'www.nozone.example']);
        self::assertNull($none['dnsZoneId']);
        // the zone arrives later: the domain is linked
        $later = $this->zone('nozone.example', false);
        self::assertSame($later['id'], $this->api('GET', '/domains/'.$none['id'], $this->owner)['dnsZoneId']);

        // a closer zone wins over the parent
        $closer = $this->zone('blog.alpha.example', false);
        self::assertSame($closer['id'], $this->api('GET', '/domains/'.$sub['id'], $this->owner)['dnsZoneId']);
        // zone deleted: back to the parent, then to none
        $this->api('DELETE', '/dns/zones/'.$closer['id'], $this->owner, ['confirm' => true]);
        self::assertSame($zone['id'], $this->api('GET', '/domains/'.$sub['id'], $this->owner)['dnsZoneId']);
        $this->api('DELETE', '/dns/zones/'.$later['id'], $this->owner, ['confirm' => true]);
        self::assertNull($this->api('GET', '/domains/'.$none['id'], $this->owner)['dnsZoneId']);

        // never across customers: B's domain below A's zone is not linked
        $foreignService = $this->service($this->foreign, 'shop');
        $b = $this->api('POST', '/environments/'.$this->foreign->getId().'/domains', $this->other, ['hostname' => 'b.alpha.example', 'serviceId' => $foreignService->getId()]);
        self::assertNull($b['dnsZoneId']);
    }
}
