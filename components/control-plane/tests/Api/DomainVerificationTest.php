<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Dns\DomainVerifier;
use App\Entity\Domain;
use App\Tests\ApiTestCase;
use App\Tests\Support\FakeDnsResolver;

final class DomainVerificationTest extends ApiTestCase
{
    private FakeDnsResolver $dns;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dns = static::getContainer()->get(FakeDnsResolver::class);
    }

    /** @return array{0: \App\Entity\User, 1: array<string, mixed>} */
    private function addDomain(): array
    {
        $user = $this->user('kunde@example.test');
        $project = $this->project('Shop', $user);
        $site = $this->api('POST', '/projects/'.$project->getId().'/sites', $user, ['name' => 'Web', 'runtime' => 'php']);
        $domain = $this->api('POST', '/projects/'.$project->getId().'/domains', $user, ['hostname' => 'shop.example.com', 'siteId' => $site['id']]);
        self::assertSame(201, $this->statusCode());

        return [$user, $domain];
    }

    public function testUnverifiedDomainIsNotRoutedAndPlatformAddressIs(): void
    {
        [, $domain] = $this->addDomain();

        self::assertSame('pending', $domain['verification']['status']);
        self::assertSame('_opennexus-challenge.shop.example.com', $domain['verification']['txtName']);
        self::assertSame(32, strlen($domain['verification']['txtValue']));
        self::assertSame('CNAME', $domain['dnsTarget']['type']);
        self::assertArrayNotHasKey('shop.example.com', $this->nexusd->routes);
        self::assertCount(1, $this->nexusd->routes); // only the pre-verified platform address
    }

    public function testVerifyRoutesAfterTxtRecordAppears(): void
    {
        [$user, $domain] = $this->addDomain();

        $job = $this->api('POST', '/domains/'.$domain['id'].'/verify', $user);
        self::assertSame(202, $this->statusCode());
        self::assertSame('succeeded', $job['status'] ?? 'succeeded');
        self::assertArrayNotHasKey('shop.example.com', $this->nexusd->routes);
        $this->em->clear();
        self::assertSame('pending', $this->em->find(Domain::class, $domain['id'])->getVerificationStatus());

        $this->dns->records['_opennexus-challenge.shop.example.com'] = [$domain['verification']['txtValue']];
        $this->api('POST', '/domains/'.$domain['id'].'/verify', $user);
        self::assertSame(202, $this->statusCode());
        self::assertArrayHasKey('shop.example.com', $this->nexusd->routes);

        $listed = $this->api('GET', '/projects/'.$this->em->find(Domain::class, $domain['id'])->getProject()->getId().'/domains', $user);
        $mine = array_values(array_filter($listed, static fn ($d) => $d['hostname'] === 'shop.example.com'))[0];
        self::assertSame('verified', $mine['verification']['status']);
        self::assertSame('active', $mine['certificate']);

        $this->api('POST', '/domains/'.$domain['id'].'/verify', $user);
        self::assertSame(409, $this->statusCode());
    }

    public function testReconcileVerifiesPendingAndExpiresOldOnes(): void
    {
        [$user, $domain] = $this->addDomain();
        $verifier = static::getContainer()->get(DomainVerifier::class);

        $verifier->checkPending();
        self::assertArrayNotHasKey('shop.example.com', $this->nexusd->routes);

        $in8Days = new \DateTimeImmutable('+8 days');
        $verifier->checkPending($in8Days);
        $this->em->clear();
        self::assertSame('failed', $this->em->find(Domain::class, $domain['id'])->getVerificationStatus());
        $notes = array_values(array_filter($this->api('GET', '/notifications', $user), static fn ($n) => $n['key'] === 'domain.verification_failed'));
        self::assertCount(1, $notes);
        self::assertSame(['hostname' => 'shop.example.com'], $notes[0]['params']);

        $verifier->checkPending($in8Days); // failed ones are not checked again
        self::assertCount(1, array_filter($this->api('GET', '/notifications', $user), static fn ($n) => $n['key'] === 'domain.verification_failed'));

        // Customer asks again: fresh window, and now the record is there
        $this->dns->records['_opennexus-challenge.shop.example.com'] = [$domain['verification']['txtValue']];
        $this->api('POST', '/domains/'.$domain['id'].'/verify', $user);
        self::assertArrayHasKey('shop.example.com', $this->nexusd->routes);
    }
}
