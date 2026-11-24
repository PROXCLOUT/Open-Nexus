<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Entity\Customer;
use App\Entity\Environment;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Entity\User;
use App\Tests\ApiTestCase;
use App\Tests\Support\FakeLookup;

/** Shared set-up of the hosting tests: an operator, a customer A with a subscription and environment, a customer B who must never see A's resources. */
abstract class HostingTestCase extends ApiTestCase
{
    protected User $operator;
    protected User $owner;
    protected User $other;
    protected Customer $customerA;
    protected Environment $environment;
    protected Subscription $subscription;
    protected Environment $foreign;
    protected FakeLookup $lookup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operator = $this->user('op@example.test', true);
        $this->owner = $this->user('owner@example.test');
        $this->other = $this->user('other@example.test');
        $this->customerA = $this->customer('Alpha', $this->owner);
        $this->environment = $this->environment($this->customerA, 'alpha');
        $this->subscription = $this->managed($this->environment->getSubscription());
        $this->foreign = $this->environment($this->customer('Beta', $this->other), 'beta');
        $this->lookup = static::getContainer()->get(FakeLookup::class);
    }

    /** @return array<string, mixed> */
    protected function powerDnsProvider(): array
    {
        $provider = $this->api('POST', '/dns/providers', $this->operator, ['name' => 'Own PowerDNS', 'type' => 'powerdns-local', 'isDefault' => true]);
        self::assertSame(201, $this->statusCode(), json_encode($provider));

        return $provider;
    }

    /** @return array<string, mixed> an active zone of customer A */
    protected function zone(string $domain = 'alpha.example', bool $template = true): array
    {
        $this->powerDnsProviderOnce();
        $job = $this->api('POST', '/dns/zones', $this->owner, ['domain' => $domain, 'subscriptionId' => $this->subscription->getId(), 'applyTemplate' => $template]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status'], json_encode($job));

        return $this->api('GET', '/dns/zones/'.$job['resource']['id'], $this->owner);
    }

    private function powerDnsProviderOnce(): void
    {
        $list = $this->api('GET', '/dns/providers', $this->operator);
        $list['total'] === 0 && $this->powerDnsProvider();
    }

    protected function service(Environment $environment, string $name = 'web'): Service
    {
        $service = new Service($this->managed($environment), $name, 'website', ['runtime' => 'static', 'source' => null, 'documentRoot' => '.']);
        $service->setCurrentDeploymentId('d1');
        $service->setStatus('online');
        $this->em->persist($service);
        $this->em->flush();
        $this->nexusd->services[$environment->cellId()][$service->getWorkload()] = ['kind' => 'website', 'state' => 'running', 'health' => 'healthy', 'revision' => 'r', 'restarts' => 0];

        return $service;
    }

    /** The one problem code of the last response (or null) */
    protected function problemCode(): ?string
    {
        return json_decode($this->client->getResponse()->getContent(), true)['code'] ?? null;
    }
}
