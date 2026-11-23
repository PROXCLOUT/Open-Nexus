<?php

declare(strict_types=1);

namespace App\Node;

use App\Entity\Environment;
use App\Entity\Node;
use App\Nexusd\NexusdClients;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;

/** Compares the desired cells (environments and the node of their project) with the cells each reachable node really has. Never corrects. */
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
        foreach ($this->em->getRepository(Environment::class)->findAll() as $environment) {
            $name = $environment->cellId();
            [$node, $cell] = $actual[$name] ?? [null, null];
            unset($actual[$name]);
            $project = $environment->getProject();
            $desiredNode = $project->getNode();
            $deleting = $environment->getStatus() === 'deleting';
            $inFlux = in_array($environment->getStatus(), ['provisioning', 'deleting', 'error'], true) || $project->getStatus() === 'provisioning';
            $state = $cell['state'] ?? null;
            $stopped = in_array($environment->getStatus(), ['suspended', 'stopped'], true) || $project->isSuspended();
            $expectedState = $environment->isPendingDeletion() ? 'pending_deletion' : null;
            $statuses[] = [
                'name' => $name,
                'environmentId' => $environment->getId(),
                'projectId' => $project->getId(),
                'subscriptionId' => $project->subscriptionId(),
                'nodeId' => $node?->getId(),
                'desiredNodeId' => $desiredNode->getId(),
                'desired' => $deleting ? 'absent' : 'present',
                'actual' => $state,
                'drift' => !$inFlux && !isset($unknown[$desiredNode->getId()]) && (
                    $cell === null
                    || $node->getId() !== $desiredNode->getId()
                    || ($expectedState !== null ? $state !== $expectedState : ($stopped ? $state !== 'stopped' : in_array($state, ['stopped', 'pending_deletion'], true)))
                ),
                'isolation' => $project->getIsolation()->value,
            ];
        }
        foreach ($actual as $name => [$node, $cell]) { // cells nobody asked for
            $statuses[] = ['name' => $name, 'environmentId' => null, 'projectId' => null, 'subscriptionId' => null, 'nodeId' => $node->getId(), 'desiredNodeId' => null, 'desired' => 'absent', 'actual' => $cell['state'], 'drift' => true, 'isolation' => $cell['isolation']];
        }

        return $statuses;
    }
}
