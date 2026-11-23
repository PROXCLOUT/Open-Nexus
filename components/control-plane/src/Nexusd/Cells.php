<?php

declare(strict_types=1);

namespace App\Nexusd;

use App\Entity\Backup;
use App\Entity\Domain;
use App\Entity\Node;
use App\Entity\Service;
use App\Entity\Subscription;

/**
 * THE seam between the resource model and nexusd cells: everything that needs a cell name, the node a cell lives on,
 * or a nexusd call that takes `cell` goes through here and passes the resource it has at hand (Subscription, Service,
 * Domain or Backup). Today a subscription is the cell; when a project layer comes in between, only `owner()` changes.
 */
final readonly class Cells
{
    public function __construct(private NexusdClients $clients)
    {
    }

    /** The cell name in nexusd */
    public function name(Subscription|Service|Domain|Backup $resource): string
    {
        return $this->owner($resource)->getSlug();
    }

    /** The node the cell is placed on (desired state) */
    public function node(Subscription|Service|Domain|Backup $resource): Node
    {
        return $this->owner($resource)->getNode();
    }

    /** nexusd client of the node the cell lives on */
    public function client(Subscription|Service|Domain|Backup $resource): NexusdClientInterface
    {
        return $this->clients->for($this->node($resource));
    }

    /** Ops on the resource's node whose arguments carry no `cell` (contracts/nexusd-ops.md: `route.delete {host}`). */
    private const NODE_SCOPED = ['route.delete'];

    /**
     * Workload, route and snapshot operations: `cell` is added to the arguments (except for NODE_SCOPED ops).
     *
     * @param array<string, mixed> $args
     * @param string|null          $requestId deterministic id (`<jobId>:<step>`) makes a retry idempotent
     *
     * @return array<string, mixed>
     *
     * @throws NexusdException
     */
    public function call(Subscription|Service|Domain|Backup $resource, string $op, array $args = [], ?string $requestId = null): array
    {
        $args = in_array($op, self::NODE_SCOPED, true) ? $args : ['cell' => $this->name($resource)] + $args;

        return $this->client($resource)->call($op, $args, $requestId);
    }

    /**
     * Cell-level operations (`cell.stop|start|delete|export|import`) name the cell `name`, not `cell`.
     *
     * @param array<string, mixed> $args
     * @param bool                 $idempotent treat "already gone" (404) / "already there" (409) as success
     *
     * @return array<string, mixed>
     */
    public function cell(Subscription|Service|Domain|Backup $resource, string $op, array $args = [], ?string $requestId = null, bool $idempotent = false): array
    {
        try {
            return $this->client($resource)->call($op, ['name' => $this->name($resource)] + $args, $requestId);
        } catch (NexusdException $e) {
            if (!$idempotent || !in_array($e->httpStatus, [404, 409], true)) {
                throw $e;
            }

            return [];
        }
    }

    /** Runs a call and treats "already gone" (404) or "already there" (409) as success. @return array<string, mixed> empty when it was already done */
    public function idempotent(Subscription|Service|Domain|Backup $resource, string $op, array $args = [], ?string $requestId = null): array
    {
        try {
            return $this->call($resource, $op, $args, $requestId);
        } catch (NexusdException $e) {
            if (!in_array($e->httpStatus, [404, 409], true)) {
                throw $e;
            }

            return [];
        }
    }

    private function owner(Subscription|Service|Domain|Backup $resource): Subscription
    {
        return $resource instanceof Subscription ? $resource : $resource->getSubscription();
    }
}
