<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Domain\DomainVerifier;
use App\Entity\Domain;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Entity\User;
use App\Tests\ApiTestCase;
use App\Tests\Support\FakeDnsResolver;

final class DomainTest extends ApiTestCase
{
    private User $owner;
    private Subscription $subscription;
    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('owner@example.test');
        $this->subscription = $this->subscription($this->customer('Demo', $this->owner), 'demo');
        $this->service = new Service($this->subscription, 'web', 'website', ['runtime' => 'php', 'source' => null, 'documentRoot' => '.']);
        $this->service->setCurrentDeploymentId('d1'); // deployed
        $this->service->setStatus('online');
        $this->em->persist($this->service);
        $this->em->flush();
        $this->nexusd->services['demo']['web'] = ['kind' => 'website', 'state' => 'running', 'health' => 'healthy', 'revision' => 'r', 'restarts' => 0];
    }

    private function create(string $hostname, ?string $serviceId = null): array
    {
        return $this->api('POST', "/subscriptions/{$this->subscription->getId()}/domains", $this->owner, ['hostname' => $hostname, 'serviceId' => $serviceId ?? $this->service->getId()]);
    }

    public function testOwnershipProofComesBeforeRouting(): void
    {
        $domain = $this->create('Shop.Example.COM.');
        self::assertSame(201, $this->statusCode());
        self::assertSame('shop.example.com', $domain['hostname']);
        self::assertSame('pending', $domain['verification']['status']);
        self::assertSame('_opennexus-challenge.shop.example.com', $domain['verification']['txtName']);
        self::assertSame(32, strlen($domain['verification']['txtValue']));
        self::assertSame(['type' => 'CNAME', 'value' => 'edge.nexus.localhost'], $domain['dnsTarget']);
        self::assertSame($this->service->getId(), $domain['serviceId']);
        self::assertSame([], $this->nexusd->routes, 'not routed before the proof');

        $dns = static::getContainer()->get(FakeDnsResolver::class);
        $job = $this->api('POST', "/domains/{$domain['id']}/verify", $this->owner);
        self::assertSame(202, $this->statusCode());
        self::assertSame('pending', $this->api('GET', "/domains/{$domain['id']}", $this->owner)['verification']['status']);
        self::assertNotNull($this->api('GET', "/domains/{$domain['id']}", $this->owner)['verification']['checkedAt']);
        self::assertSame([], $this->nexusd->routes);

        $dns->records['_opennexus-challenge.shop.example.com'] = [$domain['verification']['txtValue']];
        $this->api('POST', "/domains/{$domain['id']}/verify", $this->owner);
        $verified = $this->api('GET', "/domains/{$domain['id']}", $this->owner);
        self::assertSame(['verified', null, null], [$verified['verification']['status'], $verified['verification']['txtName'], $verified['verification']['txtValue']]);
        self::assertSame('web', $this->nexusd->routes['shop.example.com']['service']);
        self::assertSame('active', $verified['certificate']);
        self::assertContains('domain.verified', array_column($this->items('/notifications', $this->owner), 'key'));

        $this->api('POST', "/domains/{$domain['id']}/verify", $this->owner);
        $this->assertProblem(409, 'domain.already_verified');
    }

    public function testRoutingFollowsTheService(): void
    {
        $domain = $this->create('a.example.com');
        $record = $this->em->find(Domain::class, $domain['id']);
        $record->markVerified();
        $this->em->flush();

        $this->api('PATCH', "/domains/{$domain['id']}", $this->owner, ['serviceId' => null]);
        self::assertSame(200, $this->statusCode());
        self::assertNull($this->api('GET', "/domains/{$domain['id']}", $this->owner)['serviceId']);
        $this->api('PATCH', "/domains/{$domain['id']}", $this->owner, ['serviceId' => $this->service->getId()]);
        self::assertArrayHasKey('a.example.com', $this->nexusd->routes);
        $this->api('PATCH', "/domains/{$domain['id']}", $this->owner, ['serviceId' => 'unknown']);
        $this->assertProblem(422, 'domain.service_invalid');

        $other = $this->subscription($this->customer('Other'), 'other');
        $foreign = new Service($other, 'x', 'website', []);
        $this->em->persist($foreign);
        $this->em->flush();
        $this->api('PATCH', "/domains/{$domain['id']}", $this->owner, ['serviceId' => $foreign->getId()]);
        $this->assertProblem(422, 'domain.service_invalid');

        $this->api('DELETE', "/domains/{$domain['id']}", $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame([], $this->nexusd->routes);
    }

    public function testReservedDuplicateAndInvalidHostnames(): void
    {
        foreach (['nexus.localhost', 'foo.nexus.localhost', 'localhost'] as $host) {
            $this->create($host);
            $this->assertProblem(422, 'domain.reserved', $host);
        }
        foreach (['not a host', 'nodot', '-a.example.com', 'a..example.com'] as $host) {
            $this->create($host);
            self::assertSame(422, $this->statusCode(), $host);
        }
        $this->create('ok.example.com');
        $this->create('ok.example.com');
        $this->assertProblem(409, 'domain.exists');
    }

    public function testDomainLimitCountsCustomerDomainsOnly(): void
    {
        $plan = $this->plan('Tiny', limits: ['maxDomains' => 1]);
        $subscription = $this->subscription($this->customer('Tiny', $this->owner), 'tiny', $plan);
        $path = "/subscriptions/{$subscription->getId()}/domains";
        $this->em->persist(new Domain($subscription, 'platform.tiny.nexus.localhost', null, true));
        $this->em->flush();

        $this->api('POST', $path, $this->owner, ['hostname' => 'one.example.com']);
        self::assertSame(201, $this->statusCode());
        $this->api('POST', $path, $this->owner, ['hostname' => 'two.example.com']);
        $this->assertProblem(409, 'limit.exceeded');
    }

    public function testUnverifiedDomainsFailAfterSevenDaysAndCanBeRetried(): void
    {
        $domain = $this->create('late.example.com');
        $verifier = static::getContainer()->get(DomainVerifier::class);

        $verifier->checkPending(new \DateTimeImmutable('+3 days'));
        self::assertSame('pending', $this->api('GET', "/domains/{$domain['id']}", $this->owner)['verification']['status']);
        $verifier->checkPending(new \DateTimeImmutable('+8 days'));
        self::assertSame('failed', $this->api('GET', "/domains/{$domain['id']}", $this->owner)['verification']['status']);
        self::assertContains('domain.verification_failed', array_column($this->items('/notifications', $this->owner), 'key'));

        $this->api('POST', "/domains/{$domain['id']}/verify", $this->owner);
        self::assertSame('pending', $this->api('GET', "/domains/{$domain['id']}", $this->owner)['verification']['status']); // new window
        self::assertCount(1, $this->items('/domains?verification=pending', $this->owner));
    }
}
