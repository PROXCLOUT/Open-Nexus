<?php

declare(strict_types=1);

namespace App\Audit;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Uid\Ulid;

/**
 * The audit chain: append-only, `seq` without gaps, `hash = sha256(prev_hash "\n" canonical JSON without hash)` (contracts/audit-events.md).
 * The ONE writer: only `append()` inserts into `audit_events`; the head row is locked while an event is appended, so concurrent writers queue up.
 */
final class AuditChain
{
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * @param array<string, mixed> $event every field of the schema except `event_id`, `seq`, `prev_hash` (set here); `metadata` already redacted
     *
     * @return array<string, mixed> the stored event, with `hash`
     */
    public function append(array $event): array
    {
        return $this->db->transactional(function () use ($event): array {
            $lock = $this->db->getDatabasePlatform() instanceof PostgreSQLPlatform ? ' FOR UPDATE' : '';
            $head = $this->db->fetchAssociative("SELECT seq, hash FROM audit_head WHERE id = 'head'".$lock);
            if ($head === false) {
                $this->db->insert('audit_head', ['id' => 'head', 'seq' => 0, 'hash' => Canonical::genesis()]);
                $head = ['seq' => 0, 'hash' => Canonical::genesis()];
            }
            $seq = (int) $head['seq'] + 1;
            $event = ['schema_version' => 1, 'event_id' => 'evt_'.strtolower((string) new Ulid()), 'seq' => $seq, 'prev_hash' => $head['hash']] + $event;
            $body = Canonical::json($event);
            $hash = Canonical::hash($head['hash'], $body);
            $this->db->insert('audit_events', [
                'id' => $event['event_id'],
                'seq' => $seq,
                'at' => new \DateTimeImmutable($event['timestamp']),
                'layer' => $event['layer'],
                'severity' => $event['severity'],
                'category' => $event['category'],
                'action' => $event['action'],
                'result' => $event['result'],
                'actor_type' => $event['actor']['type'],
                'actor_id' => $event['actor']['id'],
                'node_id' => $event['node_id'],
                'customer_id' => $event['customer_id'],
                'subscription_id' => $event['subscription_id'],
                'project_id' => $event['project_id'],
                'resource_type' => $event['resource']['type'] ?? null,
                'resource_id' => $event['resource']['id'] ?? null,
                'request_id' => $event['request_id'],
                'prev_hash' => $head['hash'],
                'hash' => $hash,
                'body' => $body,
            ], ['at' => Types::DATETIME_IMMUTABLE]);
            $this->db->update('audit_head', ['seq' => $seq, 'hash' => $hash], ['id' => 'head']);

            return ['hash' => $hash] + $event;
        });
    }

    /** @return array{seq: int, hash: string} */
    public function head(): array
    {
        $head = $this->db->fetchAssociative("SELECT seq, hash FROM audit_head WHERE id = 'head'");

        return $head === false ? ['seq' => 0, 'hash' => Canonical::genesis()] : ['seq' => (int) $head['seq'], 'hash' => (string) $head['hash']];
    }

    /**
     * Walks the chain: no gaps, no duplicates, every `prev_hash` the hash of the event before, every hash recomputed from the stored body.
     *
     * @return array{ok: bool, fromSeq: int, toSeq: int, events: int, brokenAt: array<string, mixed>|null}
     */
    public function verify(int $fromSeq, ?int $toSeq = null): array
    {
        $head = $this->head();
        $toSeq ??= $head['seq'];
        $fromSeq = max(1, $fromSeq);
        $expectedPrev = $fromSeq === 1 ? Canonical::genesis() : $this->db->fetchOne('SELECT hash FROM audit_events WHERE seq = ?', [$fromSeq - 1]);
        $expectedSeq = $fromSeq;
        $count = 0;
        $broken = null;
        $rows = $this->db->executeQuery('SELECT seq, prev_hash, hash, body FROM audit_events WHERE seq >= ? AND seq <= ? ORDER BY seq', [$fromSeq, $toSeq]);
        foreach ($rows->iterateAssociative() as $row) {
            $seq = (int) $row['seq'];
            if ($seq !== $expectedSeq) {
                $broken = ['seq' => $expectedSeq, 'reason' => $seq < $expectedSeq ? 'duplicate' : 'gap', 'expectedPrevHash' => $expectedPrev, 'actualPrevHash' => null];
                break;
            }
            $body = json_decode((string) $row["body"], false);
            $recomputed = $body instanceof \stdClass ? Canonical::hash((string) $row['prev_hash'], Canonical::json($body)) : null;
            if ($row['prev_hash'] !== $expectedPrev || !($body instanceof \stdClass) || ($body->prev_hash ?? null) !== $row["prev_hash"] || ($body->seq ?? null) !== $seq || $recomputed !== $row['hash']) {
                $broken = ['seq' => $seq, 'reason' => 'hash_mismatch', 'expectedPrevHash' => $expectedPrev, 'actualPrevHash' => (string) $row['prev_hash']];
                break;
            }
            $expectedPrev = $row['hash'];
            ++$expectedSeq;
            ++$count;
        }
        if ($broken === null && $expectedSeq <= $toSeq) {
            $broken = ['seq' => $expectedSeq, 'reason' => 'gap', 'expectedPrevHash' => $expectedPrev, 'actualPrevHash' => null]; // events at the end are missing
        }
        if ($broken === null && $toSeq === $head['seq'] && $count > 0 && $expectedPrev !== $head['hash']) {
            $broken = ['seq' => $toSeq, 'reason' => 'hash_mismatch', 'expectedPrevHash' => $head['hash'], 'actualPrevHash' => $expectedPrev]; // the head row does not match the last event
        }

        return ['ok' => $broken === null, 'fromSeq' => $fromSeq, 'toSeq' => $toSeq, 'events' => $count, 'brokenAt' => $broken];
    }
}
