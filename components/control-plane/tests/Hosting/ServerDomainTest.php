<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Domain\NameGenerator;
use App\Domain\ServerDomains;
use App\Domain\TemporaryAddresses;
use App\Entity\Domain;
use App\Entity\Node;
use App\Entity\ServerDomain;
use App\Entity\User;
use App\Tests\Support\FakeDnsResolver;

/** Server domains and temporary addresses (ADR-0019). */
final class ServerDomainTest extends HostingTestCase
{
    private function nodeBase(?Node $node = null): string
    {
        return '/system/nodes/'.($node ?? $this->local)->getId().'/domains';
    }

    private function dns(): FakeDnsResolver
    {
        return static::getContainer()->get(FakeDnsResolver::class);
    }

    /** @return array<string, mixed> a ready server domain connected through a Cloudflare provider */
    private function connected(string $hostname = 'apps.example.com', array $extra = [], ?Node $node = null): array
    {
        $provider = $this->api('POST', '/dns/providers', $this->operator, ['name' => 'CF '.$hostname, 'type' => 'cloudflare', 'apiToken' => 'cf-secret-token-1234']);
        $job = $this->api('POST', $this->nodeBase($node), $this->operator, ['hostname' => $hostname, 'dnsProviderId' => $provider['id'], 'zone' => 'example.com', 'confirm' => true] + $extra);
        self::assertSame(202, $this->statusCode(), json_encode($job));

        return $this->api('GET', '/server-domains/'.$job['resource']['id'], $this->operator);
    }

    /** @return list<\App\Entity\Event> */
    private function events(string $key): array
    {
        return $this->em->getRepository(\App\Entity\Event::class)->findBy(['key' => $key]);
    }

    private function deployedService(string $name = 'web'): \App\Entity\Service
    {
        return $this->service($this->environment, $name);
    }

    private function issue(\App\Entity\Service $service, array $body = [], ?User $as = null): array
    {
        return $this->api('POST', '/services/'.$service->getId().'/temporary-addresses', $as ?? $this->owner, $body);
    }

    public function testNameGeneratorMakesReadableUniqueSingleLabels(): void
    {
        $seen = [];
        for ($i = 0; $i < 500; ++$i) {
            $label = NameGenerator::unique(static fn (string $l) => !isset($seen[$l]));
            $seen[$label] = true;
            self::assertMatchesRegularExpression('/^[a-z]+-[a-z]+-[0-9a-f]{4}$/', $label);
            self::assertLessThanOrEqual(40, strlen($label));
            self::assertTrue(NameGenerator::isValid($label));
            self::assertStringNotContainsString('.', $label);
        }
        self::assertGreaterThan(490, count($seen));
    }

    public function testNameGeneratorRefusesReservedNamesAndBadSyntax(): void
    {
        foreach (['www', 'mail', 'admin', 'panel', 'api'] as $reserved) {
            self::assertTrue(NameGenerator::isReserved($reserved));
        }
        foreach (['a.b', 'Blue', '1fox', '-fox', 'fox-', 'fo', str_repeat('a', 41), 'a b', 'fox--x'] as $bad) {
            self::assertFalse(NameGenerator::isValid($bad), $bad);
        }
        self::assertTrue(NameGenerator::isValid('my-shop-2'));
        $this->expectException(\RuntimeException::class);
        NameGenerator::unique(static fn () => false); // nothing is ever free
    }

    public function testConnectManualNeedsTheTxtProofThenIsReadyWithOneWildcardCertificate(): void
    {
        $plan = $this->api('POST', $this->nodeBase(), $this->operator, ['hostname' => 'Apps.Example.com.']);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame(['plan.serverdomain_verify_txt', 'plan.serverdomain_record_manual', 'plan.serverdomain_certificate', 'plan.serverdomain_ready'], array_column($plan['steps'], 'key'));
        self::assertSame('*.apps.example.com', $plan['steps'][2]['params']['wildcard']);
        self::assertSame([], $this->items('/server-domains', $this->operator));

        $job = $this->api('POST', $this->nodeBase(), $this->operator, ['hostname' => 'apps.example.com', 'confirm' => true]);
        self::assertSame(202, $this->statusCode());
        $domain = $this->api('GET', '/server-domains/'.$job['resource']['id'], $this->operator);
        self::assertSame(['verifying', true, false], [$domain['status'], $domain['isDefault'], $domain['customerSelectable']]);
        self::assertSame('_opennexus-challenge.apps.example.com', $domain['verification']['txtName']);
        self::assertSame('*.apps.example.com', $domain['wildcard']);
        self::assertSame([], $this->nexusd->hosting->certs, 'nothing before the proof');

        $this->api('POST', '/server-domains/'.$domain['id'].'/check', $this->operator);
        self::assertSame('verifying', $this->api('GET', '/server-domains/'.$domain['id'], $this->operator)['status']);

        $this->dns()->records['_opennexus-challenge.apps.example.com'] = [$domain['verification']['txtValue']];
        $this->api('POST', '/server-domains/'.$domain['id'].'/check', $this->operator);
        // the proof is there, but without a Cloudflare API provider the edge has no DNS-01 access: a clear error, no certificate
        $failed = $this->api('GET', '/server-domains/'.$domain['id'], $this->operator);
        self::assertSame(['error', 'serverdomain.dns01_provider_missing'], [$failed['status'], $failed['lastErrorCode']], json_encode($failed));
        self::assertNotContains('edge.route.set', $this->nexusd->log);
        self::assertSame([], $this->nexusd->hosting->certs);
    }

    public function testConnectSetsTheDns01ProviderAtTheEdgeBeforeTheWildcardCertificate(): void
    {
        $domain = $this->connected();
        self::assertSame('ready', $domain['status'], json_encode($domain));
        $dns01 = array_search('edge.acme.dns01.set', $this->nexusd->log, true);
        $route = array_search('edge.route.set', $this->nexusd->log, true);
        self::assertIsInt($dns01);
        self::assertLessThan($route, $dns01, 'the provider first, then the certificate');
        self::assertSame(['provider' => 'cloudflare', 'apiToken' => 'cf-secret-token-1234'], $this->nexusd->args[$dns01], 'the decrypted token goes to nexusd only');
        $job = $this->em->getRepository(\App\Entity\Job::class)->findOneBy(['type' => 'serverdomain.connect']);
        self::assertStringNotContainsString('cf-secret-token-1234', json_encode([$job->getLog(), $job->getResult(), $job->getPayload()]));
    }

    public function testCheckOfADomainInErrorRunsTheConnectAgain(): void
    {
        $this->nexusd->failures['edge.acme.dns01.set'] = new \App\Nexusd\NexusdException('args.invalid', 400);
        $domain = $this->connected();
        self::assertSame('error', $domain['status'], json_encode($domain));
        unset($this->nexusd->failures['edge.acme.dns01.set']);
        $this->api('POST', '/server-domains/'.$domain['id'].'/check', $this->operator);
        self::assertSame('ready', $this->api('GET', '/server-domains/'.$domain['id'], $this->operator)['status'], 'Prüfen retries a failed connect');
    }

    public function testBehindTheTunnelTheDomainIsReadyWithoutAnEdgeCertificateAndPointsAtTheTunnel(): void
    {
        // found on the first real host: no ACME set up, Cloudflare terminates TLS; the domain stayed "error"
        self::getContainer()->get(\App\Hosting\Ingress\IngressSettings::class)->save(['mode' => 'tunnel', 'tunnelId' => 'eb9049ba-e606-40d5-b698-4a990aa072a1', 'configured' => true]);
        $this->lookup->records['nexus-probe.apps.example.com|CNAME'] = ['eb9049ba-e606-40d5-b698-4a990aa072a1.cfargotunnel.com'];
        $domain = $this->connected();
        self::assertSame('ready', $domain['status'], json_encode($domain));
        self::assertSame(['type' => 'CNAME', 'value' => 'eb9049ba-e606-40d5-b698-4a990aa072a1.cfargotunnel.com'], $domain['dnsTarget']);
        $this->nexusd->hosting->certs = [];
        $this->api('POST', '/server-domains/'.$domain['id'].'/check', $this->operator);
        self::assertSame('ready', $this->api('GET', '/server-domains/'.$domain['id'], $this->operator)['status'], 'no edge certificate is fine behind the tunnel');
    }

    public function testConnectThroughCloudflareWritesTheWildcardRecord(): void
    {
        $domain = $this->connected();
        self::assertSame('ready', $domain['status'], json_encode($domain));
        $written = $this->lookup->written['example.com'][0];
        self::assertSame(['*.apps.example.com', 'CNAME', ['edge.nexus.localhost']], [$written['name'], $written['type'], $written['records']]);
        self::assertSame(['type' => 'CNAME', 'value' => 'edge.nexus.localhost'], $domain['dnsTarget']);
        self::assertSame('web-myproject.apps.example.com', $domain['exampleAddress']);
    }

    public function testRejectedProviderTokenFailsTheConnect(): void
    {
        $provider = $this->api('POST', '/dns/providers', $this->operator, ['name' => 'CF', 'type' => 'cloudflare', 'apiToken' => 'cf-secret-token-1234']);
        $this->lookup->rejectedTokens['cf-secret-token-1234'] = 'dns.provider_auth_failed';
        $job = $this->api('POST', $this->nodeBase(), $this->operator, ['hostname' => 'apps.example.com', 'dnsProviderId' => $provider['id'], 'confirm' => true]);
        self::assertSame('failed', $job['status'], json_encode($job));
        $domains = $this->items($this->nodeBase(), $this->operator);
        self::assertSame(['error', 'dns.provider_auth_failed'], [$domains[0]['status'], $domains[0]['lastErrorCode']]);
        self::assertSame([], $this->nexusd->hosting->certs);
    }

    public function testConnectIsOperatorOnlyAndRefusesReservedOrOverlappingNames(): void
    {
        $this->api('POST', $this->nodeBase(), $this->owner, ['hostname' => 'apps.example.com', 'confirm' => true]);
        self::assertSame(403, $this->statusCode());
        $this->api('POST', $this->nodeBase(), $this->operator, ['hostname' => 'nexus.localhost', 'confirm' => true]);
        $this->assertProblem(422, 'domain.reserved');
        $this->api('POST', $this->nodeBase(), $this->operator, ['hostname' => 'not a host', 'confirm' => true]);
        self::assertSame(422, $this->statusCode());

        $this->connected();
        $this->api('POST', $this->nodeBase(), $this->operator, ['hostname' => 'apps.example.com', 'confirm' => true]);
        $this->assertProblem(409, 'serverdomain.exists');
        $this->api('POST', $this->nodeBase(), $this->operator, ['hostname' => 'x.apps.example.com', 'confirm' => true]);
        $this->assertProblem(409, 'serverdomain.exists');
        $this->api('POST', $this->nodeBase(), $this->operator, ['hostname' => 'example.com', 'confirm' => true]); // a parent would swallow it
        $this->assertProblem(409, 'serverdomain.exists');
    }

    public function testTemporaryAddressIsOneLabelWithoutProofAndReusesTheWildcardCertificate(): void
    {
        $server = $this->connected('apps.example.com', ['customerSelectable' => true]);
        $service = $this->deployedService();

        $first = $this->issue($service);
        self::assertSame(201, $this->statusCode(), json_encode($first));
        self::assertMatchesRegularExpression('/^[a-z]+-[a-z]+-[0-9a-f]{4}\.apps\.example\.com$/', $first['hostname']);
        self::assertSame(['temporary', $server['id'], null, 'verified', $service->getId()], [$first['kind'], $first['serverDomainId'], $first['expiresAt'], $first['verification']['status'], $first['serviceId']]);
        $own = $this->issue($service, ['label' => 'Mein-Shop']);
        self::assertSame('mein-shop.apps.example.com', $own['hostname']);
        self::assertCount(1, explode('.', explode('.apps.example.com', $own['hostname'])[0]), 'a single label');

        // routed like any domain, but no certificate of its own: the wildcard is the only one
        self::assertSame($service->getWorkload(), $this->nexusd->routes[$own['hostname']]['service']);
        self::assertSame(['*.apps.example.com'], array_keys($this->nexusd->hosting->certs));
        self::assertSame('active', $this->api('GET', '/domains/'.$own['id'], $this->owner)['certificate']);
        self::assertSame(2, $this->api('GET', '/server-domains/'.$server['id'], $this->operator)['temporaryAddresses']);

        $this->issue($service, ['label' => 'mein-shop']);
        $this->assertProblem(409, 'domain.exists');
        foreach (['www', 'admin', 'mail', 'panel', 'api'] as $reserved) {
            $this->issue($service, ['label' => $reserved]);
            $this->assertProblem(422, 'domain.reserved', $reserved);
        }
        foreach (['a.b', 'ab', 'Mit Leerzeichen', '-x-', 'x--y'] as $bad) {
            $this->issue($service, ['label' => $bad]);
            self::assertSame(422, $this->statusCode(), $bad);
        }
    }

    public function testNoOwnershipProofNeededButNobodyCanClaimNamesBelowAServerDomain(): void
    {
        $this->connected();
        $this->api('POST', '/environments/'.$this->environment->getId().'/domains', $this->owner, ['hostname' => 'shop.apps.example.com']);
        $this->assertProblem(422, 'domain.reserved');
        $this->api('POST', '/environments/'.$this->environment->getId().'/domains', $this->owner, ['hostname' => 'apps.example.com']);
        $this->assertProblem(422, 'domain.reserved');
    }

    public function testCustomersOnlyUseReleasedDomainsOfTheNodeThatHostsTheirEnvironment(): void
    {
        $server = $this->connected();
        $service = $this->deployedService();

        $this->issue($service);
        $this->assertProblem(422, 'serverdomain.not_available'); // not released for customers
        self::assertSame([], $this->items('/server-domains', $this->owner));

        $this->api('PATCH', '/server-domains/'.$server['id'], $this->operator, ['customerSelectable' => true]);
        $listed = $this->items('/server-domains?serviceId='.$service->getId(), $this->owner);
        self::assertSame([$server['id']], array_column($listed, 'id'));
        self::assertArrayNotHasKey('dnsProviderId', $listed[0], 'customers do not see provider details');
        self::assertArrayNotHasKey('verification', $listed[0]);
        self::assertSame([$server['id']], array_column($this->items('/server-domains', $this->other), 'id'), 'every customer with a project on that node');
        self::assertSame([], $this->items('/server-domains', $this->user('nobody@example.test')), 'no project, no node');
        $this->issue($service, ['serverDomainId' => $server['id']]);
        self::assertSame(201, $this->statusCode());

        // a domain of another node is not available, even when released
        $worker = new Node('worker', ['web'], 'http://10.77.0.2:7701', false, null, 'online');
        $this->em->persist($worker);
        $this->em->flush();
        $this->fleet->for($worker);
        $foreign = $this->connected('other.example.net', ['customerSelectable' => true], $worker);
        $this->issue($service, ['serverDomainId' => $foreign['id']]);
        $this->assertProblem(422, 'serverdomain.not_available');
        $this->api('GET', '/server-domains/'.$server['id'], $this->owner);
        self::assertSame(403, $this->statusCode());

        // the operator may use any ready domain of the node, released or not
        $this->api('PATCH', '/server-domains/'.$server['id'], $this->operator, ['customerSelectable' => false]);
        $this->issue($service, ['serverDomainId' => $server['id']], $this->operator);
        self::assertSame(201, $this->statusCode());
        $this->issue($service);
        $this->assertProblem(422, 'serverdomain.not_available');
    }

    public function testTheLimitCountsOnlyAddressesCustomersIssueThemselves(): void
    {
        $this->connected('apps.example.com', ['customerSelectable' => true]);
        $service = $this->deployedService();
        $subscription = $this->managed($this->subscription);
        self::assertSame(5, $subscription->effectiveLimits()['maxTemporaryAddresses'], 'optional: existing plans follow the default');
        $subscription->setLimitOverrides(['maxTemporaryAddresses' => 1]);
        $this->em->flush();
        $this->issue($service);
        self::assertSame(201, $this->statusCode());
        $this->issue($service);
        $this->assertProblem(409, 'limit.exceeded');
        self::assertSame('maxTemporaryAddresses', $this->lastProblem()['params']['limit']);
        $this->issue($service, [], $this->operator);
        $this->assertProblem(409, 'limit.exceeded'); // the limit is the customer's, whoever issues
    }

    public function testExpiryReminderRemovalAndExtension(): void
    {
        $this->connected('apps.example.com', ['customerSelectable' => true]);
        $service = $this->deployedService();
        $past = gmdate('c', time() - 60);
        $this->issue($service, ['expiresAt' => $past]);
        $this->assertProblem(422, 'validation.failed');
        $this->issue($service, ['expiresAt' => gmdate('c', time() + 400 * 86400)]);
        $this->assertProblem(422, 'validation.failed');

        $address = $this->issue($service, ['label' => 'short-lived', 'expiresAt' => gmdate('c', time() + 2 * 86400)]);
        self::assertSame(201, $this->statusCode());
        self::assertNotNull($address['expiresAt']);
        $forever = $this->issue($service, ['label' => 'forever']);
        self::assertNull($forever['expiresAt']);
        self::assertArrayHasKey('short-lived.apps.example.com', $this->nexusd->routes);

        $temporary = static::getContainer()->get(TemporaryAddresses::class);
        self::assertSame(0, $temporary->expire(new \DateTimeImmutable('+1 day')));
        self::assertSame(0, $temporary->expire(new \DateTimeImmutable('+1 day +1 hour')), 'the reminder is sent once');
        self::assertCount(1, $this->events('domain.temporary_expiring'));
        self::assertContains('domain.temporary_expiring', array_column($this->items('/notifications', $this->owner), 'key'));

        // extended: a new end, a new reminder, nothing removed
        $extended = $this->api('POST', '/domains/'.$address['id'].'/extend', $this->owner, ['expiresAt' => gmdate('c', time() + 10 * 86400)]);
        self::assertSame(200, $this->statusCode(), json_encode($extended));
        self::assertSame(0, $temporary->expire(new \DateTimeImmutable('+3 days')));
        self::assertArrayHasKey('short-lived.apps.example.com', $this->nexusd->routes);

        // ended: route gone, address gone, event
        self::assertSame(1, $temporary->expire(new \DateTimeImmutable('+11 days')));
        self::assertArrayNotHasKey('short-lived.apps.example.com', $this->nexusd->routes);
        self::assertArrayHasKey('forever.apps.example.com', $this->nexusd->routes);
        self::assertNull($this->em->getRepository(Domain::class)->findOneBy(['hostname' => 'short-lived.apps.example.com']));
        self::assertCount(1, $this->events('domain.temporary_expired'));
        self::assertSame(0, $temporary->expire(new \DateTimeImmutable('+12 days')));

        // clearing the end; a normal domain cannot be extended
        $this->api('POST', '/domains/'.$forever['id'].'/extend', $this->owner, ['expiresAt' => null]);
        self::assertNull($this->api('GET', '/domains/'.$forever['id'], $this->owner)['expiresAt']);
        $plain = $this->api('POST', '/environments/'.$this->environment->getId().'/domains', $this->owner, ['hostname' => 'shop.alpha.example']);
        $this->api('POST', '/domains/'.$plain['id'].'/extend', $this->owner, ['expiresAt' => null]);
        $this->assertProblem(409, 'domain.not_temporary');
        $this->api('POST', '/domains/'.$forever['id'].'/extend', $this->other, ['expiresAt' => null]);
        self::assertSame(404, $this->statusCode());
    }

    public function testReadyServerDomainBecomesTheDefaultAddressOfServicesWithoutAnotherDomain(): void
    {
        $env = '/environments/'.$this->environment->getId().'/services';
        $this->api('POST', $env, $this->owner, ['name' => 'plain', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $this->api('POST', $env, $this->owner, ['name' => 'own', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $this->api('POST', $env, $this->owner, ['name' => 'db', 'kind' => 'database', 'database' => ['engine' => 'postgres']]);
        $own = $this->em->getRepository(\App\Entity\Service::class)->findOneBy(['name' => 'own']);
        $this->em->persist(new Domain($own->getEnvironment(), 'shop.customer.test', $own));
        $this->em->flush();

        $worker = new Node('worker', ['web'], 'http://10.77.0.2:7701', false, null, 'online');
        $this->em->persist($worker);
        $this->em->flush();
        $this->fleet->for($worker);

        $this->connected('apps.example.com', ['customerSelectable' => false]);
        $temporary = fn (string $name) => array_values(array_filter(
            $this->em->getRepository(Domain::class)->findBy(['service' => $this->em->getRepository(\App\Entity\Service::class)->findOneBy(['name' => $name])]),
            static fn (Domain $d) => $d->isTemporary(),
        ));
        $this->em->clear();
        $addresses = $temporary('plain');
        self::assertCount(1, $addresses, 'the connect job backfills');
        self::assertTrue($addresses[0]->isAutoIssued());
        self::assertNull($addresses[0]->getExpiresAt());
        self::assertCount(0, $temporary('own'), 'a custom domain is the address');
        self::assertCount(0, $temporary('db'), 'databases have no address');

        // idempotent: connect/check/default again and the reconcile run issue nothing more
        $node = $this->em->getRepository(Node::class)->find($this->local->getId());
        $backfill = static::getContainer()->get(TemporaryAddresses::class);
        self::assertSame(0, $backfill->backfill($node));
        self::assertCount(1, $temporary('plain'));

        // scoping: a ready domain on another node touches nothing here
        $this->connected('other.example.net', [], $this->em->getRepository(Node::class)->findOneBy(['name' => 'worker']));
        self::assertCount(1, $temporary('plain'));
    }

    public function testSettingAnotherDefaultBackfillsServicesThatLostNothingButHaveNoAddress(): void
    {
        $first = $this->connected();
        $second = $this->connected('second.example.net');
        $service = $this->deployedService('late'); // created without an automatic address (e.g. imported)
        $this->api('PATCH', '/server-domains/'.$second['id'], $this->operator, ['isDefault' => true]);
        $addresses = array_filter($this->em->getRepository(Domain::class)->findBy(['service' => $service]), static fn (Domain $d) => $d->isTemporary());
        self::assertCount(1, $addresses);
        self::assertStringEndsWith('.second.example.net', array_values($addresses)[0]->getHostname());
        self::assertNotSame($first['id'], $second['id']);
    }

    public function testNewServicesGetATemporaryAddressOnTheDefaultServerDomainElseThePlatformAddress(): void
    {
        $env = '/environments/'.$this->environment->getId().'/services';
        $this->api('POST', $env, $this->owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        self::assertSame(202, $this->statusCode());
        $before = $this->em->getRepository(Domain::class)->findAll();
        self::assertSame('web.alpha.nexus.localhost', $before[0]->getHostname(), 'fallback without a server domain');
        self::assertSame('platform', $before[0]->kind());

        $this->connected();
        $this->connected('second.example.net');
        $this->api('POST', $env, $this->owner, ['name' => 'shop', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $domains = $this->em->getRepository(Domain::class)->findAll();
        $auto = array_values(array_filter($domains, static fn (Domain $d) => $d->isTemporary()));
        self::assertCount(2, $auto, 'the earlier service was backfilled, the new one got its address at creation');
        $auto = array_values(array_filter($auto, static fn (Domain $d) => $d->getService()?->getName() === 'shop'));
        self::assertSame('shop-alpha.apps.example.com', $auto[0]->getHostname(), 'one label <service>-<project> on the default (first) server domain');
        self::assertTrue($auto[0]->isAutoIssued());
        self::assertTrue($auto[0]->isVerified());
        self::assertNull($auto[0]->getExpiresAt());
    }

    public function testOnlyOneDefaultPerNodeAndTheDefaultCannotBeUnset(): void
    {
        $a = $this->connected();
        $b = $this->connected('second.example.net');
        self::assertSame([true, false], [$a['isDefault'], $b['isDefault']]);
        $this->api('PATCH', '/server-domains/'.$a['id'], $this->operator, ['isDefault' => false]);
        $this->assertProblem(409, 'serverdomain.default_required');
        $this->api('PATCH', '/server-domains/'.$b['id'], $this->operator, ['isDefault' => true]);
        self::assertSame([false, true], array_column($this->items($this->nodeBase(), $this->operator), 'isDefault'));
    }

    public function testHealthCheckMarksAMissingRecordAndRecovers(): void
    {
        $domain = $this->connected();
        $this->lookup->records['nexus-probe.apps.example.com|CNAME'] = ['edge.nexus.localhost'];
        $this->api('POST', '/server-domains/'.$domain['id'].'/check', $this->operator);
        self::assertSame(202, $this->statusCode());
        $checked = $this->api('GET', '/server-domains/'.$domain['id'], $this->operator);
        self::assertSame(['ready', 'ok', 'issued'], [$checked['status'], $checked['record']['status'], $checked['certificate']['status']]);

        unset($this->lookup->records['nexus-probe.apps.example.com|CNAME']);
        $this->api('POST', '/server-domains/'.$domain['id'].'/check', $this->operator);
        $broken = $this->api('GET', '/server-domains/'.$domain['id'], $this->operator);
        self::assertSame(['error', 'missing', 'serverdomain.record_missing'], [$broken['status'], $broken['record']['status'], $broken['lastErrorCode']]);
        self::assertContains('server_domain.unhealthy', array_column($this->items('/notifications', $this->operator), 'key'));

        $this->lookup->records['nexus-probe.apps.example.com|A'] = ['203.0.113.7'];
        static::getContainer()->get(ServerDomains::class)->reconcile(); // the periodic run
        self::assertSame('ready', $this->api('GET', '/server-domains/'.$domain['id'], $this->operator)['status']);
    }

    public function testDisconnectPlanNamesTheAddressesAndTheJobRemovesEverything(): void
    {
        $domain = $this->connected('apps.example.com', ['customerSelectable' => true]);
        $service = $this->deployedService();
        $address = $this->issue($service, ['label' => 'one']);
        $this->issue($service, ['label' => 'two']);

        $plan = $this->api('DELETE', '/server-domains/'.$domain['id'], $this->operator);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['plan.serverdomain_disconnect_addresses', 'plan.serverdomain_disconnect_certificate', 'plan.serverdomain_disconnect_record'], array_column($plan['steps'], 'key'));
        self::assertSame(2, $plan['steps'][0]['params']['count']);
        self::assertTrue($plan['destructive']);
        self::assertSame(2, $this->api('GET', '/server-domains/'.$domain['id'], $this->operator)['temporaryAddresses'], 'a plan changes nothing');

        $this->api('DELETE', '/server-domains/'.$domain['id'], $this->owner, ['confirm' => true]);
        self::assertSame(403, $this->statusCode());
        $this->api('DELETE', '/server-domains/'.$domain['id'], $this->operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertNull($this->em->getRepository(ServerDomain::class)->find($domain['id']));
        self::assertNull($this->em->getRepository(Domain::class)->find($address['id']));
        self::assertSame([], $this->nexusd->routes);
        self::assertSame([], $this->nexusd->hosting->certs);
        self::assertContains(['example.com', '*.apps.example.com|CNAME'], $this->lookup->deleted);
    }

    public function testRenamingATemporaryAddressToOwnDomainEndsTheLease(): void
    {
        $this->connected('apps.example.com', ['customerSelectable' => true]);
        $service = $this->deployedService();
        $address = $this->issue($service, ['label' => 'draft', 'expiresAt' => gmdate('c', time() + 86400)]);
        $this->dns()->records['_opennexus-challenge.shop.alpha.example'] = [];
        $this->api('POST', '/domains/'.$address['id'].'/rename', $this->owner, ['hostname' => 'shop.alpha.example', 'redirectDays' => 0]);
        self::assertSame(200, $this->statusCode(), json_encode($this->lastProblem()));
        $domain = $this->em->find(Domain::class, $address['id']);
        $domain->startRename('shop.alpha.example', 0, true);
        $domain->applyRename('shop.alpha.example', false, null);
        self::assertSame(['custom', null, null], [$domain->kind(), $domain->getServerDomainId(), $domain->getExpiresAt()]);
    }

    public function testAServerDomainMayBeExactlyOneLabelBelowTheBaseDomainOnly(): void
    {
        $this->api('POST', $this->nodeBase(), $this->operator, ['hostname' => 'nexus.localhost', 'confirm' => true]); // the base domain itself
        $this->assertProblem(422, 'domain.reserved');
        $this->api('POST', $this->nodeBase(), $this->operator, ['hostname' => 'a.b.nexus.localhost', 'confirm' => true]); // deeper
        $this->assertProblem(422, 'domain.reserved');
        $this->api('POST', $this->nodeBase(), $this->operator, ['hostname' => 'web.alpha.nexus.localhost', 'confirm' => true]);
        $this->assertProblem(422, 'domain.reserved');

        $domain = $this->connected('apps.nexus.localhost', ['zone' => 'nexus.localhost']);
        self::assertSame('ready', $domain['status'], json_encode($domain));
        $this->api('POST', $this->nodeBase(), $this->operator, ['hostname' => 'apps.nexus.localhost', 'confirm' => true]);
        $this->assertProblem(409, 'serverdomain.exists');
        // customers still cannot take anything below the base domain or the server domain
        $this->api('POST', '/environments/'.$this->environment->getId().'/domains', $this->owner, ['hostname' => 'apps.nexus.localhost']);
        $this->assertProblem(422, 'domain.reserved');
    }

    public function testTheLabelOfAProjectSlugCannotBecomeAServerDomain(): void
    {
        $this->api('POST', $this->nodeBase(), $this->operator, ['hostname' => 'alpha.nexus.localhost', 'confirm' => true]); // the project `alpha` has addresses <svc>.alpha.<base>
        $this->assertProblem(409, 'serverdomain.slug_in_use');
        self::assertCount(0, $this->em->getRepository(ServerDomain::class)->findAll());
    }

    public function testAnExistingHostnameAtOrBelowTheNameBlocksTheServerDomain(): void
    {
        $service = $this->deployedService();
        $this->em->persist(new Domain($this->managed($service->getEnvironment()), 'web.shop.nexus.localhost', $this->managed($service), true));
        $this->em->flush();
        $this->api('POST', $this->nodeBase(), $this->operator, ['hostname' => 'shop.nexus.localhost', 'confirm' => true]);
        $this->assertProblem(409, 'serverdomain.namespace_in_use');

        $this->em->persist(new Domain($this->managed($service->getEnvironment()), 'docs.nexus.localhost', $this->managed($service), true));
        $this->em->flush();
        $this->api('POST', $this->nodeBase(), $this->operator, ['hostname' => 'docs.nexus.localhost', 'confirm' => true]);
        $this->assertProblem(409, 'serverdomain.namespace_in_use');
    }

    public function testProjectsCannotTakeTheLabelOfAServerDomainAsSlug(): void
    {
        $this->connected('apps.nexus.localhost', ['zone' => 'nexus.localhost']);
        $path = '/subscriptions/'.$this->subscription->getId().'/projects';
        $this->api('POST', $path, $this->owner, ['name' => 'Apps', 'slug' => 'apps']);
        $this->assertProblem(409, 'project.slug_reserved');
        $this->api('PATCH', '/projects/'.$this->environment->getProject()->getId(), $this->owner, ['slug' => 'apps']);
        $this->assertProblem(409, 'project.slug_reserved');
        // a generated slug skips the name
        $job = $this->api('POST', $path, $this->owner, ['name' => 'Apps']);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('apps-2', $this->api('GET', '/projects/'.$job['resource']['id'], $this->owner)['slug']);
    }

    public function testHostnamePolicyKnowsTheOneLabelBelowTheBaseDomain(): void
    {
        $policy = new \App\Domain\HostnamePolicy('example.com', 'https://panel.example.com:4200');
        self::assertSame('apps', $policy->serverDomainLabel('apps.example.com'));
        self::assertSame('apps', $policy->serverDomainLabel('APPS.example.com.'));
        foreach (['example.com', 'panel.example.com', 'a.apps.example.com', 'apps.example.org', 'notexample.com'] as $no) {
            self::assertNull($policy->serverDomainLabel($no), $no);
        }
    }

    public function testAutomaticAddressesAreOneLabelAndFallBackToTheServiceIdWhenTakenOrTooLong(): void
    {
        $taken = $this->deployedService('web');
        $this->connected('apps.example.com'); // the connect job backfills the existing service
        $address = fn (\App\Entity\Service $s) => array_values(array_filter($this->em->getRepository(Domain::class)->findBy(['service' => $s->getId()]), static fn (Domain $d) => $d->isTemporary()))[0]->getHostname();
        self::assertSame('web-alpha.apps.example.com', $address($taken));

        $addresses = static::getContainer()->get(TemporaryAddresses::class);
        $serverDomain = $this->em->getRepository(ServerDomain::class)->findOneBy(['hostname' => 'apps.example.com']);
        $second = $this->deployedService('web2');
        $label = $addresses->automaticLabel($this->em->find(\App\Entity\Service::class, $second->getId()), $serverDomain);
        self::assertSame('web2-alpha', $label);
        $this->em->persist(new Domain($this->managed($second->getEnvironment()), 'web2-alpha.apps.example.com', $this->managed($second), true));
        $this->em->flush();
        $label = $addresses->automaticLabel($this->em->find(\App\Entity\Service::class, $second->getId()), $serverDomain);
        self::assertSame('web2-alpha-'.strtolower(substr($second->getId(), -6)), $label, 'taken: shortened form plus the end of the service id');

        $long = $this->deployedService(str_repeat('a', 60));
        $label = $addresses->automaticLabel($this->em->find(\App\Entity\Service::class, $long->getId()), $serverDomain);
        self::assertLessThanOrEqual(63, strlen($label));
        self::assertMatchesRegularExpression('/^a+-[0-9a-z]{6}$/', $label);
        self::assertStringEndsWith(strtolower(substr($long->getId(), -6)), $label);
    }
}
