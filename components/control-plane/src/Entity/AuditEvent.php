<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * One event of the audit chain (contracts/audit-events.md). Written only by `Audit\AuditChain` (one writer, append only).
 * `body` is the canonical JSON the hash is computed over (without `hash`); the other columns are copies for filtering,
 * the API always answers from `body`. Never updated, never deleted.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'audit_events')]
#[ORM\UniqueConstraint(columns: ['seq'])]
#[ORM\Index(columns: ['subscription_id', 'seq'])]
#[ORM\Index(columns: ['action'])]
class AuditEvent
{
    #[ORM\Id, ORM\Column(length: 40)]
    private string $id;

    #[ORM\Column]
    private int $seq;

    #[ORM\Column]
    private \DateTimeImmutable $at;

    #[ORM\Column(length: 20)]
    private string $layer;

    #[ORM\Column(length: 10)]
    private string $severity;

    #[ORM\Column(length: 20)]
    private string $category;

    #[ORM\Column(length: 120)]
    private string $action;

    #[ORM\Column(length: 10)]
    private string $result;

    #[ORM\Column(length: 12)]
    private string $actorType;

    #[ORM\Column(length: 255)]
    private string $actorId;

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $nodeId = null;

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $customerId = null;

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $subscriptionId = null;

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $projectId = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $resourceType = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $resourceId = null;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $requestId = null;

    #[ORM\Column(length: 80)]
    private string $prevHash;

    #[ORM\Column(length: 80)]
    private string $hash;

    #[ORM\Column(type: 'text')]
    private string $body;

    public function getSeq(): int
    {
        return $this->seq;
    }

    public function getHash(): string
    {
        return $this->hash;
    }

    public function getPrevHash(): string
    {
        return $this->prevHash;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    /** @return array<string, mixed> the event as in the contract (`AuditEvent`), built from the signed body */
    public function toArray(): array
    {
        $event = json_decode($this->body, true, flags: JSON_THROW_ON_ERROR);
        $event['metadata'] = $event['metadata'] === [] ? new \stdClass() : $event['metadata'];

        return ['hash' => $this->hash] + $event;
    }
}
