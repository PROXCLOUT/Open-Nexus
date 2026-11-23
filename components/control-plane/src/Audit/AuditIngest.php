<?php

declare(strict_types=1);

namespace App\Audit;

use App\Entity\Node;
use App\Event\Events;
use App\Nexusd\NexusdClients;
use App\System\Settings;

/**
 * Takes over the node's own audit chain (`GET /v1/events?after=<seq>`, actor `system:ingest`) into the chain of the control plane: layer `server`, attributed to the
 * node. The node's chain is checked on the way (no gap, every `prev_hash` the hash of the event before, every hash recomputed); a break is reported (`audit.chain_broken`)
 * and the node is not read any further until somebody looks. The events keep their original actor, the node's own ids stay in `metadata` (`nexusd_seq`, `nexusd_hash`).
 */
final class AuditIngest
{
    private const BATCH = 500;

    public function __construct(
        private readonly NexusdClients $clients,
        private readonly Audit $audit,
        private readonly Settings $settings,
        private readonly Events $events,
    ) {
    }

    /** @return int events taken over */
    public function run(Node $node): int
    {
        $key = 'audit.ingest.'.$node->getId();
        $cursor = $this->settings->getJson($key) ?? ['seq' => 0, 'hash' => null, 'broken' => false];
        if ($cursor['broken'] ?? false) {
            return 0;
        }
        $taken = 0;
        try {
            $client = $this->clients->for($node);
            while (true) {
                $batch = $client->events((int) $cursor['seq'], self::BATCH);
                foreach ($batch['events'] as $event) {
                    $broken = $this->breakIn($event, $cursor);
                    if ($broken !== null) {
                        $cursor['broken'] = true;
                        $this->settings->setJson($key, $cursor);
                        $this->report($node, (int) ($event['seq'] ?? 0), $broken);

                        return $taken;
                    }
                    $this->take($node, $event);
                    $cursor = ['seq' => $event['seq'], 'hash' => $event['hash'], 'broken' => false];
                    ++$taken;
                }
                $this->settings->setJson($key, $cursor);
                if (count($batch['events']) < self::BATCH) {
                    break;
                }
            }
        } catch (\Throwable) {
            // unreachable node: the next run continues where the cursor stands
        }

        return $taken;
    }

    /** @param array<string, mixed> $event @param array<string, mixed> $cursor @return string|null the reason the chain is broken */
    private function breakIn(array $event, array $cursor): ?string
    {
        if (($event['seq'] ?? null) !== (int) $cursor['seq'] + 1) {
            return 'gap';
        }
        if ($cursor['hash'] !== null && ($event['prev_hash'] ?? null) !== $cursor['hash']) {
            return 'hash_mismatch';
        }
        $hash = $event['hash'] ?? null;
        unset($event['hash']);
        ([] === ($event['metadata'] ?? null)) && $event['metadata'] = new \stdClass(); // an empty object, as the node wrote it
        $recomputed = Canonical::hash((string) ($event['prev_hash'] ?? ''), Canonical::json($event));

        return $hash === $recomputed ? null : 'hash_mismatch';
    }

    /** @param array<string, mixed> $event */
    private function take(Node $node, array $event): void
    {
        $action = (string) ($event['action'] ?? 'nexusd.event');
        $actor = $event['actor'] ?? ['type' => 'system', 'id' => 'nexusd'];
        $category = in_array($event['category'] ?? null, Audit::CATEGORIES, true) ? $event['category'] : 'system';
        $this->audit->log(str_starts_with($action, 'nexusd.') ? $action : 'nexusd.'.$action, [
            'timestamp' => (string) ($event['timestamp'] ?? gmdate('Y-m-d\TH:i:s\Z')),
            'layer' => 'server',
            'severity' => in_array($event['severity'] ?? null, ['info', 'warning', 'critical'], true) ? $event['severity'] : 'info',
            'category' => $category,
            'result' => in_array($event['result'] ?? null, ['success', 'failure', 'denied'], true) ? $event['result'] : 'success',
            'actor' => ['type' => in_array($actor['type'] ?? null, ['user', 'automation', 'agent', 'extension', 'support', 'system'], true) ? $actor['type'] : 'system', 'id' => (string) ($actor['id'] ?? 'nexusd'), 'on_behalf_of' => $actor['on_behalf_of'] ?? null],
            'node_id' => $node->getId(),
            'resource' => isset($event['resource']['type'], $event['resource']['id']) ? ['type' => (string) $event['resource']['type'], 'id' => (string) $event['resource']['id']] : null,
            'request_id' => is_string($event['request_id'] ?? null) && $event['request_id'] !== '' ? $event['request_id'] : null,
            'policy_id' => $event['policy_id'] ?? null,
            'source' => ['ip' => null, 'session_id' => null, 'token_id' => null],
            'metadata' => (array) ($event['metadata'] ?? []) + ['nexusd_seq' => $event['seq'] ?? null, 'nexusd_hash' => $event['hash'] ?? null, 'nexusd_event_id' => $event['event_id'] ?? null],
        ]);
    }

    private function report(Node $node, int $seq, string $reason): void
    {
        $this->audit->log('audit.chain_broken', ['layer' => 'server', 'severity' => 'critical', 'category' => 'audit', 'result' => 'failure', 'node_id' => $node->getId(), 'metadata' => ['source' => 'nexusd', 'seq' => $seq, 'reason' => $reason]]);
        $this->events->publish('audit.chain_broken', ['seq' => $seq, 'reason' => $reason], ['nodeId' => $node->getId()], 'audit.chain_broken:node:'.$node->getId().':'.$seq);
    }
}
