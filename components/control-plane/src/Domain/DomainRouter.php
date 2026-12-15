<?php

declare(strict_types=1);

namespace App\Domain;

use App\Entity\Domain;
use App\Entity\Job;
use App\Entity\Service;
use App\Hosting\Ingress\IngressSettings;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use App\Service\WebSettings;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Keeps the edge routes (`route.set`) in line with the domains. A route needs a deployed service
 * (nexusd answers `service.not_found` otherwise), so services deploy first and are routed afterwards.
 */
final readonly class DomainRouter
{
    public function __construct(private EntityManagerInterface $em, private Cells $cells, private IngressSettings $ingress)
    {
    }

    /** Environment states in which the edge answers with the "not available" page instead of forwarding */
    private const UNAVAILABLE = ['suspended', 'quarantined', 'pending_deletion', 'deleting'];

    /**
     * What the edge should do for the domain: `none` (no route), `skip` (not routable yet: no deployment), `route` (forward to the
     * service) or `page` (answer with a default page: maintenance, not available, empty website without a web server).
     *
     * @return array{action: 'none'|'skip'|'route'|'page', page?: string, args?: array<string, mixed>}
     */
    public function desired(Domain $domain): array
    {
        if ($domain->getStackId() !== null) {
            return $this->desiredForStack($domain);
        }
        $service = $domain->getService();
        if ($service === null || !$domain->isVerified()) {
            return ['action' => 'none'];
        }
        $service = $this->routeTarget($service);
        if ($service->isDatabase() || $service->getCurrentDeploymentId() === null) {
            return ['action' => 'skip'];
        }
        $args = ['host' => $domain->getHostname(), 'service' => $service->getWorkload(), 'port' => $service->routePort() ?? 80];
        if (in_array($domain->getEnvironment()->getStatus(), self::UNAVAILABLE, true)) {
            return ['action' => 'page', 'page' => 'suspended', 'args' => $args + ['page' => 'suspended']];
        }
        if ($service->routePort() === null) { // a script template or other service without a web server: nothing to forward to
            return ['action' => 'page', 'page' => 'empty-site', 'args' => $args + ['page' => 'empty-site']];
        }
        if (($service->getSpec()['maintenance'] ?? false) === true) {
            return ['action' => 'page', 'page' => 'maintenance', 'args' => $args + ['page' => 'maintenance']]; // the edge answers with the maintenance page instead of forwarding
        }
        if (($options = WebSettings::routeOptions($service->getSpec(), $this->ingress->mode() === 'tunnel')) !== null) {
            $args['options'] = $options; // always the complete set: a route.set without options removes them
        }

        return ['action' => 'route', 'args' => $args];
    }

    /**
     * A domain of an operator stack (ADR-0030): the stack has exactly one routed service; its port is part of the stack's decisions. `skip` until the
     * first revision runs (nexusd answers `service.not_found` before), `none` while the stack has no route or the domain is not verified.
     *
     * @return array{action: 'none'|'skip'|'route'|'page', page?: string, args?: array<string, mixed>}
     */
    private function desiredForStack(Domain $domain): array
    {
        $stack = $this->em->find(\App\Entity\Stack::class, (string) $domain->getStackId());
        $route = $stack?->getConfig()['route'] ?? null;
        if ($stack === null || !$domain->isVerified() || !is_array($route) || !isset($route['port'])) {
            return ['action' => 'none'];
        }
        if ($stack->getCurrentRevisionId() === null || in_array($stack->getStatus(), ['draft', 'deleting'], true)) {
            return ['action' => 'skip'];
        }
        $args = ['host' => $domain->getHostname(), 'service' => $stack->getWorkload(), 'port' => (int) $route['port']];
        if (in_array($domain->getEnvironment()->getStatus(), self::UNAVAILABLE, true)) {
            return ['action' => 'page', 'page' => 'suspended', 'args' => $args + ['page' => 'suspended']];
        }

        return ['action' => 'route', 'args' => $args];
    }

    /** Routes one domain to its service, or removes the route when it has none. Idempotent. */
    public function sync(Domain $domain, ?Job $job = null): void
    {
        $environment = $domain->getEnvironment();
        $want = $this->desired($domain);
        if ($want['action'] === 'none') {
            $this->cells->idempotent($environment, 'route.delete', ['host' => $domain->getHostname()], $job?->step('route.delete:'.$domain->getHostname()));
            $domain->setCertificate('pending');
        } elseif ($want['action'] !== 'skip') {
            try {
                $route = $this->cells->call($environment, 'route.set', $want['args'], $job?->step('route.set:'.$domain->getHostname()));
            } catch (NexusdException $e) {
                if ($want['action'] !== 'page' || !in_array($e->httpStatus, [404, 409], true)) {
                    throw $e;
                }
                // the cell or service is already gone (deletion): the edge falls back to its "not assigned" page
                $this->cells->idempotent($environment, 'route.delete', ['host' => $domain->getHostname()], $job?->step('route.delete:'.$domain->getHostname()));
                $route = [];
            }
            $domain->setCertificate(($route['tls'] ?? 'pending') === 'active' ? 'active' : 'pending');
        }
        $this->em->flush();
    }

    /**
     * After a deployment: route every verified domain of the service. A stack website also routes the domains of its stack
     * (they point to it, see routeTarget), so maintenance and web settings reach them too.
     */
    /** Routes the verified domains of a stack (after a deployment, or when its route changed). */
    public function syncStack(\App\Entity\Stack $stack, Job $job): void
    {
        foreach ($this->em->getRepository(Domain::class)->findBy(['stackId' => $stack->getId()]) as $domain) {
            $this->sync($domain, $job);
        }
    }

    public function syncService(Service $service, Job $job): void
    {
        $services = [$service];
        if ($service->getStackParentId() !== null && ($parent = $this->em->find(Service::class, $service->getStackParentId())) !== null
            && $this->routeTarget($parent) === $service) {
            $services[] = $parent;
        }
        foreach ($services as $owner) {
            foreach ($this->em->getRepository(Domain::class)->findBy(['service' => $owner]) as $domain) {
                $this->sync($domain, $job);
            }
        }
    }

    /**
     * The service a domain is forwarded to. A store stack (e.g. an app plus database plus website) has no web server of its
     * own: its install script runs in the website cell, so the stack's domains go to the stack website.
     */
    private function routeTarget(Service $service): Service
    {
        $websiteId = $service->getSpec()['stack']['websiteId'] ?? null;
        if (!is_string($websiteId) || $service->routePort() !== null) {
            return $service;
        }
        $website = $this->em->find(Service::class, $websiteId);

        return $website instanceof Service && $website->getStackParentId() === $service->getId() ? $website : $service;
    }
}
