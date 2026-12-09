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
 * Polls every node (run by `nexus:reconcile`): keeps `node.info`/`host.health`, marks nodes offline after three missed polls and back online on recovery.
 * A worker is pinned by the fingerprint it proved at admission: a different key set is never taken over silently (`node.pin_mismatch`, node offline, alarm).
 * Workers still joining are not polled for health: their connection (first contact, check) is `NodeJoin::connect`, run here every round once the multi-node
 * operation is switched on. The baseline of a worker is read again at least hourly; a red baseline stops new placements and raises `node.baseline_failed`.
 */
final readonly class NodeMonitor
{
    private const BASELINE_MAX_AGE = 3300; // seconds: "stündlich" (ADR-0029, Betrieb), a little earlier so a round never skips the hour

    public function __construct(
        private EntityManagerInterface $em,
        private NexusdClients $clients,
        private Events $events,
        private LoggerInterface $logger,
        private NodeJoin $join,
        private MultiNodeSwitch $multiNode,
    ) {
    }

    public function poll(): void
    {
        foreach ($this->em->getRepository(Node::class)->findAll() as $node) {
            match ($node->getStatus()) {
                'joining' => $this->multiNode->enabled() && $this->join->connect($node),
                'pending_approval', 'revoked' => null, // waiting for the human / gone: nothing to ask
                default => $this->pollOne($node),
            };
        }
        $this->em->flush();
    }

    private function pollOne(Node $node): void
    {
        $client = $this->clients->for($node);
        try {
            $info = $client->call('node.info');
            $pinned = $node->getFingerprint();
            if ($pinned !== null ? !hash_equals($pinned, (string) ($info['fingerprint'] ?? '')) : ($node->getPublicKey() !== null && !hash_equals(trim($node->getPublicKey()), trim((string) ($info['publicKey'] ?? ''))))) {
                $this->mismatch($node, $pinned ?? '', (string) ($info['fingerprint'] ?? ''));

                return; // identity changed: never talk to it again until an operator looks
            }
            if (($info['mode'] ?? 'standalone') === 'worker' && ($info['joined'] ?? true) === false) {
                return; // worker not joined yet (still setting up): try again next time; a standalone node never "joins"
            }
            $info['health'] = $client->call('host.health');
            // MN-32: hourly, and at once after a restart (uptime went down) or an update (other version)
            $restarted = ($node->uptime() !== null && (int) ($info['uptimeSeconds'] ?? 0) < $node->uptime()) || ($node->version() !== null && ($info['version'] ?? null) !== $node->version());
            $node->isLocal() || $this->baseline($node, $client, $restarted);
        } catch (NexusdException $e) {
            // the reason in the log: "offline" alone hid a client bug on the real VPS (2026-12-03)
            $this->logger->warning('Node {node} did not answer: {code} {message}', ['node' => $node->getName(), 'code' => $e->errorCode, 'message' => $e->getMessage()]);
            if ($e->errorCode === 'node.pin_mismatch') {
                $this->mismatch($node, (string) $node->getFingerprint(), ''); // the relay saw another key than the admitted one

                return;
            }
            if ($e->errorCode === 'node.not_admitted') {
                $this->offline($node, 'not_admitted'); // revoked at the main server or lost from its list

                return;
            }
            $node->recordPoll(null);
            $node->getMissedPolls() >= Node::MAX_MISSED_POLLS && $node->getStatus() !== 'offline' && $this->offline($node, 'unreachable');

            return;
        }

        $previous = $node->getStatus();
        $node->recordPoll($info);
        if ($previous === 'offline') {
            $node->setStatus('online');
            $this->events->publish('node.recovered', ['node' => $node->getName()], ['nodeId' => $node->getId()], 'node.recovered:'.$node->getId().':'.date('YmdHis'));
        }
    }

    /** Reads `node.baseline` of a worker when the last result is older than an hour (or there is none, or the worker restarted or was updated); a red result raises `node.baseline_failed` once per hour */
    private function baseline(Node $node, \App\Nexusd\NexusdClientInterface $client, bool $force = false): void
    {
        $last = $node->baseline();
        if (!$force && $last !== null && $last['checkedAt'] !== '' && time() - (int) strtotime($last['checkedAt']) < self::BASELINE_MAX_AGE) {
            return;
        }
        $node->recordBaseline($client->call('node.baseline'));
        if (!$node->baselineGreen()) {
            $this->events->publish('node.baseline_failed', ['node' => $node->getName(), 'checks' => implode(', ', $node->baseline()['failed'] ?? [])], ['nodeId' => $node->getId()], 'node.baseline_failed:'.$node->getId().':'.date('YmdH'));
        }
    }

    private function mismatch(Node $node, string $expected, string $found): void
    {
        $this->events->publish('node.pin_mismatch', ['node' => $node->getName(), 'expected' => $expected, 'found' => $found], ['nodeId' => $node->getId()], 'node.pin_mismatch:'.$node->getId().':'.date('YmdH'));
        $this->offline($node, 'key_mismatch');
    }

    private function offline(Node $node, string $reason): void
    {
        $node->setStatus('offline');
        $this->events->publish('node.offline', ['node' => $node->getName(), 'reason' => $reason], ['nodeId' => $node->getId()], 'node.offline:'.$node->getId().':'.$reason.':'.date('Y-m-d'));
    }
}
