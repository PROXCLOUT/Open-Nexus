<?php

declare(strict_types=1);

namespace App\Billing;

use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\BillingCheckout;
use App\Entity\BillingCustomer;
use App\Entity\BillingEvent;
use App\Entity\BillingSubscription;
use App\Entity\Customer;
use App\Entity\Subscription;
use App\Event\Events;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * One verified provider event: claim its id (deduplication), then read the affected object by API and apply it. The event is the trigger, never the
 * proof; the body is never stored. Subscribed events: checkout.session.completed, customer.subscription.created|updated|deleted, invoice.paid,
 * invoice.payment_failed, invoice.finalized, customer.updated (contracts/billing.md).
 */
final readonly class WebhookProcessor
{
    public const TYPES = ['checkout.session.completed', 'customer.subscription.created', 'customer.subscription.updated', 'customer.subscription.deleted', 'invoice.paid', 'invoice.payment_failed', 'invoice.finalized', 'customer.updated'];

    public function __construct(
        private EntityManagerInterface $em,
        private StripeClient $stripe,
        private BillingSync $sync,
        private BillingService $service,
        private BillingConfig $config,
        private Events $events,
        private Audit $audit,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param array<string, mixed> $event the verified event
     *
     * @return string processed | duplicate | ignored
     *
     * @throws BillingException provider unreachable: the event stays `failed`, the provider retries it
     */
    public function handle(array $event): string
    {
        $id = (string) ($event['id'] ?? '');
        $type = (string) ($event['type'] ?? '');
        if (preg_match('/^evt_[A-Za-z0-9_]{1,70}$/', $id) !== 1 || preg_match('/^[a-z_.]{1,80}$/', $type) !== 1) {
            throw new ProblemException(400, 'billing.webhook_invalid');
        }
        $record = $this->claim($id, $type);
        if ($record === null) {
            $this->audit->record('system:billing', 'billing.webhook.received', $id, ['type' => $type, 'result' => 'duplicate']);

            return 'duplicate';
        }
        $this->config->patch(['webhookLastEventAt' => gmdate('Y-m-d\TH:i:s\Z')]);
        try {
            $result = in_array($type, self::TYPES, true) ? $this->dispatch($type, $event) : 'ignored';
            $record->status = $result === 'processed' ? 'processed' : ($result === 'out_of_order' ? 'out_of_order' : 'ignored');
            $record->errorCode = null;
        } catch (BillingException $e) {
            $this->finish($record, 'failed', $e->errorCode);
            $this->audit->record('system:billing', 'billing.webhook.received', $id, ['type' => $type, 'result' => 'failed']);
            throw $e;
        } catch (ProblemException $e) {
            $this->finish($record, 'failed', $e->errorCode);
            $this->audit->record('system:billing', 'billing.webhook.received', $id, ['type' => $type, 'result' => 'failed']);

            return 'processed'; // a decision of ours (mismatch), not a delivery problem: the provider need not repeat it
        }
        $record->processedAt = \DateTimeImmutable::createFromInterface($this->clock->now());
        $this->em->flush();
        $this->audit->record('system:billing', 'billing.webhook.received', $id, ['type' => $type, 'result' => $record->status]);

        return $record->status === 'processed' ? 'processed' : 'ignored';
    }

    /** Stores the id once; a failed earlier attempt is claimed again. @return BillingEvent|null null = already seen */
    private function claim(string $id, string $type): ?BillingEvent
    {
        $existing = $this->em->find(BillingEvent::class, $id);
        if ($existing !== null) {
            if ($existing->status !== 'failed') {
                return null;
            }
            $existing->status = 'received';

            return $existing;
        }
        try {
            $this->em->getConnection()->insert('billing_events', ['id' => $id, 'type' => $type, 'status' => 'received', 'received_at' => gmdate('Y-m-d H:i:s')]);
        } catch (UniqueConstraintViolationException) {
            return null; // a parallel delivery won
        }

        return $this->em->find(BillingEvent::class, $id);
    }

    private function finish(BillingEvent $record, string $status, string $code): void
    {
        $record->status = $status;
        $record->errorCode = substr($code, 0, 80);
        $record->processedAt = \DateTimeImmutable::createFromInterface($this->clock->now());
        $this->em->flush();
    }

    /** @param array<string, mixed> $event */
    private function dispatch(string $type, array $event): string
    {
        $object = (array) ($event['data']['object'] ?? []);
        $version = (int) ($event['created'] ?? 0);

        return match (true) {
            $type === 'checkout.session.completed' => $this->checkout($object, $version),
            str_starts_with($type, 'customer.subscription.') => $this->subscription((string) ($object['id'] ?? ''), $version),
            $type === 'customer.updated' => $this->customerUpdated((string) ($object['id'] ?? '')),
            default => $this->invoice($type, $object, $version),
        };
    }

    /** @param array<string, mixed> $object */
    private function checkout(array $object, int $version): string
    {
        $id = (string) ($object['id'] ?? '');
        $checkout = $this->em->getRepository(BillingCheckout::class)->findOneBy(['providerSessionId' => $id]);
        if ($checkout === null || $id === '') {
            return 'ignored'; // not one of ours (metadata alone proves nothing)
        }
        $session = $this->stripe->get('/v1/checkout/sessions/'.$id);
        $this->service->completeCheckout($checkout, $session, 'webhook', $version);

        return 'processed';
    }

    private function subscription(string $providerId, int $version): string
    {
        $link = $providerId === '' ? null : $this->em->getRepository(BillingSubscription::class)->findOneBy(['providerSubscriptionId' => $providerId]);
        if ($link === null) {
            return 'ignored'; // created by the checkout that is still being confirmed; the checkout event or the reconciliation links it
        }

        return $this->sync->apply($link, $this->stripe->get('/v1/subscriptions/'.$providerId), 'webhook', $version) === 'applied' ? 'processed' : 'out_of_order';
    }

    private function customerUpdated(string $providerId): string
    {
        $link = $providerId === '' ? null : $this->em->getRepository(BillingCustomer::class)->findOneBy(['providerCustomerId' => $providerId]);
        if ($link === null) {
            return 'ignored';
        }
        $this->service->syncPaymentMethod($link);

        return 'processed';
    }

    /** @param array<string, mixed> $invoice */
    private function invoice(string $type, array $invoice, int $version): string
    {
        $providerSub = $invoice['subscription'] ?? $invoice['parent']['subscription_details']['subscription'] ?? null;
        $providerSub = is_array($providerSub) ? ($providerSub['id'] ?? null) : $providerSub;
        $link = is_string($providerSub) ? $this->em->getRepository(BillingSubscription::class)->findOneBy(['providerSubscriptionId' => $providerSub]) : null;
        if ($link === null) {
            return 'ignored';
        }
        $this->service->forgetInvoices($link->customerId);
        if ($type !== 'invoice.finalized') {
            $subscription = $this->em->find(Subscription::class, $link->subscriptionId);
            $customer = $this->em->find(Customer::class, $link->customerId);
            $paid = $type === 'invoice.paid';
            $this->events->publish($paid ? 'billing.payment_succeeded' : 'billing.payment_failed', [
                'subscription' => $subscription?->getName() ?? $link->subscriptionId, 'customer' => $customer?->getName() ?? $link->customerId,
                'amount' => (int) ($invoice[$paid ? 'amount_paid' : 'amount_due'] ?? 0), 'currency' => strtolower((string) ($invoice['currency'] ?? '')),
                'invoice' => (string) ($invoice['id'] ?? ''),
            ] + ($paid ? [] : ['attempt' => (int) ($invoice['attempt_count'] ?? 1)]), ['customerId' => $link->customerId, 'subscriptionId' => $link->subscriptionId], 'billing.'.$type.':'.($invoice['id'] ?? '').':'.($invoice['attempt_count'] ?? 0));
        }

        return $this->sync->apply($link, $this->stripe->get('/v1/subscriptions/'.$link->providerSubscriptionId), 'webhook', $version) === 'applied' ? 'processed' : 'out_of_order';
    }
}
