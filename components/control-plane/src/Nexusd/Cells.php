<?php

declare(strict_types=1);

namespace App\Nexusd;

use App\Entity\Backup;
use App\Entity\Domain;
use App\Entity\Environment;
use App\Entity\Node;
use App\Entity\Service;

/**
 * THE seam between the resource model and nexusd cells: everything that needs a cell name, the node a cell lives on,
 * or a nexusd call that takes `cell` goes through here and passes the resource it has at hand (Environment, Service,
 * Domain or Backup). The cell is the environment's (`c-<ulid>`), the node is its project's. A Service also supplies
 * its `service` argument (`s-<ulid>`); display names never reach nexusd (N14).
 */
final readonly class Cells
{
    public function __construct(private NexusdClients $clients)
    {
    }

    /** The cell name in nexusd */
    public function name(Environment|Service|Domain|Backup $resource): string
    {
        return $this->environment($resource)->cellId();
    }

    /** The node the cell is placed on (desired state: the node of the project) */
    public function node(Environment|Service|Domain|Backup $resource): Node
    {
        return $this->environment($resource)->getProject()->getNode();
    }

    /** nexusd client of the node the cell lives on */
    public function client(Environment|Service|Domain|Backup $resource): NexusdClientInterface
    {
        return $this->clients->for($this->node($resource));
    }

    /** Ops on the resource's node whose arguments carry no `cell` (contracts/nexusd-ops.md: `route.delete {host}`). */
    private const NODE_SCOPED = ['route.delete'];

    /**
     * Workload, route and snapshot operations: `cell` is added to the arguments (except for NODE_SCOPED ops), for a
     * Service also `service`.
     *
     * @param array<string, mixed>      $args
     * @param string|null               $requestId deterministic id (`<jobId>:<step>`) makes a retry idempotent
     * @param array<string, mixed>|null $approval  second signature of destructive operations
     *
     * @return array<string, mixed>
     *
     * @throws NexusdException
     */
    public function call(Environment|Service|Domain|Backup $resource, string $op, array $args = [], ?string $requestId = null, ?array $approval = null): array
    {
        if (!in_array($op, self::NODE_SCOPED, true)) {
            $args = ($resource instanceof Service ? ['service' => $resource->getWorkload()] : []) + $args;
            $args = ['cell' => $this->name($resource)] + $args;
        }

        return $this->client($resource)->call($op, $args, $requestId, $approval);
    }

    /**
     * Cell-level operations (`cell.stop|start|delete|undelete|purge|export|import|clone|update_limits|egress.set`) name the cell `name`, not `cell`.
     *
     * @param array<string, mixed>      $args
     * @param bool                      $idempotent treat "already gone" (404) / "already there" (409) as success
     * @param array<string, mixed>|null $approval
     *
     * @return array<string, mixed>
     */
    public function cell(Environment|Service|Domain|Backup $resource, string $op, array $args = [], ?string $requestId = null, bool $idempotent = false, ?array $approval = null): array
    {
        try {
            return $this->client($resource)->call($op, ['name' => $this->name($resource)] + $args, $requestId, $approval);
        } catch (NexusdException $e) {
            if (!$idempotent || !in_array($e->httpStatus, [404, 409], true)) {
                throw $e;
            }

            return [];
        }
    }

    /** Runs a call and treats "already gone" (404) or "already there" (409) as success. @return array<string, mixed> empty when it was already done */
    public function idempotent(Environment|Service|Domain|Backup $resource, string $op, array $args = [], ?string $requestId = null): array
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

    public function environment(Environment|Service|Domain|Backup $resource): Environment
    {
        return $resource instanceof Environment ? $resource : $resource->getEnvironment();
    }
}
