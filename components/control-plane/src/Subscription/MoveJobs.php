<?php

declare(strict_types=1);

namespace App\Subscription;

use App\Entity\Job;
use App\Entity\Node;
use App\Entity\Subscription;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\Node\Nodes;
use Doctrine\ORM\EntityManagerInterface;

/** Moving cells between nodes: one subscription (`subscription.move`), a whole node (`node.drain`), and removing an emptied node. */
final readonly class MoveJobs implements JobAction
{
    public function __construct(private EntityManagerInterface $em, private CellMover $mover, private Nodes $nodes)
    {
    }

    public static function types(): array
    {
        return ['subscription.move', 'node.drain', 'node.remove'];
    }

    public function run(Job $job): ?array
    {
        $payload = $job->getPayload();
        match ($job->getType()) {
            'subscription.move' => $this->moveOne($payload, $job),
            'node.drain' => $this->drain($this->node($payload['nodeId']), $job),
            default => $this->remove($this->node($payload['nodeId'])),
        };

        return null;
    }

    public function failed(Job $job): void
    {
    }

    /** @param array<string, mixed> $payload */
    private function moveOne(array $payload, Job $job): void
    {
        $subscription = $this->em->find(Subscription::class, $payload['subscriptionId']) ?? throw new JobFailure('subscription.not_found');
        $this->mover->move($subscription, $this->node($payload['fromNodeId']), $this->node($payload['nodeId']), $job);
    }

    private function drain(Node $node, Job $job): void
    {
        $node->setStatus('draining'); // no new placements from now on
        $this->em->flush();
        $cells = $this->em->getRepository(Subscription::class)->findBy(['node' => $node]);
        foreach ($cells as $i => $subscription) {
            if (in_array($subscription->getStatus(), ['active', 'suspended'], true)) {
                $this->mover->move($subscription, $node, $this->nodes->place($node), $job, "m{$i}.");
            }
        }
    }

    private function remove(Node $node): void
    {
        $this->nodes->cellCount($node) === 0 || throw new JobFailure('node.not_empty');
        $this->em->remove($node);
        $this->em->flush();
    }

    private function node(string $id): Node
    {
        return $this->em->find(Node::class, $id) ?? throw new JobFailure('node.not_found');
    }
}
