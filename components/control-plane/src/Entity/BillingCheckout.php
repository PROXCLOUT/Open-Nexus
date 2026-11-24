<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** The panel's own record of an offered hosted checkout: the webhook is checked against it (plan, interval, customer), never against metadata alone. */
#[ORM\Entity]
#[ORM\Table(name: 'billing_checkouts')]
#[ORM\Index(columns: ['customer_id', 'status'])]
class BillingCheckout
{
    #[ORM\Id, ORM\Column(length: 26)]
    public string $id;

    /** open | awaiting_confirmation | completed | expired */
    #[ORM\Column(length: 24)]
    public string $status = 'open';

    #[ORM\Column(length: 80, nullable: true)]
    public ?string $providerSessionId = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\Column(length: 26)]
        public string $customerId,
        #[ORM\Column(length: 26)]
        public string $planId,
        #[ORM\Column(name: 'billing_interval', length: 5)]
        public string $interval,
        /** existing subscription (plan change, or a manual one that becomes billed); null = new purchase */
        #[ORM\Column(length: 26, nullable: true)]
        public ?string $subscriptionId,
        #[ORM\Column(length: 60, nullable: true)]
        public ?string $subscriptionName,
        #[ORM\Column]
        public \DateTimeImmutable $expiresAt,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }
}
