<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Service plan <-> provider price (one row per plan and interval). The price itself lives at the provider; this is the reference plus a checked copy of amount and currency. */
#[ORM\Entity]
#[ORM\Table(name: 'billing_prices')]
#[ORM\UniqueConstraint(columns: ['plan_id', 'billing_interval'])]
class BillingPrice
{
    #[ORM\Id, ORM\Column(length: 26)]
    public string $id;

    #[ORM\Column]
    public int $trialDays = 0;

    /** ok | missing | archived | currency_mismatch | not_recurring */
    #[ORM\Column(length: 20)]
    public string $status = 'missing';

    #[ORM\Column(nullable: true)]
    public ?int $amount = null;

    #[ORM\Column(length: 3, nullable: true)]
    public ?string $currency = null;

    #[ORM\Column(length: 80, nullable: true)]
    public ?string $providerProductId = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $syncedAt = null;

    public function __construct(
        #[ORM\Column(length: 26)]
        public string $planId,
        #[ORM\Column(name: 'billing_interval', length: 5)]
        public string $interval,
        #[ORM\Column(length: 80)]
        public string $providerPriceId,
    ) {
        $this->id = Wire::id();
    }
}
