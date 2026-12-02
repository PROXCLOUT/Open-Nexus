<?php

declare(strict_types=1);

namespace App\Billing;

use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\BillingCheckout;
use App\Entity\BillingCustomer;
use App\Entity\BillingSubscription;
use App\Entity\Customer;
use App\Entity\StoreCharge;
use App\Entity\Subscription;
use App\Event\Events;
use App\Subscription\Subscriptions;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Customer side of the connector: the provider customer (created on demand), hosted checkout and portal sessions (no card data ever touches the
 * panel), checkout completion, the card summary, the invoice list (cache of at most 5 minutes) and the `CustomerBilling` view.
 */
final readonly class BillingService
{
    private const INVOICE_TTL = 300;
    private const CHECKOUT_MINUTES = 30;

    public function __construct(
        private EntityManagerInterface $em,
        private StripeClient $stripe,
        private BillingConfig $config,
        private BillingPrices $prices,
        private BillingSync $sync,
        private Subscriptions $subscriptions,
        private Events $events,
        private Audit $audit,
        private ClockInterface $clock,
        private CacheItemPoolInterface $cache,
        #[Autowire('%env(DEFAULT_URI)%')]
        private string $panelUri,
    ) {
    }

    /** @param list<string> $permissions @return array<string, mixed> `CustomerBilling` */
    public function view(Customer $customer, array $permissions, bool $stale = false): array
    {
        $link = $this->em->find(BillingCustomer::class, $customer->getId());
        $links = [];
        foreach ($this->em->getRepository(BillingSubscription::class)->findBy(['customerId' => $customer->getId()]) as $l) {
            $links[$l->subscriptionId] = $l;
        }
        $rows = [];
        foreach ($this->em->getRepository(Subscription::class)->findBy(['customer' => $customer], ['name' => 'ASC']) as $subscription) {
            $rows[] = $this->subscriptionRow($subscription, $links[$subscription->getId()] ?? null);
        }

        return [
            'customerId' => $customer->getId(),
            'providerLinked' => $link !== null,
            'profileSync' => $link === null || $link->profileSyncState === null ? null : [
                'state' => $link->profileSyncState, 'errorCode' => $link->profileSyncError,
                'syncedAt' => $link->profileSyncedAt === null ? null : $link->profileSyncedAt->format('Y-m-d\TH:i:s\Z'),
            ],
            'subscriptions' => $rows,
            'storeItems' => array_map(static fn (StoreCharge $c) => [
                'chargeId' => $c->id, 'itemId' => $c->itemId, 'name' => $c->itemName, 'subscriptionId' => $c->subscriptionId, 'kind' => $c->subjectType,
                'amount' => $c->amount, 'currency' => $c->currency, 'interval' => $c->interval, 'installedAt' => $c->createdAt->format('Y-m-d\TH:i:s\Z'),
            ], $this->em->getRepository(StoreCharge::class)->findBy(['customerId' => $customer->getId(), 'status' => 'active'], ['createdAt' => 'ASC'])),
            'paymentMethod' => $link?->paymentMethod,
            'pendingCheckout' => $this->pending($customer),
            'stale' => $stale,
            'permissions' => $permissions,
        ];
    }

    /** Active comparison for one customer (`refresh`): subscriptions, open checkouts, card summary. @throws ProblemException 502 billing.provider_error */
    public function refresh(Customer $customer): void
    {
        try {
            foreach ($this->em->getRepository(BillingSubscription::class)->findBy(['customerId' => $customer->getId()]) as $link) {
                $this->sync->apply($link, $this->stripe->get('/v1/subscriptions/'.$link->providerSubscriptionId), 'reconciliation');
            }
            $this->completeOpenCheckouts($customer->getId());
            ($link = $this->em->find(BillingCustomer::class, $customer->getId())) === null || $this->syncPaymentMethod($link);
        } catch (BillingException $e) {
            throw $e->problem();
        }
    }

    /**
     * An open hosted checkout whose webhook is missing: ask the provider for the session (read by API, never believed from the redirect).
     *
     * @return int checkouts completed
     */
    public function completeOpenCheckouts(?string $customerId = null): int
    {
        $done = 0;
        $criteria = ['status' => ['open', 'awaiting_confirmation']] + ($customerId === null ? [] : ['customerId' => $customerId]);
        foreach ($this->em->getRepository(BillingCheckout::class)->findBy($criteria) as $checkout) {
            if ($checkout->providerSessionId === null) {
                $this->expire($checkout);
                continue;
            }
            $session = $this->stripe->get('/v1/checkout/sessions/'.$checkout->providerSessionId);
            if ($this->completeCheckout($checkout, $session, 'reconciliation', null)) {
                ++$done;
            } elseif (($session['status'] ?? '') === 'expired') {
                $checkout->status = 'expired';
                $this->em->flush();
            } else {
                $this->expire($checkout);
            }
        }

        return $done;
    }

    /**
     * Turns a completed checkout session into a billed subscription after checking it against the panel's own record: session id, customer, plan and
     * price (never the event metadata alone).
     *
     * @param array<string, mixed> $session the session object read by API
     *
     * @return bool completed
     *
     * @throws BillingException
     * @throws ProblemException 409 billing.checkout_mismatch
     */
    public function completeCheckout(BillingCheckout $checkout, array $session, string $by, ?int $version): bool
    {
        if ($checkout->status === 'completed') {
            return true;
        }
        if (($session['id'] ?? null) !== $checkout->providerSessionId || ($session['status'] ?? '') !== 'complete' || !in_array($session['payment_status'] ?? '', ['paid', 'no_payment_required'], true)) {
            return false;
        }
        $customer = $this->em->find(Customer::class, $checkout->customerId) ?? throw ProblemException::notFound('customer.not_found');
        $provider = $this->em->find(BillingCustomer::class, $checkout->customerId);
        $sessionCustomer = is_array($session['customer'] ?? null) ? ($session['customer']['id'] ?? null) : ($session['customer'] ?? null);
        if ($provider === null || $sessionCustomer !== $provider->providerCustomerId) {
            throw ProblemException::conflict('billing.checkout_mismatch', ['reason' => 'customer']);
        }
        $providerSubscriptionId = is_array($session['subscription'] ?? null) ? ($session['subscription']['id'] ?? null) : ($session['subscription'] ?? null);
        is_string($providerSubscriptionId) || throw ProblemException::conflict('billing.checkout_mismatch', ['reason' => 'subscription']);
        $remote = $this->stripe->get('/v1/subscriptions/'.$providerSubscriptionId);
        $expected = $this->prices->find($checkout->planId, $checkout->interval);
        $actual = $remote['items']['data'][0]['price']['id'] ?? null;
        if ($expected === null || $expected->providerPriceId !== $actual) {
            $this->events->publish('billing.reconciliation_mismatch', ['subscription' => (string) $checkout->subscriptionName, 'customer' => $customer->getName(), 'reason' => 'plan_price', 'expected' => (string) $expected?->providerPriceId, 'actual' => (string) $actual, 'provider' => 'stripe'], ['customerId' => $customer->getId()], 'billing.checkout_mismatch:'.$checkout->id);
            throw ProblemException::conflict('billing.checkout_mismatch', ['reason' => 'price']);
        }

        $link = $this->em->getRepository(BillingSubscription::class)->findOneBy(['providerSubscriptionId' => $providerSubscriptionId]);
        if ($link === null) {
            $subscriptionId = $checkout->subscriptionId;
            if ($subscriptionId === null) {
                $plan = $this->em->find(\App\Entity\ServicePlan::class, $checkout->planId) ?? throw ProblemException::notFound('serviceplan.not_found');
                $job = $this->subscriptions->create($customer, $plan, $checkout->subscriptionName ?? $plan->getName(), null, null, BillingSync::ACTOR);
                $subscriptionId = (string) $job->getPayload()['subscriptionId'];
            }
            $link = new BillingSubscription($subscriptionId, $customer->getId(), $providerSubscriptionId);
            $this->em->persist($link);
            $this->em->flush();
        }
        $this->sync->apply($link, $remote, $by, $version);
        $checkout->status = 'completed';
        $this->em->flush();

        return true;
    }

    /** Hosted Checkout page for a purchase (new subscription, or a manual one that becomes billed), or the hosted plan change of a billed one. @return array<string, mixed> `HostedSession` */
    public function checkout(Customer $customer, string $planId, string $interval, ?string $subscriptionId, ?string $subscriptionName, string $actor): array
    {
        $this->config->requireEnabled();
        in_array($interval, ['month', 'year'], true) || throw ProblemException::invalid('interval', 'month or year');
        $customer->isSuspended() && throw ProblemException::conflict('customer.suspended');
        $price = $this->prices->find($planId, $interval);
        $price !== null && $price->status === 'ok' || throw new ProblemException(422, 'billing.plan_not_purchasable', ['planId' => $planId]);
        $plan = $this->em->find(\App\Entity\ServicePlan::class, $planId) ?? throw ProblemException::notFound('serviceplan.not_found');
        $existing = null;
        if ($subscriptionId !== null) {
            $existing = $this->em->find(Subscription::class, $subscriptionId);
            $existing !== null && $existing->customerId() === $customer->getId() || throw ProblemException::notFound('subscription.not_found');
        } else {
            $subscriptionName !== null && mb_strlen($subscriptionName) >= 2 && mb_strlen($subscriptionName) <= 60 || throw ProblemException::invalid('subscriptionName', '2-60 characters');
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        foreach ($this->em->getRepository(BillingCheckout::class)->findBy(['customerId' => $customer->getId(), 'status' => ['open', 'awaiting_confirmation']]) as $open) {
            $open->expiresAt > $now && $open->providerSessionId !== null && throw ProblemException::conflict('billing.checkout_in_progress', ['checkoutId' => $open->id]);
            $this->expire($open);
        }

        try {
            $provider = $this->providerCustomer($customer);
            $link = $existing === null ? null : $this->em->find(BillingSubscription::class, $existing->getId());
            $checkout = new BillingCheckout($customer->getId(), $planId, $interval, $existing?->getId(), $existing === null ? $subscriptionName : null, $now->modify('+'.self::CHECKOUT_MINUTES.' minutes'));
            $this->em->persist($checkout);
            if ($link !== null && $link->status !== 'canceled' && $link->status !== 'none') {
                $session = $this->planChangeSession($provider, $link, $price->providerPriceId);
                $checkout->status = 'awaiting_confirmation';
                $expires = $now->modify('+5 minutes');
                $kind = 'portal';
            } else {
                $params = [
                    'mode' => 'subscription',
                    'customer' => $provider->providerCustomerId,
                    'line_items' => [['price' => $price->providerPriceId, 'quantity' => 1]],
                    'success_url' => $this->returnUrl($customer),
                    'cancel_url' => $this->returnUrl($customer),
                    'client_reference_id' => $checkout->id,
                    'expires_at' => $checkout->expiresAt->getTimestamp(),
                    'metadata' => ['nexus_checkout_id' => $checkout->id],
                    'subscription_data' => ['metadata' => ['nexus_checkout_id' => $checkout->id, 'nexus_customer_id' => $customer->getId(), 'nexus_plan_id' => $plan->getId()]] + ($price->trialDays > 0 ? ['trial_period_days' => $price->trialDays] : []),
                ];
                if ($this->config->get('taxMode') === 'provider_automatic') {
                    $params += ['automatic_tax' => ['enabled' => 'true'], 'customer_update' => ['address' => 'auto', 'name' => 'auto'], 'billing_address_collection' => 'required'];
                }
                $session = $this->stripe->post('/v1/checkout/sessions', $params, 'nexus-checkout-'.$checkout->id);
                $checkout->providerSessionId = (string) ($session['id'] ?? '');
                $expires = $checkout->expiresAt;
                $kind = 'checkout';
            }
            $url = $this->hostedUrl($session);
            $this->em->flush();
        } catch (BillingException $e) {
            throw $e->problem();
        }
        $this->audit->record($actor, 'billing.checkout.created', $customer->getId(), ['plan' => $plan->getName(), 'interval' => $interval, 'kind' => $kind], $customer);

        return ['kind' => $kind, 'url' => $url, 'checkoutId' => $checkout->id, 'expiresAt' => $expires->format('Y-m-d\TH:i:s\Z')];
    }

    /** Hosted customer portal: change card, billing address, cancel at period end. @return array<string, mixed> `HostedSession` */
    public function portal(Customer $customer, string $actor): array
    {
        $this->config->requireEnabled();
        $provider = $this->em->find(BillingCustomer::class, $customer->getId()) ?? throw ProblemException::conflict('billing.portal_unavailable');
        try {
            $session = $this->stripe->post('/v1/billing_portal/sessions', ['customer' => $provider->providerCustomerId, 'return_url' => $this->returnUrl($customer)]);
            $url = $this->hostedUrl($session);
        } catch (BillingException $e) {
            throw $e->problem();
        }
        $this->audit->record($actor, 'billing.portal.created', $customer->getId(), [], $customer);

        return ['kind' => 'portal', 'url' => $url, 'checkoutId' => null, 'expiresAt' => \DateTimeImmutable::createFromInterface($this->clock->now())->modify('+5 minutes')->format('Y-m-d\TH:i:s\Z')];
    }

    /**
     * Invoices from the provider, cached for at most 5 minutes; when the provider fails the last copy comes back with `stale: true`.
     *
     * @return array{items: list<array<string, mixed>>, stale: bool}
     */
    public function invoices(Customer $customer): array
    {
        $provider = $this->em->find(BillingCustomer::class, $customer->getId());
        if ($provider === null) {
            return ['items' => [], 'stale' => false];
        }
        $item = $this->cache->getItem('billing_invoices_'.$customer->getId());
        $cached = $item->isHit() ? $item->get() : null;
        $now = $this->clock->now()->getTimestamp();
        if (is_array($cached) && $cached['at'] > $now - self::INVOICE_TTL) {
            return ['items' => $cached['items'], 'stale' => false];
        }
        try {
            $data = $this->stripe->get('/v1/invoices', ['customer' => $provider->providerCustomerId, 'limit' => 100]);
        } catch (BillingException) {
            return ['items' => is_array($cached) ? $cached['items'] : [], 'stale' => true];
        }
        $byProvider = [];
        foreach ($this->em->getRepository(BillingSubscription::class)->findBy(['customerId' => $customer->getId()]) as $l) {
            $byProvider[$l->providerSubscriptionId] = $l->subscriptionId;
        }
        $items = array_values(array_map(fn (array $i) => $this->invoice($i, $byProvider), array_filter((array) ($data['data'] ?? []), 'is_array')));
        $this->cache->save($item->set(['at' => $now, 'items' => $items])->expiresAfter(86400 * 30));

        return ['items' => $items, 'stale' => false];
    }

    public function forgetInvoices(string $customerId): void
    {
        $this->cache->deleteItem('billing_invoices_'.$customerId);
    }

    public function providerCustomer(Customer $customer): BillingCustomer
    {
        $existing = $this->em->find(BillingCustomer::class, $customer->getId());
        if ($existing !== null) {
            return $existing;
        }
        $taxId = BillingCustomerSync::taxValue($customer);
        $created = $this->stripe->post('/v1/customers', BillingCustomerSync::fields($customer) + [
            'metadata' => ['nexus_customer_id' => $customer->getId()],
        ] + ($taxId === null ? [] : ['tax_id_data' => [['type' => 'eu_vat', 'value' => $taxId]]]) + ($this->config->get('invoicePrefix') === null ? [] : ['invoice_prefix' => $this->config->get('invoicePrefix').strtoupper(substr($customer->getId(), -4))]), 'nexus-customer-'.$customer->getId().'-'.$this->config->get('mode'));
        $link = new BillingCustomer($customer->getId(), (string) $created['id']);
        $this->em->persist($link);
        $this->em->flush();

        return $link;
    }

    /** Keeps only brand, last four, expiry of the default card (never more) */
    public function syncPaymentMethod(BillingCustomer $link): void
    {
        $customer = $this->stripe->get('/v1/customers/'.$link->providerCustomerId, ['expand' => ['invoice_settings.default_payment_method']]);
        $pm = $customer['invoice_settings']['default_payment_method'] ?? null;
        if (!is_array($pm)) {
            $list = $this->stripe->get('/v1/payment_methods', ['customer' => $link->providerCustomerId, 'type' => 'card', 'limit' => 1]);
            $pm = $list['data'][0] ?? null;
        }
        $card = is_array($pm) ? ($pm['card'] ?? null) : null;
        $link->paymentMethod = is_array($card) ? ['type' => 'card', 'brand' => (string) ($card['brand'] ?? ''), 'last4' => (string) ($card['last4'] ?? ''), 'expMonth' => (int) ($card['exp_month'] ?? 0), 'expYear' => (int) ($card['exp_year'] ?? 0)] : null;
        $link->paymentSyncedAt = \DateTimeImmutable::createFromInterface($this->clock->now());
        $this->em->flush();
    }

    /** Deleting a billed subscription: the provider's subscription ends at the end of the paid period (no refund, no immediate cut). Failures are reported, never block the deletion. */
    public function cancelAtPeriodEnd(Subscription $subscription): void
    {
        $link = $this->em->find(BillingSubscription::class, $subscription->getId());
        if ($link === null || $link->status === 'canceled' || !$this->config->isEnabled()) {
            return;
        }
        try {
            $this->stripe->post('/v1/subscriptions/'.$link->providerSubscriptionId, ['cancel_at_period_end' => 'true'], 'nexus-cancel-'.$link->providerSubscriptionId);
            $link->cancelAtPeriodEnd = true;
            $this->em->flush();
            $this->audit->record(BillingSync::ACTOR, 'billing.status.changed', $subscription->getId(), ['to' => 'cancel_at_period_end'], $subscription);
        } catch (BillingException) {
            $this->sync->mismatch($link, 'status', 'canceled', $link->status);
        }
    }

    private function expire(BillingCheckout $checkout): void
    {
        if ($checkout->status !== 'completed') {
            $checkout->status = 'expired';
            $this->em->flush();
        }
    }

    /** @return array<string, mixed> */
    private function planChangeSession(BillingCustomer $provider, BillingSubscription $link, string $priceId): array
    {
        $sub = $this->stripe->get('/v1/subscriptions/'.$link->providerSubscriptionId);
        $item = $sub['items']['data'][0]['id'] ?? null;
        is_string($item) || throw new BillingException('billing.provider_error');
        ($sub['items']['data'][0]['price']['id'] ?? null) !== $priceId || throw ProblemException::conflict('billing.plan_unchanged');

        return $this->stripe->post('/v1/billing_portal/sessions', [
            'customer' => $provider->providerCustomerId,
            'return_url' => $this->returnUrl($this->em->find(Customer::class, $provider->customerId) ?? throw ProblemException::notFound('customer.not_found')),
            'flow_data' => ['type' => 'subscription_update_confirm', 'subscription_update_confirm' => ['subscription' => $link->providerSubscriptionId, 'items' => [['id' => $item, 'price' => $priceId, 'quantity' => 1]]]],
        ]);
    }

    /** Only https pages of the provider are handed to the browser */
    private function hostedUrl(array $session): string
    {
        $url = (string) ($session['url'] ?? '');
        $host = parse_url($url, PHP_URL_HOST);
        $ok = str_starts_with($url, 'https://') && is_string($host) && ($host === 'stripe.com' || str_ends_with($host, '.stripe.com'));
        $ok || throw new BillingException('billing.provider_error');

        return $url;
    }

    private function returnUrl(Customer $customer): string
    {
        return rtrim($this->panelUri, '/').'/billing/return?customerId='.$customer->getId();
    }

    /** @return array<string, mixed>|null */
    private function pending(Customer $customer): ?array
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $newest = null;
        foreach ($this->em->getRepository(BillingCheckout::class)->findBy(['customerId' => $customer->getId()], ['createdAt' => 'DESC'], 1) as $c) {
            $newest = $c;
        }
        if ($newest === null || $newest->expiresAt < $now->modify('-1 hour')) {
            return null;
        }
        $status = $newest->status === 'open' && $newest->expiresAt < $now ? 'expired' : $newest->status;

        return ['checkoutId' => $newest->id, 'planId' => $newest->planId, 'status' => $status, 'expiresAt' => $newest->expiresAt->format('Y-m-d\TH:i:s\Z')];
    }

    /** @return array<string, mixed> `BillingSubscription` */
    private function subscriptionRow(Subscription $subscription, ?BillingSubscription $link): array
    {
        $iso = static fn (?\DateTimeImmutable $t) => $t?->format('Y-m-d\TH:i:s\Z');
        $row = ['subscriptionId' => $subscription->getId(), 'subscriptionName' => $subscription->getName(), 'planId' => $subscription->getPlan()->getId(), 'planName' => $subscription->getPlan()->getName()];
        if ($link === null) {
            return $row + ['status' => 'none', 'interval' => null, 'amount' => null, 'currency' => null, 'cancelAtPeriodEnd' => false, 'suspendedForNonpayment' => false, 'lastVerifiedAt' => null, 'lastVerifiedBy' => null];
        }
        $next = in_array($link->status, ['active', 'trial'], true) && !$link->cancelAtPeriodEnd && ($date = $link->trialEndsAt ?? $link->currentPeriodEnd) !== null && $link->amount !== null
            ? ['date' => $iso($date), 'amount' => $link->amount, 'currency' => (string) $link->currency]
            : null;

        return $row + [
            'status' => $link->status, 'interval' => $link->interval, 'amount' => $link->amount, 'currency' => $link->currency,
            'trialEndsAt' => $iso($link->trialEndsAt), 'currentPeriodEnd' => $iso($link->currentPeriodEnd), 'cancelAtPeriodEnd' => $link->cancelAtPeriodEnd,
            'nextInvoice' => $next, 'pastDueSince' => $iso($link->pastDueSince), 'graceEndsAt' => $iso($link->graceEndsAt),
            'suspendedForNonpayment' => $link->suspendedForNonpayment, 'lastVerifiedAt' => $iso($link->lastVerifiedAt), 'lastVerifiedBy' => $link->lastVerifiedBy,
        ];
    }

    /**
     * @param array<string, mixed>  $i
     * @param array<string, string> $byProvider
     *
     * @return array<string, mixed> `Invoice`
     */
    private function invoice(array $i, array $byProvider): array
    {
        $sub = $i['subscription'] ?? $i['parent']['subscription_details']['subscription'] ?? null;
        $sub = is_array($sub) ? ($sub['id'] ?? null) : $sub;
        $total = (int) ($i['total'] ?? 0);
        $ts = static fn (mixed $t) => is_numeric($t) ? gmdate('Y-m-d\TH:i:s\Z', (int) $t) : null;
        $status = in_array($i['status'] ?? '', ['draft', 'open', 'paid', 'void', 'uncollectible'], true) ? $i['status'] : 'draft';

        return [
            'id' => (string) $i['id'], 'number' => $i['number'] ?? null, 'status' => $status, 'subscriptionId' => is_string($sub) ? ($byProvider[$sub] ?? null) : null,
            'subtotal' => (int) ($i['subtotal'] ?? $total), 'tax' => max(0, $total - (int) ($i['total_excluding_tax'] ?? $total)), 'total' => $total, 'amountDue' => (int) ($i['amount_due'] ?? 0),
            'currency' => strtolower((string) ($i['currency'] ?? $this->config->get('currency'))), 'periodStart' => $ts($i['period_start'] ?? null), 'periodEnd' => $ts($i['period_end'] ?? null),
            'issuedAt' => $ts($i['created'] ?? null) ?? gmdate('Y-m-d\TH:i:s\Z'), 'dueAt' => $ts($i['due_date'] ?? null), 'paidAt' => $ts($i['status_transitions']['paid_at'] ?? null),
            'hostedInvoiceUrl' => $this->providerLink($i['hosted_invoice_url'] ?? null), 'pdfUrl' => $this->providerLink($i['invoice_pdf'] ?? null),
        ];
    }

    private function providerLink(mixed $url): ?string
    {
        return is_string($url) && str_starts_with($url, 'https://') ? $url : null;
    }
}
