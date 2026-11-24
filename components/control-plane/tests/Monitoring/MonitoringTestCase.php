<?php

declare(strict_types=1);

namespace App\Tests\Monitoring;

use App\Entity\Domain;
use App\Entity\Environment;
use App\Entity\Event;
use App\Entity\Monitor;
use App\Entity\Service;
use App\Entity\User;
use App\Monitoring\ProbeResult;
use App\Tests\ApiTestCase;

/** Shared fixtures of the monitoring tests: an operator, two customers with an environment and a verified, routed domain each. */
abstract class MonitoringTestCase extends ApiTestCase
{
    protected User $operator;
    protected User $owner;
    protected User $other;
    protected Environment $environment;
    protected Environment $foreign;
    protected Domain $domain;
    protected Domain $foreignDomain;
    protected FakeProbe $probe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operator = $this->user('op@example.test', operator: true);
        $this->owner = $this->user('owner@example.test');
        $this->other = $this->user('other@example.test');
        $this->environment = $this->environment($this->customer('Demo', $this->owner), 'demo');
        $this->foreign = $this->environment($this->customer('Fremd', $this->other), 'fremd');
        $this->domain = $this->domain($this->environment, 'www.demo-site.test');
        $this->foreignDomain = $this->domain($this->foreign, 'www.fremd-site.test');
        $this->probe = static::getContainer()->get(FakeProbe::class);
        $this->managedMonitors(false);
    }

    /** Managed monitors for routed domains are on by default; most tests want to see only their own monitors */
    protected function managedMonitors(bool $on): void
    {
        static::getContainer()->get(\App\System\Settings::class)->setJson('monitoring', ['autoMonitorDomains' => $on]);
    }

    protected function domain(Environment $environment, string $hostname, bool $verified = true): Domain
    {
        $service = new Service($this->managed($environment), 'web-'.substr(md5($hostname), 0, 6), 'website', ['runtime' => 'php', 'source' => null, 'documentRoot' => '.']);
        $this->em->persist($service);
        $domain = new Domain($this->managed($environment), $hostname, $service);
        $verified && $domain->markVerified();
        $this->em->persist($domain);
        $this->em->flush();

        return $domain;
    }

    /** @param array<string, mixed> $override @return array<string, mixed> the created monitor */
    protected function http(?User $as = null, array $override = []): array
    {
        $body = $override + [
            'name' => 'Website', 'type' => 'http', 'scope' => ['type' => 'domain', 'id' => $this->domain->getId()],
            'spec' => ['url' => 'https://'.$this->domain->getHostname().'/'], 'intervalSeconds' => 60, 'failuresBeforeDown' => 2,
        ];
        $monitor = $this->api('POST', '/monitors', $as ?? $this->owner, $body);
        self::assertSame(201, $this->statusCode(), json_encode($monitor));

        return $monitor;
    }

    protected function monitor(string $id): Monitor
    {
        $this->em->clear();

        return $this->em->find(Monitor::class, $id);
    }

    /** @return list<Event> */
    protected function events(string $key): array
    {
        $this->em->clear();

        return $this->em->getRepository(Event::class)->findBy(['key' => $key]);
    }

    protected function failed(string $error = 'timeout'): ProbeResult
    {
        return ProbeResult::failed($error);
    }
}
