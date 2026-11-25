<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A paid Store entry installed for a subscription that was not entitled: the amount and the reference to the provider's item (Stripe subscription item or invoice item). */
#[ORM\Entity]
#[ORM\Table(name: 'store_charges')]
#[ORM\Index(columns: ['customer_id', 'status'])]
#[ORM\Index(columns: ['subject_type', 'subject_id'])]
class StoreCharge
{
    #[ORM\Id, ORM\Column(length: 26)]
    public string $id;

    /** active | released */
    #[ORM\Column(length: 10)]
    public string $status = 'active';

    #[ORM\Column(length: 80, nullable: true)]
    public ?string $providerRef = null;

    #[ORM\Column(length: 26, nullable: true)]
    public ?string $subjectId = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $releasedAt = null;

    public function __construct(
        #[ORM\Column(length: 26)]
        public string $customerId,
        #[ORM\Column(length: 26)]
        public string $subscriptionId,
        #[ORM\Column(length: 100)]
        public string $itemId,
        #[ORM\Column(length: 80)]
        public string $itemName,
        /** extension | service */
        #[ORM\Column(length: 10)]
        public string $subjectType,
        #[ORM\Column]
        public int $amount,
        #[ORM\Column(length: 3)]
        public string $currency,
        /** once | monthly | yearly */
        #[ORM\Column(name: 'billing_interval', length: 8)]
        public string $interval,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }
}
