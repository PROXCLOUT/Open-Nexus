<?php

declare(strict_types=1);

namespace App\Hosting\Ports;

use App\Entity\Node;
use App\Nexusd\NexusdClients;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Brings the public service ports of every node back in line with `service_ports` (nexus:reconcile, step ports; pattern of `RouteReconciler`).
 * Ports only live in the node's port table (nexusd `port.list`), so they are lost with a re-created node state, and they change without a
 * request when a cell moves to another node, a subscription is suspended or an environment is deleted. Per node: every wanted port that is
 * missing or points elsewhere is set again, every listed port nobody wants any more (a deleted service, a moved cell) is closed.
 */
final readonly class PortReconciler
{
    public function __construct(private EntityManagerInterface $em, private NexusdClients $clients, private ServicePorts $ports)
    {
    }

    /** @return int ports set or closed */
    public function run(): int
    {
        $changed = 0;
        foreach ($this->em->getRepository(Node::class)->findAll() as $node) {
            $client = $this->clients->for($node);
            try {
                $listed = [];
                foreach ($client->call('port.list')['ports'] ?? [] as $entry) {
                    $listed[self::key((string) $entry['proto'], (int) $entry['publicPort'])] = $entry;
                }
            } catch (NexusdException) {
                continue; // node unreachable or too old to know the operation: the next run tries again
            }
            $wanted = [];
            foreach ($this->ports->desired($node) as $port) {
                $service = $port->getService();
                $args = ['cell' => $service->getEnvironment()->cellId(), 'service' => $service->getWorkload(), 'proto' => $port->getProtocol(), 'publicPort' => $port->getPublicPort()];
                $wanted[self::key($port->getProtocol(), $port->getPublicPort())] = true;
                $have = $listed[self::key($port->getProtocol(), $port->getPublicPort())] ?? null;
                if ($have !== null && $have['cell'] === $args['cell'] && $have['service'] === $args['service'] && (int) $have['targetPort'] === $port->getTargetPort()) {
                    continue;
                }
                try {
                    // a port that still leads elsewhere (a cell that moved) is closed first, or `port.in_use` would refuse the new owner
                    $have !== null && $client->call('port.delete', ['cell' => $have['cell'], 'service' => $have['service'], 'proto' => $args['proto'], 'publicPort' => $args['publicPort']]);
                    $client->call('port.set', $args + ['targetPort' => $port->getTargetPort()]);
                    ++$changed;
                } catch (NexusdException) {
                    continue; // e.g. the cell does not exist on this node yet; the next run tries again
                }
            }
            foreach ($listed as $key => $entry) {
                if (isset($wanted[$key])) {
                    continue;
                }
                try {
                    $client->call('port.delete', ['cell' => $entry['cell'], 'service' => $entry['service'], 'proto' => $entry['proto'], 'publicPort' => $entry['publicPort']]);
                    ++$changed;
                } catch (NexusdException) {
                    continue;
                }
            }
        }

        return $changed;
    }

    private static function key(string $protocol, int $port): string
    {
        return $protocol.'/'.$port;
    }
}
