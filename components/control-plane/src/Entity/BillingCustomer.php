<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Reference from a customer to the provider's customer (no copy of the provider's data besides the card summary). */
#[ORM\Entity]
#[ORM\Table(name: 'billing_customers')]
class BillingCustomer
{
    /** @var array<string, mixed>|null brand, last4, expMonth, expYear, type; never more */
    #[ORM\Column(type: 'json', nullable: true)]
    public ?array $paymentMethod = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $paymentSyncedAt = null;

    public function __construct(
        #[ORM\Id, ORM\Column(length: 26)]
        public string $customerId,
        #[ORM\Column(length: 80, unique: true)]
        public string $providerCustomerId,
    ) {
    }
}
