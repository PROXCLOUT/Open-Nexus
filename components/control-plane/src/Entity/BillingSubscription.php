<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** One-to-one link of a subscription to the provider's subscription, with the last verified payment state (contracts/billing.md). */
#[ORM\Entity]
#[ORM\Table(name: 'billing_subscriptions')]
#[ORM\Index(columns: ['customer_id'])]
class BillingSubscription
{
    /** none | trial | active | past_due | unpaid | canceled */
    #[ORM\Column(length: 12)]
    public string $status = 'none';

    #[ORM\Column(name: 'billing_interval', length: 5, nullable: true)]
    public ?string $interval = null;

    #[ORM\Column(nullable: true)]
    public ?int $amount = null;

    #[ORM\Column(length: 3, nullable: true)]
    public ?string $currency = null;

    #[ORM\Column(length: 80, nullable: true)]
    public ?string $providerPriceId = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $trialEndsAt = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $currentPeriodEnd = null;

    #[ORM\Column]
    public bool $cancelAtPeriodEnd = false;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $pastDueSince = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $graceEndsAt = null;

    #[ORM\Column]
    public bool $suspendedForNonpayment = false;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $lastVerifiedAt = null;

    /** webhook | reconciliation */
    #[ORM\Column(length: 16, nullable: true)]
    public ?string $lastVerifiedBy = null;

    /** `created` of the newest event applied: older events never overwrite newer state */
    #[ORM\Column]
    public int $eventVersion = 0;

    /** @var list<int> reminder days (from `past_due`) already sent */
    #[ORM\Column(type: 'json')]
    public array $remindersSent = [];

    #[ORM\Column]
    public bool $graceNoticeSent = false;

    public function __construct(
        #[ORM\Id, ORM\Column(length: 26)]
        public string $subscriptionId,
        #[ORM\Column(length: 26)]
        public string $customerId,
        #[ORM\Column(length: 80, unique: true)]
        public string $providerSubscriptionId,
    ) {
    }
}
