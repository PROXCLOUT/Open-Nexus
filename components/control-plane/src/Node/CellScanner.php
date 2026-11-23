<?php

declare(strict_types=1);

namespace App\Node;

use App\Entity\Node;
use App\Entity\Subscription;
use App\Nexusd\NexusdClients;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;

/** Compares the desired cells (subscriptions and their node) with the cells each reachable node really has. Never corrects. */
final readonly class CellScanner
{
    public function __construct(private EntityManagerInterface $em, private NexusdClients $clients)
    {
    }

    /** @return list<array<string, mixed>> `CellStatus` objects */
    public function scan(): array
    {
        /** @var array<string, array{Node, array<string, mixed>}> $actual cell name => [node, cell] */
        $actual = [];
        $unknown = []; // nodes we could not ask: their cells are unknown, not drifting
        foreach ($this->em->getRepository(Node::class)->findAll() as $node) {
            if (!in_array($node->getStatus(), ['online', 'draining'], true)) {
                $unknown[$node->getId()] = true;
                continue;
            }
            try {
                foreach ($this->clients->for($node)->call('cell.list')['cells'] ?? [] as $cell) {
                    $actual[$cell['name']] = [$node, $cell];
                }
            } catch (NexusdException) {
                $unknown[$node->getId()] = true;
            }
        }

        $statuses = [];
        foreach ($this->em->getRepository(Subscription::class)->findAll() as $subscription) {
            [$node, $cell] = $actual[$subscription->getSlug()] ?? [null, null];
            unset($actual[$subscription->getSlug()]);
            $desiredNode = $subscription->getNode();
            $deleting = $subscription->getStatus() === 'deleting';
            $inFlux = in_array($subscription->getStatus(), ['provisioning', 'deleting', 'error'], true);
            $state = $cell['state'] ?? null;
            $statuses[] = [
                'name' => $subscription->getSlug(),
                'subscriptionId' => $subscription->getId(),
                'nodeId' => $node?->getId(),
                'desiredNodeId' => $desiredNode->getId(),
                'desired' => $deleting ? 'absent' : 'present',
                'actual' => $state,
                'drift' => !$inFlux && !isset($unknown[$desiredNode->getId()]) && (
                    $cell === null
                    || $node->getId() !== $desiredNode->getId()
                    || ($subscription->isSuspended() ? $state !== 'stopped' : $state === 'stopped')
                ),
                'isolation' => $subscription->getIsolation()->value,
            ];
        }
        foreach ($actual as $name => [$node, $cell]) { // cells nobody asked for
            $statuses[] = ['name' => $name, 'subscriptionId' => null, 'nodeId' => $node->getId(), 'desiredNodeId' => null, 'desired' => 'absent', 'actual' => $cell['state'], 'drift' => true, 'isolation' => $cell['isolation']];
        }

        return $statuses;
    }
}
