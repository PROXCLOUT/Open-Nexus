<?php

declare(strict_types=1);

namespace App\System;

use App\Api\ApiController;
use App\Api\Op;
use App\Api\ProblemException;
use App\Entity\Customer;
use App\Entity\Domain;
use App\Entity\Environment;
use App\Entity\ExtensionInstallation;
use App\Entity\Node;
use App\Entity\Project;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Entity\Webhook;
use App\Entity\Wire;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The topology graph of the world overview (operators only: `system.read`): servers, customers, subscriptions, projects, environments,
 * services, databases, domains, webhooks and extensions with `contains`, `routes_to`, `uses` and `sends_to` edges. Only ids, display
 * names and numbers; a node is `ok` only with a fresh check, otherwise `unknown` (no security theatre). Not modelled yet and therefore
 * absent: backup targets, AI providers, automations (their modules come later).
 */
final class TopologyController extends ApiController
{
    private const MAX_NODES = 2000;
    /** A health probe older than this does not count as a check */
    private const FRESH_MINUTES = 15;
    private const SEVERITY = ['ok' => 0, 'unknown' => 1, 'warning' => 2, 'critical' => 3];

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    #[Op('GET', '/system/topology', 'getTopology', 'system.read')]
    public function topology(Request $request): JsonResponse
    {
        $depth = $request->query->has('depth') ? (int) $request->query->get('depth') : 3;
        ($depth >= 1 && $depth <= 6) || throw ProblemException::invalid('depth', 'integer 1-6');
        $customerId = is_string($request->query->get('customerId')) ? $request->query->get('customerId') : null;
        $nodeId = is_string($request->query->get('nodeId')) ? $request->query->get('nodeId') : null;

        /** @var array<string, array<string, mixed>> $nodes */
        $nodes = [];
        /** @var array<string, array<string, mixed>> $edges */
        $edges = [];
        $this->collect($nodes, $edges);

        $roots = array_keys(array_filter($nodes, static fn (array $n) => match (true) {
            $customerId !== null => $n['id'] === $customerId && $n['type'] === 'customer',
            $nodeId !== null => $n['id'] === $nodeId && $n['type'] === 'server',
            default => in_array($n['type'], ['customer', 'server'], true),
        }));
        $keep = $this->reach($roots, $nodes, $edges, $depth);
        // ancestors of kept nodes stay, so that every `parentId` resolves; servers hosting kept projects too
        foreach ($keep as $id => $_) {
            for ($p = $nodes[$id]['parentId'] ?? null; $p !== null && !isset($keep[$p]); $p = $nodes[$p]['parentId'] ?? null) {
                $keep[$p] = true;
            }
        }
        foreach ($edges as $edge) {
            if ($edge['kind'] === 'contains' && ($nodes[$edge['from']]['type'] ?? '') === 'server' && isset($keep[$edge['to']]) && $customerId !== null) {
                $keep[$edge['from']] = true;
            }
        }

        $truncated = count($keep) > self::MAX_NODES;
        $keep = array_slice($keep, 0, self::MAX_NODES, true);
        $kept = array_values(array_intersect_key($nodes, $keep));

        return $this->json([
            'generatedAt' => Wire::iso(new \DateTimeImmutable()),
            'truncated' => $truncated,
            'nodes' => $kept,
            'edges' => array_values(array_filter($edges, static fn (array $e) => isset($keep[$e['from']], $keep[$e['to']]))),
        ]);
    }

    /**
     * @param array<string, array<string, mixed>> $nodes
     * @param array<string, array<string, mixed>> $edges
     */
    private function collect(array &$nodes, array &$edges): void
    {
        $node = static function (string $id, string $type, string $label, string $status, ?string $parent, string $link) use (&$nodes): void {
            $nodes[$id] = ['id' => $id, 'type' => $type, 'label' => $label, 'status' => $status, 'parentId' => $parent, 'link' => $link];
        };
        $edge = static function (string $kind, string $from, string $to, string $status = 'unknown') use (&$edges): void {
            $edges["{$kind}:{$from}:{$to}"] = ['id' => "{$kind}:{$from}:{$to}", 'from' => $from, 'to' => $to, 'kind' => $kind, 'status' => $status];
        };

        foreach ($this->em->getRepository(Node::class)->findAll() as $n) {
            $node($n->getId(), 'server', $n->getName(), match ($n->getStatus()) {
                'online' => 'ok', 'offline', 'quarantined' => 'critical', 'draining' => 'warning', default => 'unknown',
            }, null, '/system/nodes/'.$n->getId());
        }
        foreach ($this->em->getRepository(Customer::class)->findAll() as $c) {
            $node($c->getId(), 'customer', $c->getName(), $c->isSuspended() ? 'warning' : 'unknown', null, '/customers/'.$c->getId());
        }
        foreach ($this->em->getRepository(Subscription::class)->findAll() as $s) {
            $node($s->getId(), 'subscription', $s->getName(), $this->state($s->getStatus()), $s->customerId(), '/subscriptions/'.$s->getId());
            $edge('contains', $s->customerId(), $s->getId());
        }
        foreach ($this->em->getRepository(Project::class)->findAll() as $p) {
            $node($p->getId(), 'project', $p->getName(), $this->state($p->getStatus()), $p->getSubscription()->getId(), '/projects/'.$p->getId());
            $edge('contains', $p->getSubscription()->getId(), $p->getId());
            $edge('contains', $p->getNode()->getId(), $p->getId()); // placement
        }
        foreach ($this->em->getRepository(Environment::class)->findAll() as $e) {
            $node($e->getId(), 'environment', $e->getName(), $this->state($e->getStatus()), $e->projectId(), '/projects/'.$e->projectId().'/environments/'.$e->getId());
            $edge('contains', $e->projectId(), $e->getId());
        }
        $databases = [];
        foreach ($this->em->getRepository(Service::class)->findAll() as $s) {
            $health = $s->healthArray();
            $fresh = ($health['checkedAt'] ?? null) !== null && new \DateTimeImmutable($health['checkedAt']) > new \DateTimeImmutable('-'.self::FRESH_MINUTES.' minutes');
            $status = match (true) {
                $s->getStatus() === 'error' || $health['status'] === 'unhealthy' && $fresh => 'critical',
                $s->getStatus() === 'online' && $fresh && $health['status'] === 'healthy' => 'ok',
                in_array($s->getStatus(), ['stopped', 'deploying', 'provisioning', 'deleting'], true) => 'warning',
                default => 'unknown',
            };
            $node($s->getId(), $s->isDatabase() ? 'database' : 'service', $s->getName(), $status, $s->getEnvironment()->getId(), '/services/'.$s->getId());
            $edge('contains', $s->getEnvironment()->getId(), $s->getId(), $status);
            $s->isDatabase() && $databases[$s->getEnvironment()->getId()][] = $s->getId();
        }
        foreach ($this->em->getRepository(Service::class)->findAll() as $s) {
            foreach ($s->isDatabase() ? [] : ($databases[$s->getEnvironment()->getId()] ?? []) as $database) {
                $edge('uses', $s->getId(), $database);
            }
        }
        foreach ($this->em->getRepository(Domain::class)->findAll() as $d) {
            $node($d->getId(), 'domain', $d->getHostname(), $d->isVerified() ? ($d->getCertificate() === 'active' ? 'ok' : 'unknown') : 'warning', $d->getEnvironment()->getId(), '/domains/'.$d->getId());
            $edge('contains', $d->getEnvironment()->getId(), $d->getId());
            $d->getService() === null || $edge('routes_to', $d->getId(), $d->getService()->getId(), $d->isVerified() ? 'ok' : 'warning');
        }
        foreach ($this->em->getRepository(Webhook::class)->findAll() as $w) {
            if ($w->getSubscriptionId() === null) {
                continue; // platform-wide webhooks hang on no subscription
            }
            $node($w->getId(), 'webhook', parse_url($w->getUrl(), PHP_URL_HOST) ?: 'webhook', 'unknown', $w->getSubscriptionId(), '/subscriptions/'.$w->getSubscriptionId());
            $edge('contains', $w->getSubscriptionId(), $w->getId());
            $edge('sends_to', $w->getSubscriptionId(), $w->getId());
        }
        foreach ($this->em->getRepository(ExtensionInstallation::class)->findAll() as $x) {
            if ($x->getStatus() === 'removed') {
                continue;
            }
            $node($x->getId(), 'extension', $x->getName(), $x->getStatus() === 'active' ? 'unknown' : 'warning', $x->projectId(), '/projects/'.$x->projectId().'/extensions');
            $edge('contains', $x->projectId(), $x->getId());
        }
        $this->rollUp($nodes);
    }

    /** A container node shows the worst state of what it contains: servers excluded, they have their own health. @param array<string, array<string, mixed>> $nodes */
    private function rollUp(array &$nodes): void
    {
        $order = ['service', 'database', 'domain', 'extension', 'environment', 'project', 'subscription'];
        foreach ($order as $type) {
            foreach ($nodes as $n) {
                $parent = $n['parentId'];
                if ($n['type'] !== $type || $parent === null || !isset($nodes[$parent]) || $nodes[$parent]['type'] === 'server') {
                    continue;
                }
                if (self::SEVERITY[$n['status']] > self::SEVERITY[$nodes[$parent]['status']] && $n['status'] !== 'unknown' || $nodes[$parent]['status'] === 'unknown' && $n['status'] === 'ok') {
                    $nodes[$parent]['status'] = $n['status'];
                }
            }
        }
    }

    /** Breadth-first along `contains` edges: id => true for all nodes within `$depth` levels below the roots. @return array<string, true> */
    private function reach(array $roots, array $nodes, array $edges, int $depth): array
    {
        $children = [];
        foreach ($edges as $edge) {
            $edge['kind'] === 'contains' && $children[$edge['from']][] = $edge['to'];
        }
        $seen = array_fill_keys($roots, true);
        $level = $roots;
        for ($i = 0; $i < $depth && $level !== []; ++$i) {
            $next = [];
            foreach ($level as $id) {
                foreach ($children[$id] ?? [] as $child) {
                    if (!isset($seen[$child])) {
                        $seen[$child] = true;
                        $next[] = $child;
                    }
                }
            }
            $level = $next;
        }

        return $seen;
    }

    private function state(string $status): string
    {
        return match ($status) {
            'error' => 'critical',
            'suspended', 'quarantined', 'pending_deletion', 'stopped', 'deleting', 'provisioning' => 'warning',
            default => 'unknown',
        };
    }
}
