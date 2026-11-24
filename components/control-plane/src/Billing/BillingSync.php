<?php

declare(strict_types=1);

namespace App\Billing;

use App\Audit\Audit;
use App\Entity\BillingPrice;
use App\Entity\BillingSubscription;
use App\Entity\Customer;
use App\Entity\Finding;
use App\Entity\Subscription;
use App\Event\Events;
use App\Job\JobQueue;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Takes a provider subscription object (always read by API, never trusted from an event body or a redirect) into the verified local state
 * and starts the consequences: dunning clock, plan change, resume, suspension on cancellation (contracts/billing.md "Zustände").
 */
final readonly class BillingSync
{
    public const ACTOR = 'system:billing';
    private const STATUS = ['trialing' => 'trial', 'active' => 'active', 'paused' => 'active', 'past_due' => 'past_due', 'unpaid' => 'unpaid', 'canceled' => 'canceled', 'incomplete' => 'none', 'incomplete_expired' => 'none'];

    public function __construct(
        private EntityManagerInterface $em,
        private BillingConfig $config,
        private Events $events,
        private JobQueue $jobs,
        private ClockInterface $clock,
        private Audit $audit,
    ) {
    }

    /**
     * @param array<string, mixed> $sub     the provider's subscription object, fetched by API
     * @param string               $by      webhook | reconciliation
     * @param int|null             $version `created` of the triggering event; an older one never overwrites newer state
     *
     * @return string applied | out_of_order
     */
    public function apply(BillingSubscription $link, array $sub, string $by, ?int $version = null): string
    {
        if ($version !== null && $version < $link->eventVersion) {
            return 'out_of_order';
        }
        $link->eventVersion = max($link->eventVersion, $version ?? 0);
        $now = $this->now();
        $old = $link->status;
        $new = self::STATUS[(string) ($sub['status'] ?? '')] ?? 'none';

        $item = $sub['items']['data'][0] ?? [];
        $price = (array) ($item['price'] ?? []);
        $link->providerPriceId = is_string($price['id'] ?? null) ? $price['id'] : $link->providerPriceId;
        $interval = $price['recurring']['interval'] ?? null;
        $link->interval = in_array($interval, ['month', 'year'], true) ? $interval : $link->interval;
        $link->amount = isset($price['unit_amount']) ? (int) $price['unit_amount'] : $link->amount;
        $link->currency = is_string($price['currency'] ?? null) ? strtolower($price['currency']) : $link->currency;
        $link->trialEndsAt = isset($sub['trial_end']) && $new === 'trial' ? $this->at((int) $sub['trial_end']) : null;
        $end = $sub['current_period_end'] ?? $item['current_period_end'] ?? null;
        $link->currentPeriodEnd = $end === null ? $link->currentPeriodEnd : $this->at((int) $end);
        $link->cancelAtPeriodEnd = ($sub['cancel_at_period_end'] ?? false) === true;
        $link->status = $new;
        $link->lastVerifiedAt = $now;
        $link->lastVerifiedBy = $by;

        $subscription = $this->em->find(Subscription::class, $link->subscriptionId);
        $ids = ['customerId' => $link->customerId, 'subscriptionId' => $link->subscriptionId];
        $names = ['subscription' => $subscription?->getName() ?? $link->subscriptionId, 'customer' => $this->customerName($link->customerId)];

        $late = in_array($new, ['past_due', 'unpaid'], true);
        if ($late && $link->pastDueSince === null) {
            $link->pastDueSince = $now;
            $link->graceEndsAt = $now->modify('+'.(int) $this->config->get('graceDays').' days');
            $link->remindersSent = [];
            $link->graceNoticeSent = false;
            $this->events->publish('billing.past_due', $names + ['graceEndsAt' => $link->graceEndsAt->format('Y-m-d\TH:i:s\Z')], $ids, 'billing.past_due:'.$link->subscriptionId.':'.$now->getTimestamp());
        } elseif (!$late) {
            $link->pastDueSince = null;
            $link->graceEndsAt = null;
            $link->remindersSent = [];
            $link->graceNoticeSent = false;
        }
        $this->em->flush();

        if (in_array($new, ['active', 'trial'], true) && $subscription !== null && $subscription->isSuspended() && $subscription->getSuspendedBy() === 'billing') {
            $link->suspendedForNonpayment = false;
            $this->em->flush();
            $this->jobs->enqueue('subscription.resume', self::ACTOR, $subscription->getName(), ['subscriptionId' => $subscription->getId()], $subscription, ['type' => 'subscription', 'id' => $subscription->getId()]);
            $this->events->publish('billing.resumed', $names, $ids, 'billing.resumed:'.$link->subscriptionId.':'.$now->getTimestamp());
            $this->audit->record(self::ACTOR, 'billing.resume.triggered', $link->subscriptionId, ['verified_by' => $by], $subscription);
        }
        if ($new === 'canceled' && $old !== 'canceled') {
            $this->events->publish('billing.subscription_canceled', $names + ['endsAt' => ($link->currentPeriodEnd ?? $now)->format('Y-m-d\TH:i:s\Z')], $ids, 'billing.canceled:'.$link->subscriptionId);
            $subscription !== null && $this->suspend($subscription, 'canceled');
        }
        $old !== $new && $this->audit->record(self::ACTOR, 'billing.status.changed', $link->subscriptionId, ['from' => $old, 'to' => $new, 'verified_by' => $by], $subscription);

        $this->followPrice($link, $subscription, $by);

        return 'applied';
    }

    /** Suspends with `suspendedBy: billing`; the job does nothing when the subscription is suspended already (other cause stays). */
    public function suspend(Subscription $subscription, string $reason): void
    {
        if (!$subscription->isActive()) {
            return;
        }
        $this->jobs->enqueue('subscription.suspend', self::ACTOR, $subscription->getName(), ['subscriptionId' => $subscription->getId(), 'by' => 'billing', 'reason' => $reason], $subscription, ['type' => 'subscription', 'id' => $subscription->getId()]);
        $this->audit->record(self::ACTOR, 'billing.suspend.triggered', $subscription->getId(), ['reason' => $reason], $subscription);
    }

    /** The plan behind the provider's price: a confirmed change (webhook) moves the limits, a difference found by reconciliation is only reported. */
    private function followPrice(BillingSubscription $link, ?Subscription $subscription, string $by): void
    {
        if ($subscription === null || $link->providerPriceId === null || $link->status === 'canceled' || $link->status === 'none') {
            return;
        }
        $mapped = $this->em->getRepository(BillingPrice::class)->findOneBy(['providerPriceId' => $link->providerPriceId, 'status' => 'ok']);
        if ($mapped === null) {
            $this->mismatch($link, 'unknown_object', $subscription->getPlan()->getName(), $link->providerPriceId);

            return;
        }
        if ($mapped->planId === $subscription->getPlan()->getId()) {
            return;
        }
        if ($by === 'webhook') {
            $this->jobs->enqueue('subscription.change_plan', self::ACTOR, $subscription->getName(), ['subscriptionId' => $subscription->getId(), 'planId' => $mapped->planId], $subscription, ['type' => 'subscription', 'id' => $subscription->getId()]);

            return;
        }
        $this->mismatch($link, 'plan_price', $subscription->getPlan()->getName(), $mapped->planId);
    }

    /** `billing.reconciliation_mismatch` plus one merged finding (`source: billing`); never a suspension */
    public function mismatch(BillingSubscription $link, string $reason, string $expected, string $actual): void
    {
        $subscription = $this->em->find(Subscription::class, $link->subscriptionId);
        $ids = ['customerId' => $link->customerId, 'subscriptionId' => $link->subscriptionId];
        $fingerprint = substr('billing.mismatch:'.$reason.':'.$link->subscriptionId, 0, 80);
        $names = ['subscription' => $subscription?->getName() ?? $link->subscriptionId, 'customer' => $this->customerName($link->customerId), 'reason' => $reason, 'expected' => $expected, 'actual' => $actual, 'provider' => 'stripe'];
        $open = $this->em->getRepository(Finding::class)->findOneBy(['fingerprint' => $fingerprint, 'status' => 'open']) ?? $this->em->getRepository(Finding::class)->findOneBy(['fingerprint' => $fingerprint, 'status' => 'acknowledged']);
        if ($open !== null) {
            $open->seenAgain([['source' => 'billing', 'time' => gmdate('Y-m-d\TH:i:s\Z'), 'text' => $reason]]);
            $this->em->flush();

            return;
        }
        $finding = new Finding(
            $fingerprint, null, 'billing', 'server', 'warning', $names, $ids,
            [['source' => 'billing', 'time' => gmdate('Y-m-d\TH:i:s\Z'), 'text' => $reason.': '.$expected.' / '.$actual]],
            [['id' => 'reconcile', 'key' => 'finding.billing.reconciliation_mismatch.action.reconcile', 'requiresConfirm' => false, 'destructive' => false], ['id' => 'sync_prices', 'key' => 'finding.billing.reconciliation_mismatch.action.sync_prices', 'requiresConfirm' => false, 'destructive' => false]],
            false, Finding::dueIn('warning', false),
        );
        $this->em->persist($finding);
        $this->em->flush();
        $this->events->publish('billing.reconciliation_mismatch', $names, $ids + ['findingId' => $finding->getId()], 'billing.mismatch:'.$fingerprint.':'.gmdate('Ymd'));
    }

    private function customerName(string $customerId): string
    {
        return $this->em->find(Customer::class, $customerId)?->getName() ?? $customerId;
    }

    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now());
    }

    private function at(int $ts): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@'.$ts));
    }
}
