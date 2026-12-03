<?php

declare(strict_types=1);

namespace App\Node;

use App\Entity\Node;
use App\Event\Events;
use App\Nexusd\NexusdClients;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Polls every node (run by `nexus:reconcile`): completes the join (step 6 of "Node verbinden": pinned key must match),
 * keeps `node.info`/`host.health`, marks nodes offline after three missed polls and back online on recovery.
 */
final readonly class NodeMonitor
{
    public function __construct(private EntityManagerInterface $em, private NexusdClients $clients, private Events $events, private LoggerInterface $logger)
    {
    }

    public function poll(): void
    {
        foreach ($this->em->getRepository(Node::class)->findAll() as $node) {
            $this->pollOne($node);
        }
        $this->em->flush();
    }

    private function pollOne(Node $node): void
    {
        $client = $this->clients->for($node);
        try {
            $info = $client->call('node.info');
            if ($node->getPublicKey() !== null && !hash_equals(trim($node->getPublicKey()), trim((string) ($info['publicKey'] ?? '')))) {
                $this->offline($node, 'key_mismatch'); // identity changed: never talk to it again until an operator looks

                return;
            }
            if (($info['mode'] ?? 'standalone') === 'worker' && ($info['joined'] ?? true) === false) {
                return; // worker not joined yet (still setting up): try again next time; a standalone node never "joins"
            }
            $info['health'] = $client->call('host.health');
        } catch (NexusdException $e) {
            // the reason in the log: "offline" alone hid a client bug on the real VPS (2026-12-03)
            $this->logger->warning('Node {node} did not answer: {code} {message}', ['node' => $node->getName(), 'code' => $e->errorCode, 'message' => $e->getMessage()]);
            if ($node->getStatus() !== 'joining') {
                $node->recordPoll(null);
                $node->getMissedPolls() >= Node::MAX_MISSED_POLLS && $node->getStatus() !== 'offline' && $this->offline($node, 'unreachable');
            }

            return;
        }

        $previous = $node->getStatus();
        $node->recordPoll($info);
        if ($previous === 'joining' || $previous === 'offline') {
            $node->setStatus('online');
            $this->events->publish(
                $previous === 'joining' ? 'node.joined' : 'node.recovered',
                ['node' => $node->getName()],
                ['nodeId' => $node->getId()],
                ($previous === 'joining' ? 'node.joined:' : 'node.recovered:').$node->getId().':'.date('YmdHis'),
            );
        }
    }

    private function offline(Node $node, string $reason): void
    {
        $joining = $node->getStatus() === 'joining';
        $joining || $node->setStatus('offline');
        $this->events->publish('node.offline', ['node' => $node->getName(), 'reason' => $reason], ['nodeId' => $node->getId()], 'node.offline:'.$node->getId().':'.$reason.':'.date('Y-m-d'));
    }
}
