<?php

declare(strict_types=1);

namespace App\Hosting;

use App\Api\ProblemException;
use App\Entity\Node;
use App\Nexusd\NexusdClientInterface;
use App\Nexusd\NexusdClients;
use App\Node\Nodes;
use Doctrine\ORM\EntityManagerInterface;

/** Node-level hosting operations (platform cells, DNS, edge, mail, ingress): the node is chosen by the caller, the local node is the default. */
final readonly class Platform
{
    public function __construct(private NexusdClients $clients, private Nodes $nodes, private EntityManagerInterface $em)
    {
    }

    public function node(?string $id = null): Node
    {
        if ($id === null) {
            return $this->nodes->local();
        }

        return $this->em->find(Node::class, $id) ?? throw new ProblemException(422, 'node.not_found', ['id' => $id]);
    }

    public function client(?Node $node = null): NexusdClientInterface
    {
        return $this->clients->for($node ?? $this->nodes->local());
    }

    /**
     * @param array<string, mixed>      $args
     * @param array<string, mixed>|null $approval
     *
     * @return array<string, mixed>
     */
    public function call(?Node $node, string $op, array $args = [], ?string $requestId = null, ?array $approval = null): array
    {
        return $this->client($node)->call($op, $args, $requestId, $approval);
    }

    /**
     * Creates the platform cell of a role or brings it to the pinned version.
     *
     * @return array<string, mixed>
     */
    public function ensure(?Node $node, string $role, ?string $requestId = null): array
    {
        return $this->call($node, 'platform.cell.ensure', ['role' => $role] + PlatformImages::for($role), $requestId);
    }
}
