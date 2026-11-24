<?php

declare(strict_types=1);

namespace App\Billing;

use App\Audit\Audit;
use App\Entity\BillingSubscription;
use App\Entity\Customer;
use App\Entity\Subscription;
use App\Event\Events;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * The dunning clock and the reconciliation (contracts/billing.md "Regeln der Mahnstufen"): reminders, the notice before the grace period ends,
 * then ALWAYS an active check with the provider before any consequence, and only a confirmed `past_due`/`unpaid` suspends (`suspendedBy: billing`).
 * A disturbed connector freezes the clock: nothing is suspended while the connection is not usable. Never deletes anything.
 */
final readonly class BillingDunning
{
    public function __construct(
        private EntityManagerInterface $em,
        private StripeClient $stripe,
        private BillingConfig $config,
        private BillingSync $sync,
        private BillingService $service,
        private BillingPrices $prices,
        private Events $events,
        private Audit $audit,
        private ClockInterface $clock,
    ) {
    }

    /** @return array{reminders: int, notices: int, suspended: int, recovered: int, paused: bool} */
    public function run(): array
    {
        $stats = ['reminders' => 0, 'notices' => 0, 'suspended' => 0, 'recovered' => 0, 'paused' => false];
        if (!$this->config->isEnabled()) {
            return $stats;
        }
        if (in_array($this->config->connection()['state'], ['key_invalid', 'mode_mismatch'], true)) {
            return ['paused' => true] + $stats;
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $reminderDays = array_map('intval', (array) $this->config->get('reminderDays'));
        $noticeDays = (int) $this->config->get('graceEndingNoticeDays');
        foreach ($this->em->getRepository(BillingSubscription::class)->findBy(['status' => ['past_due', 'unpaid']]) as $link) {
            if ($link->pastDueSince === null || $link->graceEndsAt === null) {
                continue;
            }
            $subscription = $this->em->find(Subscription::class, $link->subscriptionId);
            if ($subscription === null) {
                continue;
            }
            $ids = ['customerId' => $link->customerId, 'subscriptionId' => $link->subscriptionId];
            $names = ['subscription' => $subscription->getName(), 'customer' => $this->customerName($link->customerId), 'graceEndsAt' => $link->graceEndsAt->format('Y-m-d\TH:i:s\Z')];
            $days = (int) floor(($now->getTimestamp() - $link->pastDueSince->getTimestamp()) / 86400);

            foreach ($reminderDays as $n => $day) {
                if ($day > 0 && $days >= $day && !in_array($day, $link->remindersSent, true)) {
                    $link->remindersSent = [...$link->remindersSent, $day];
                    $this->em->flush();
                    $this->events->publish('billing.past_due', $names + ['reminder' => $n + 1], $ids, 'billing.reminder:'.$link->subscriptionId.':'.$link->pastDueSince->getTimestamp().':'.$day);
                    ++$stats['reminders'];
                }
            }
            if (!$link->graceNoticeSent && $now >= $link->graceEndsAt->modify('-'.$noticeDays.' days') && $now < $link->graceEndsAt) {
                $link->graceNoticeSent = true;
                $this->em->flush();
                $this->events->publish('billing.grace_ending', $names + ['daysLeft' => max(0, (int) ceil(($link->graceEndsAt->getTimestamp() - $now->getTimestamp()) / 86400))], $ids, 'billing.grace_ending:'.$link->subscriptionId.':'.$link->pastDueSince->getTimestamp());
                ++$stats['notices'];
            }
            if ($now < $link->graceEndsAt) {
                continue;
            }
            try { // before every consequence: ask the provider, do not believe the last webhook
                $this->sync->apply($link, $this->stripe->get('/v1/subscriptions/'.$link->providerSubscriptionId), 'reconciliation');
            } catch (BillingException) {
                continue; // provider not reachable: no consequence
            }
            if (!in_array($link->status, ['past_due', 'unpaid'], true)) {
                ++$stats['recovered'];
                continue;
            }
            if (!$link->suspendedForNonpayment) {
                $link->suspendedForNonpayment = true;
                $this->em->flush();
                $this->sync->suspend($subscription, 'nonpayment');
                $this->events->publish('billing.suspended_for_nonpayment', ['subscription' => $subscription->getName(), 'customer' => $this->customerName($link->customerId)], $ids, 'billing.suspended:'.$link->subscriptionId.':'.$link->pastDueSince->getTimestamp());
                ++$stats['suspended'];
            }
        }

        return $stats;
    }

    /**
     * Reads every linked subscription and every open checkout by API, corrects missed or late events and reports differences (never a suspension).
     *
     * @return array{checked: int, corrected: int, mismatches: int, checkouts: int}
     */
    public function reconcile(): array
    {
        $this->config->requireEnabled();
        $stats = ['checked' => 0, 'corrected' => 0, 'mismatches' => 0, 'checkouts' => 0];
        try {
            $stats['checkouts'] = $this->service->completeOpenCheckouts();
            foreach ($this->em->getRepository(BillingSubscription::class)->findAll() as $link) {
                ++$stats['checked'];
                try {
                    $remote = $this->stripe->get('/v1/subscriptions/'.$link->providerSubscriptionId);
                } catch (BillingException $e) {
                    if ($e->errorCode !== 'billing.provider_not_found') {
                        throw $e;
                    }
                    $this->sync->mismatch($link, 'unknown_object', $link->providerSubscriptionId, '-');
                    ++$stats['mismatches'];
                    continue;
                }
                $before = $link->status;
                $this->sync->apply($link, $remote, 'reconciliation');
                if ($before !== $link->status && $before !== 'none') {
                    $this->sync->mismatch($link, 'status', $before, $link->status);
                    ++$stats['corrected'];
                    ++$stats['mismatches'];
                }
            }
            $this->prices->sync();
        } catch (BillingException $e) {
            $this->config->patch(['connection' => ['state' => $e->errorCode === 'billing.key_invalid' ? 'key_invalid' : 'unreachable'] + ($this->config->raw()['connection'] ?? [])]);
            throw $e;
        }
        $this->config->patch(['lastReconciledAt' => gmdate('Y-m-d\TH:i:s\Z'), 'connection' => ['state' => 'ok', 'checkedAt' => gmdate('Y-m-d\TH:i:s\Z')] + ($this->config->raw()['connection'] ?? [])]);
        $this->audit->record('system:billing', 'billing.reconcile.run', 'billing', $stats);

        return $stats;
    }

    /** Whether the planned reconciliation is due (`reconcileIntervalMinutes` since the last one) */
    public function reconcileDue(): bool
    {
        $last = $this->config->raw()['lastReconciledAt'] ?? null;

        return $last === null || $this->clock->now()->getTimestamp() >= strtotime((string) $last) + 60 * (int) $this->config->get('reconcileIntervalMinutes');
    }

    private function customerName(string $id): string
    {
        return $this->em->find(Customer::class, $id)?->getName() ?? $id;
    }
}
