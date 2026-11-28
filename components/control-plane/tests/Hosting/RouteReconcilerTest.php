<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Domain\RouteReconciler;
use App\Entity\Domain;
use App\Entity\Service;

/**
 * The white page of the temporary addresses: routes only live in the edge Caddy, so a re-created edge lost them, and services without
 * a web server (script templates) never got one. `nexus:reconcile` (step routes) brings every domain back to its desired route.
 */
final class RouteReconcilerTest extends HostingTestCase
{
    private function domain(string $host, Service $service): Domain
    {
        $domain = new Domain($this->environment, $host, $service, true);
        $domain->markVerified();
        $this->em->persist($domain);
        $this->em->flush();

        return $domain;
    }

    private function catalog(): Service
    {
        $service = new Service($this->managed($this->environment), 'kiwi', 'catalog', ['catalogId' => 'local.kiwi', 'version' => '1.0.0', 'inputs' => []]);
        $service->setCurrentDeploymentId('d2');
        $service->setStatus('online');
        $this->em->persist($service);
        $this->em->flush();

        return $service;
    }

    private function reconcile(): int
    {
        return static::getContainer()->get(RouteReconciler::class)->run();
    }

    public function testRoutesLostWithTheEdgeAreSetAgain(): void
    {
        $this->domain('a.pipercode.dev', $this->service($this->environment));
        self::assertSame(1, $this->reconcile());
        self::assertSame(80, $this->nexusd->routes['a.pipercode.dev']['port']);
        self::assertArrayNotHasKey('page', $this->nexusd->routes['a.pipercode.dev']);
        self::assertSame(0, $this->reconcile(), 'nothing to do the second time');

        $this->nexusd->routes = []; // edge re-created
        self::assertSame(1, $this->reconcile());
        self::assertArrayHasKey('a.pipercode.dev', $this->nexusd->routes);
    }

    public function testServiceWithoutWebServerGetsTheEmptySitePage(): void
    {
        $this->domain('kiwi.pipercode.dev', $this->catalog());
        $this->reconcile();
        self::assertSame('empty-site', $this->nexusd->routes['kiwi.pipercode.dev']['page']);
        self::assertSame(0, $this->reconcile());
    }

    public function testSuspendedAndDeletedEnvironmentsGetTheNotAvailablePage(): void
    {
        $this->domain('a.pipercode.dev', $this->service($this->environment));
        $this->reconcile();
        self::assertArrayNotHasKey('page', $this->nexusd->routes['a.pipercode.dev']);

        $this->environment->setStatus('suspended');
        $this->em->flush();
        self::assertSame(1, $this->reconcile());
        self::assertSame('suspended', $this->nexusd->routes['a.pipercode.dev']['page']);

        $this->environment->setStatus('pending_deletion');
        $this->em->flush();
        self::assertSame(0, $this->reconcile(), 'already the right page');
        self::assertSame('suspended', $this->nexusd->routes['a.pipercode.dev']['page']);

        $this->environment->setStatus('active');
        $this->em->flush();
        self::assertSame(1, $this->reconcile());
        self::assertArrayNotHasKey('page', $this->nexusd->routes['a.pipercode.dev']);
    }

    public function testLeftoverRouteOfADomainWithoutServiceIsRemoved(): void
    {
        $domain = $this->domain('gone.pipercode.dev', $this->service($this->environment));
        $this->reconcile();
        self::assertArrayHasKey('gone.pipercode.dev', $this->nexusd->routes);
        $domain->routeTo(null);
        $this->em->flush();
        self::assertSame(1, $this->reconcile());
        self::assertArrayNotHasKey('gone.pipercode.dev', $this->nexusd->routes); // the edge's catch-all now answers it
    }
}
