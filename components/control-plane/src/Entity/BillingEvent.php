<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A received provider event: only id, type, time and outcome (never the payload). The id is the deduplication key. */
#[ORM\Entity]
#[ORM\Table(name: 'billing_events')]
#[ORM\Index(columns: ['received_at'])]
class BillingEvent
{
    /** received | processed | ignored | failed | out_of_order */
    #[ORM\Column(length: 16)]
    public string $status = 'received';

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $processedAt = null;

    #[ORM\Column(length: 80, nullable: true)]
    public ?string $errorCode = null;

    #[ORM\Column]
    public \DateTimeImmutable $receivedAt;

    public function __construct(
        #[ORM\Id, ORM\Column(length: 80)]
        public string $id,
        #[ORM\Column(length: 80)]
        public string $type,
    ) {
        $this->receivedAt = new \DateTimeImmutable();
    }
}
