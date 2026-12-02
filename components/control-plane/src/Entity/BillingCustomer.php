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

    /** Last sync of address and tax ID to the provider: `pending`, `ok` or `failed` (`null`: never sent) */
    #[ORM\Column(length: 10, nullable: true)]
    public ?string $profileSyncState = null;

    /** Problem code of the failed sync (`billing.provider_unreachable`, …); never text of the provider */
    #[ORM\Column(length: 60, nullable: true)]
    public ?string $profileSyncError = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $profileSyncedAt = null;

    public function __construct(
        #[ORM\Id, ORM\Column(length: 26)]
        public string $customerId,
        #[ORM\Column(length: 80, unique: true)]
        public string $providerCustomerId,
    ) {
    }
}
