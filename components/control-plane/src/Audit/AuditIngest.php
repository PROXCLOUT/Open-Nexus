<?php

declare(strict_types=1);

namespace App\Audit;

use App\Entity\Node;
use App\Event\Events;
use App\Nexusd\NexusdClients;
use App\Nexusd\NexusdException;
use App\System\Settings;

/**
 * Takes over the node's own audit chain (`GET /v1/events?after=<seq>`, actor `system:ingest`) into the chain of the control plane: layer `server`, attributed to the
 * node. The node's chain is checked on the way (no gap, every `prev_hash` the hash of the event before, every hash recomputed); a break is reported (`audit.chain_broken`)
 * and the node is not read any further until somebody looks. A node whose log is SHORTER than what has been taken over, or whose head is not the last event taken over,
 * has been rolled back or its log removed (B-09): that is reported as `audit.chain_broken` with the reason `rollback`. A node that does not answer for {@see UNREACHABLE_ROUNDS}
 * rounds in a row is reported once as `audit.chain_broken` with the reason `unreachable` (silence must not look like peace; the node is read again next round). The events keep their original actor, the node's own ids stay in `metadata` (`nexusd_seq`, `nexusd_hash`).
 */
final class AuditIngest
{
    private const BATCH = 500;
    /** Rounds without an answer after which the silence is reported */
    public const UNREACHABLE_ROUNDS = 10;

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
                $rolledBack = $this->rollback($batch, $cursor);
                if ($rolledBack !== null) {
                    return $this->broken($node, $key, $cursor, $rolledBack, (int) $cursor['seq'], $taken);
                }
                foreach ($batch['events'] as $event) {
                    $broken = $this->breakIn($event, $cursor);
                    if ($broken !== null) {
                        return $this->broken($node, $key, $cursor, $broken, (int) ($event['seq'] ?? 0), $taken);
                    }
                    $this->take($node, $event);
                    $cursor = ['seq' => $event['seq'], 'hash' => $event['hash'], 'broken' => false];
                    ++$taken;
                }
                $cursor['failures'] = 0;
                unset($cursor['unreachable']);
                $this->settings->setJson($key, $cursor);
                if (count($batch['events']) < self::BATCH) {
                    break;
                }
            }
        } catch (NexusdException $e) {
            if ($e->errorCode === 'events.after_invalid') { // the node's log ends before what we took over: removed, truncated or restored from an older state
                return $this->broken($node, $key, $cursor, 'rollback', (int) $cursor['seq'], $taken);
            }
            $this->silent($node, $key, $cursor);
        } catch (\Throwable) {
            $this->silent($node, $key, $cursor);
        }

        return $taken;
    }

    /** @param array<string, mixed> $batch @param array<string, mixed> $cursor @return string|null `rollback` if the node's log is behind or different from what was taken over */
    private function rollback(array $batch, array $cursor): ?string
    {
        $seq = (int) $cursor['seq'];
        if ($seq > 0 && (int) ($batch['lastSeq'] ?? 0) < $seq) {
            return 'rollback';
        }
        // nothing new and the same length: the head must still be the last event taken over
        if ($seq > 0 && $batch['events'] === [] && (int) ($batch['lastSeq'] ?? 0) === $seq && $cursor['hash'] !== null && ($batch['headHash'] ?? '') !== '' && $batch['headHash'] !== $cursor['hash']) {
            return 'rollback';
        }

        return null;
    }

    /** @param array<string, mixed> $cursor */
    private function broken(Node $node, string $key, array $cursor, string $reason, int $seq, int $taken): int
    {
        $cursor['broken'] = true;
        $this->settings->setJson($key, $cursor);
        $this->report($node, $seq, $reason);

        return $taken;
    }

    /** @param array<string, mixed> $cursor a round without an answer; reports once when it keeps on */
    private function silent(Node $node, string $key, array $cursor): void
    {
        $cursor['failures'] = (int) ($cursor['failures'] ?? 0) + 1;
        if ($cursor['failures'] >= self::UNREACHABLE_ROUNDS && !($cursor['unreachable'] ?? false)) {
            $cursor['unreachable'] = true;
            $this->report($node, (int) $cursor['seq'], 'unreachable');
        }
        $this->settings->setJson($key, $cursor);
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
