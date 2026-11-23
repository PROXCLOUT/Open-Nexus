<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** The head of the audit chain (one row, id `head`): the last `seq` and `hash`. Locked while an event is appended, so the chain has no gaps. Written only by `Audit\AuditChain`. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'audit_head')]
class AuditHead
{
    #[ORM\Id, ORM\Column(length: 8)]
    private string $id = 'head';

    #[ORM\Column]
    private int $seq = 0;

    #[ORM\Column(length: 80)]
    private string $hash = '';

    public function getSeq(): int
    {
        return $this->seq;
    }
}
