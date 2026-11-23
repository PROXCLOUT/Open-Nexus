<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A signed checkpoint of the audit chain: `{seq, hash, at, keyId}` signed with the Ed25519 audit key. */
#[ORM\Entity]
#[ORM\Table(name: 'audit_checkpoints')]
class AuditCheckpoint
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $exportedAt = null;

    public function __construct(
        #[ORM\Column]
        private int $seq,
        #[ORM\Column(length: 80)]
        private string $hash,
        #[ORM\Column]
        private \DateTimeImmutable $at,
        #[ORM\Column(length: 40)]
        private string $keyId,
        /** Base64 */
        #[ORM\Column(length: 200)]
        private string $signature,
    ) {
        $this->id = Wire::id();
    }

    public function getSeq(): int
    {
        return $this->seq;
    }

    public function getHash(): string
    {
        return $this->hash;
    }

    public function getAt(): \DateTimeImmutable
    {
        return $this->at;
    }

    public function getKeyId(): string
    {
        return $this->keyId;
    }

    public function getSignature(): string
    {
        return $this->signature;
    }

    public function markExported(): void
    {
        $this->exportedAt = new \DateTimeImmutable();
    }

    public function toArray(): array
    {
        return ['id' => $this->id, 'seq' => $this->seq, 'hash' => $this->hash, 'at' => Wire::iso($this->at), 'keyId' => $this->keyId, 'signature' => $this->signature, 'exportedAt' => Wire::iso($this->exportedAt)];
    }
}
