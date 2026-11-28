<?php

declare(strict_types=1);

namespace App\Domain;

use App\Entity\Domain;
use App\Entity\Job;
use App\Entity\Service;
use App\Hosting\Ingress\IngressSettings;
use App\Nexusd\Cells;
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

    /** Routes one domain to its service, or removes the route when it has none. Idempotent. */
    public function sync(Domain $domain, Job $job): void
    {
        $environment = $domain->getEnvironment();
        $service = $domain->getService();
        if ($service === null || !$domain->isVerified()) {
            $this->cells->idempotent($environment, 'route.delete', ['host' => $domain->getHostname()], $job->step('route.delete:'.$domain->getHostname()));
            $domain->setCertificate('pending');
        } elseif ($service->getCurrentDeploymentId() !== null && $service->routePort() !== null) {
            $args = ['host' => $domain->getHostname(), 'service' => $service->getWorkload(), 'port' => $service->routePort()];
            if (($service->getSpec()['maintenance'] ?? false) === true) {
                $args['page'] = 'maintenance'; // the edge answers with the maintenance page instead of forwarding
            } elseif (($options = WebSettings::routeOptions($service->getSpec(), $this->ingress->mode() === 'tunnel')) !== null) {
                $args['options'] = $options; // always the complete set: a route.set without options removes them
            }
            $route = $this->cells->call($environment, 'route.set', $args, $job->step('route.set:'.$domain->getHostname()));
            $domain->setCertificate(($route['tls'] ?? 'pending') === 'active' ? 'active' : 'pending');
        }
        $this->em->flush();
    }

    /** After a deployment: route every verified domain of the service. */
    public function syncService(Service $service, Job $job): void
    {
        foreach ($this->em->getRepository(Domain::class)->findBy(['service' => $service]) as $domain) {
            $this->sync($domain, $job);
        }
    }
}
