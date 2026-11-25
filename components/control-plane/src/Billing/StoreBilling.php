<?php

declare(strict_types=1);

namespace App\Billing;

use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\BillingCustomer;
use App\Entity\BillingSubscription;
use App\Entity\StoreCharge;
use App\Entity\StoreItem;
use App\Entity\Subscription;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Paid Store entries on top of the Stripe connector (Q16): a recurring entry becomes an item of the customer's billed Stripe subscription,
 * a one-time entry a pending invoice item. Nothing here runs when billing is off: the install is then refused (`store.payment_required`).
 */
final readonly class StoreBilling
{
    public function __construct(
        private EntityManagerInterface $em,
        private StripeClient $stripe,
        private BillingConfig $config,
        private Audit $audit,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Whether the price can be collected for the subscription, without side effects.
     *
     * @param array{amount: int, currency: string, interval: string} $price
     *
     * @throws ProblemException 409 store.payment_required, 422 billing.price_currency_mismatch
     */
    public function assertCollectable(array $price, Subscription $subscription): void
    {
        $reason = match (true) {
            !$this->config->isEnabled() => 'billing_disabled',
            $this->em->find(BillingCustomer::class, $subscription->customerId()) === null => 'no_payment_method',
            $price['interval'] !== 'once' && $this->billed($subscription) === null => 'subscription_not_billed',
            default => null,
        };
        $reason === null || throw ProblemException::conflict('store.payment_required', ['reason' => $reason]);
        $price['currency'] === $this->config->get('currency') || throw new ProblemException(422, 'billing.price_currency_mismatch');
    }

    /**
     * Creates the item at the provider and records the charge.
     *
     * @param array{amount: int, currency: string, interval: string} $price
     *
     * @throws ProblemException
     */
    public function charge(StoreItem $item, Subscription $subscription, array $price, string $subjectType, string $actor): StoreCharge
    {
        $this->assertCollectable($price, $subscription);
        $charge = new StoreCharge($subscription->customerId(), $subscription->getId(), $item->getId(), $item->getName(), $subjectType, $price['amount'], $price['currency'], $price['interval']);
        try {
            $customer = $this->em->find(BillingCustomer::class, $subscription->customerId())?->providerCustomerId ?? '';
            if ($price['interval'] === 'once') {
                $remote = $this->stripe->post('/v1/invoiceitems', [
                    'customer' => $customer, 'amount' => $price['amount'], 'currency' => $price['currency'], 'description' => mb_substr($item->getName(), 0, 250),
                    'metadata' => ['nexus_charge_id' => $charge->id, 'nexus_store_item' => $item->getId()],
                ], 'nexus-storecharge-'.$charge->id);
            } else {
                $link = $this->billed($subscription) ?? throw ProblemException::conflict('store.payment_required', ['reason' => 'subscription_not_billed']);
                $remote = $this->stripe->post('/v1/subscription_items', [
                    'subscription' => $link->providerSubscriptionId, 'price' => $this->priceId($item, $price), 'quantity' => 1, 'proration_behavior' => 'create_prorations',
                    'metadata' => ['nexus_charge_id' => $charge->id, 'nexus_store_item' => $item->getId()],
                ], 'nexus-storecharge-'.$charge->id);
            }
        } catch (BillingException $e) {
            throw $e->problem();
        }
        $charge->providerRef = is_string($remote['id'] ?? null) ? $remote['id'] : null;
        $this->em->persist($charge);
        $this->em->flush();
        $this->audit->recordIds($actor, 'store.item.charged', $item->getId(), ['amount' => $price['amount'], 'currency' => $price['currency'], 'interval' => $price['interval']], $charge->customerId, $charge->subscriptionId);

        return $charge;
    }

    /** Points the charge to what was installed. */
    public function attach(StoreCharge $charge, string $subjectId): void
    {
        $charge->subjectId = $subjectId;
        $this->em->flush();
    }

    /** Ends the charge of a removed installation; a failing provider never blocks the removal (the charge stays active and is reported). */
    public function releaseFor(string $subjectType, string $subjectId, string $actor): void
    {
        foreach ($this->em->getRepository(StoreCharge::class)->findBy(['subjectType' => $subjectType, 'subjectId' => $subjectId, 'status' => 'active']) as $charge) {
            $this->release($charge, $actor);
        }
    }

    public function release(StoreCharge $charge, string $actor): void
    {
        try {
            $charge->interval !== 'once' && $charge->providerRef !== null && $this->config->isEnabled()
                && $this->stripe->delete('/v1/subscription_items/'.$charge->providerRef, ['proration_behavior' => 'create_prorations']);
        } catch (BillingException $e) {
            if ($e->errorCode !== 'billing.provider_not_found') {
                $this->audit->recordIds($actor, 'store.item.charge_release_failed', $charge->itemId, ['reason' => $e->errorCode], $charge->customerId, $charge->subscriptionId);

                return;
            }
        }
        $charge->status = 'released';
        $charge->releasedAt = \DateTimeImmutable::createFromInterface($this->clock->now());
        $this->em->flush();
        $this->audit->recordIds($actor, 'store.item.charge_released', $charge->itemId, ['interval' => $charge->interval], $charge->customerId, $charge->subscriptionId);
    }

    private function billed(Subscription $subscription): ?BillingSubscription
    {
        $link = $this->em->find(BillingSubscription::class, $subscription->getId());

        return $link !== null && in_array($link->status, ['trial', 'active', 'past_due'], true) ? $link : null;
    }

    /** The linked price, or one created at the provider for the amount (and remembered on the entry). @param array{amount: int, currency: string, interval: string} $price */
    private function priceId(StoreItem $item, array $price): string
    {
        $pricing = $item->getPricing() ?? [];
        if (is_string($pricing['providerPriceId'] ?? null)) {
            return $pricing['providerPriceId'];
        }
        $key = $item->getId().'-'.$price['amount'].'-'.$price['currency'].'-'.$price['interval'].'-'.$this->config->get('mode');
        $product = $this->stripe->post('/v1/products', ['name' => mb_substr($item->getName(), 0, 250), 'metadata' => ['nexus_store_item' => $item->getId()]], 'nexus-storeproduct-'.$key);
        $created = $this->stripe->post('/v1/prices', [
            'product' => (string) $product['id'], 'currency' => $price['currency'], 'unit_amount' => $price['amount'],
            'recurring' => ['interval' => $price['interval'] === 'yearly' ? 'year' : 'month'],
            'tax_behavior' => $this->config->get('pricesIncludeTax') ? 'inclusive' : 'exclusive',
            'metadata' => ['nexus_store_item' => $item->getId()],
        ], 'nexus-storeprice-'.$key);
        $id = (string) $created['id'];
        $item->setPricing(['providerPriceId' => $id] + $pricing);
        $this->em->flush();

        return $id;
    }
}
