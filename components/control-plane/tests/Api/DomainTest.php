<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Domain\DomainVerifier;
use App\Entity\Domain;
use App\Entity\Service;
use App\Entity\Environment;
use App\Entity\User;
use App\Tests\ApiTestCase;
use App\Tests\Support\FakeDnsResolver;

final class DomainTest extends ApiTestCase
{
    private User $owner;
    private Environment $environment;
    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('owner@example.test');
        $this->environment = $this->environment($this->customer('Demo', $this->owner), 'demo');
        $this->service = new Service($this->environment, 'web', 'website', ['runtime' => 'php', 'source' => null, 'documentRoot' => '.']);
        $this->service->setCurrentDeploymentId('d1'); // deployed
        $this->service->setStatus('online');
        $this->em->persist($this->service);
        $this->em->flush();
        $this->nexusd->services[$this->environment->cellId()][$this->service->getWorkload()] = ['kind' => 'website', 'state' => 'running', 'health' => 'healthy', 'revision' => 'r', 'restarts' => 0];
    }

    private function create(string $hostname, ?string $serviceId = null): array
    {
        return $this->api('POST', "/environments/{$this->environment->getId()}/domains", $this->owner, ['hostname' => $hostname, 'serviceId' => $serviceId ?? $this->service->getId()]);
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
        // the job result says why the proof is missing (the wizard shows it)
        $first = $this->api('GET', '/jobs/'.$job['id'], $this->owner)['result'];
        self::assertSame(['pending', 'txt_missing'], [$first['status'], $first['reason']]);
        $dns->records['_opennexus-challenge.shop.example.com'] = ['wrong-value'];
        $wrong = $this->api('POST', "/domains/{$domain['id']}/verify", $this->owner);
        self::assertSame('txt_mismatch', $this->api('GET', '/jobs/'.$wrong['id'], $this->owner)['result']['reason']);

        $dns->records['_opennexus-challenge.shop.example.com'] = [$domain['verification']['txtValue']];
        $ok = $this->api('POST', "/domains/{$domain['id']}/verify", $this->owner);
        $okResult = $this->api('GET', '/jobs/'.$ok['id'], $this->owner)['result'];
        self::assertSame(['verified', null], [$okResult['status'], $okResult['reason']]);
        $verified = $this->api('GET', "/domains/{$domain['id']}", $this->owner);
        self::assertSame(['verified', null, null], [$verified['verification']['status'], $verified['verification']['txtName'], $verified['verification']['txtValue']]);
        self::assertSame($this->service->getWorkload(), $this->nexusd->routes['shop.example.com']['service']);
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

        $other = $this->environment($this->customer('Other'), 'other');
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
        $environment = $this->environment($this->customer('Tiny', $this->owner), 'tiny', $plan);
        $path = "/environments/{$environment->getId()}/domains";
        $this->em->persist(new Domain($environment, 'platform.tiny.nexus.localhost', null, true));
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

    public function testGlobalListFiltersAndNeverShowsOthers(): void
    {
        $this->create('mine.example.com');
        $stranger = $this->user('stranger@example.test');
        $theirs = $this->environment($this->customer('Stranger', $stranger), 'stranger');
        $this->api('POST', '/environments/'.$theirs->getId().'/domains', $stranger, ['hostname' => 'theirs.example.com']);

        self::assertSame(['mine.example.com'], array_column($this->items('/domains?environmentId='.$this->environment->getId(), $this->owner), 'hostname'));
        self::assertNotContains('theirs.example.com', array_column($this->items('/domains', $this->owner), 'hostname'));
        self::assertSame(['theirs.example.com'], array_column($this->items('/domains', $stranger), 'hostname'));
        self::assertSame(['mine.example.com'], array_column($this->items('/domains?serviceId='.$this->service->getId(), $this->owner), 'hostname'));
        $mine = $this->items('/domains', $this->owner)[0];
        self::assertSame([$this->environment->getId(), $this->environment->getProject()->getId()], [$mine['environmentId'], $mine['projectId']]);
        self::assertCount(2, $this->items('/domains', $this->user('op@example.test', true)));
    }
}
