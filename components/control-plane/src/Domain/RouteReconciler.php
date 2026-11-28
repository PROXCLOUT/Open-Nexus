<?php

declare(strict_types=1);

namespace App\Domain;

use App\Entity\Domain;
use App\Entity\Node;
use App\Nexusd\NexusdClients;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Brings the edge routes back in line with the domains (nexus:reconcile). Routes only live in the edge Caddy, so they are lost with a
 * re-created edge, and they change without a domain event when an environment is suspended or deleted. Per node: `route.list`,
 * then every domain whose route is missing, wrong (forwarding instead of a page or the other way round) or left over is routed again.
 */
final readonly class RouteReconciler
{
    public function __construct(private EntityManagerInterface $em, private NexusdClients $clients, private DomainRouter $router)
    {
    }

    /** @return int routes written or removed */
    public function run(): int
    {
        $changed = 0;
        foreach ($this->em->getRepository(Node::class)->findAll() as $node) {
            try {
                $listed = [];
                foreach ($this->clients->for($node)->call('route.list')['routes'] ?? [] as $route) {
                    $listed[(string) ($route['host'] ?? '')] = (string) ($route['page'] ?? '');
                }
            } catch (NexusdException) {
                continue; // node unreachable: the next run tries again
            }
            foreach ($this->em->getRepository(Domain::class)->findAll() as $domain) {
                if ($domain->getEnvironment()->getProject()->getNode()->getId() !== $node->getId()) {
                    continue;
                }
                $host = $domain->getHostname();
                $want = $this->router->desired($domain);
                $stale = match ($want['action']) {
                    'none' => isset($listed[$host]),
                    'skip' => false,
                    'route' => !isset($listed[$host]) || $listed[$host] !== '',
                    'page' => !isset($listed[$host]) || $listed[$host] !== $want['page'],
                };
                if (!$stale) {
                    continue;
                }
                try {
                    $this->router->sync($domain);
                    ++$changed;
                } catch (NexusdException) {
                    continue; // e.g. the cell is not running yet; the next run tries again
                }
            }
        }

        return $changed;
    }
}
