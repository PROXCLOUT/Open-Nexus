<?php

declare(strict_types=1);

namespace App\Node;

use App\Entity\Job;
use App\Entity\Node;
use App\Job\JobAction;
use App\Job\JobFailure;
use Doctrine\ORM\EntityManagerInterface;

/** Job types of joining a server (ADR-0029): the connection (first contact, check), the admission (second signature) and the immediate revocation. */
final readonly class NodeJobs implements JobAction
{
    public function __construct(private EntityManagerInterface $em, private NodeJoin $join, private MultiNodeSwitch $switch)
    {
    }

    public static function types(): array
    {
        return ['node.connect', 'node.approve', 'node.revoke', 'node.rekey'];
    }

    public function run(Job $job): ?array
    {
        $this->switch->enabled() || throw new JobFailure('node.multi_disabled');
        $payload = $job->getPayload();
        $node = $this->em->find(Node::class, $payload['nodeId'] ?? '') ?? throw new JobFailure('node.not_found');
        match ($job->getType()) {
            'node.connect' => $this->join->connect($node),
            'node.approve' => $this->join->admit($node, $payload['approval'] ?? null, $job->getId()),
            'node.rekey' => $this->join->rekey($node),
            default => $this->join->revoke($node, $job->getId()),
        };

        return ['status' => $node->getStatus()];
    }

    public function failed(Job $job): void
    {
    }
}
