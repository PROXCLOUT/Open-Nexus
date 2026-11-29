<?php

declare(strict_types=1);

namespace App\Billing;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Filters;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\BillingCustomer;
use App\Entity\BillingEvent;
use App\Entity\BillingSubscription;
use App\Entity\Customer;
use App\Entity\Finding;
use App\Entity\ServicePlan;
use App\Entity\User;
use App\Job\JobQueue;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Billing connector API (contracts/billing.md, ADR-0012): operator settings, price mapping, jobs, overview, and the customer's billing state,
 * invoices, hosted checkout and portal. Operator endpoints need `billing.manage` (operators only); customer ones are checked at the customer.
 */
final class BillingController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly BillingConfig $config,
        private readonly StripeClient $stripe,
        private readonly BillingPrices $prices,
        private readonly BillingService $service,
        private readonly JobQueue $jobs,
        private readonly Audit $audit,
        private readonly \App\System\SingleOwner $singleOwner,
        #[Autowire(service: 'limiter.billing_refresh')]
        private readonly RateLimiterFactory $refreshLimiter,
    ) {
    }

    #[Op('GET', '/system/billing', 'getSystemBilling', 'billing.read')]
    public function settings(): JsonResponse
    {
        $this->operatorOnly();

        return $this->json($this->config->view());
    }

    #[Op('PUT', '/system/billing', 'setSystemBilling', 'billing.manage')]
    public function saveSettings(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->singleOwner->forbidWhenOn('billing.settings');
        $b = Body::from($request);
        $raw = $this->config->raw();
        $old = $this->config->view();
        $provider = $b->string('provider');
        $provider === 'stripe' || throw new ProblemException(422, 'billing.provider_unsupported');
        $mode = $b->string('mode');
        in_array($mode, ['test', 'live'], true) || throw ProblemException::invalid('mode', 'test or live');
        $currency = $b->string('currency', 3, 3);
        preg_match('/^[a-z]{3}$/', $currency) === 1 || throw ProblemException::invalid('currency', 'three lowercase letters, e.g. eur');
        $taxMode = $b->optionalString('taxMode') ?? 'provider_automatic';
        in_array($taxMode, ['provider_automatic', 'none'], true) || throw ProblemException::invalid('taxMode', 'provider_automatic or none');
        $graceDays = $b->optionalInt('graceDays', 1, 60) ?? 14;
        $reminders = array_map(static fn ($d) => is_int($d) && $d >= 0 && $d < $graceDays ? $d : throw ProblemException::invalid('reminderDays', 'integers from 0 to graceDays-1'), $b->has('reminderDays') ? (array) $b->all()['reminderDays'] : BillingConfig::DEFAULTS['reminderDays']);
        $publishable = $b->optionalString('publishableKey', 0, 200);
        $publishable === null || $publishable === '' || preg_match('/^pk_(test|live)_[A-Za-z0-9]{8,}$/', $publishable) === 1 || throw ProblemException::invalid('publishableKey', 'pk_…');

        $prefix = $b->optionalString('invoicePrefix', 0, 6);
        $prefix === null || $prefix === '' || preg_match('/^[A-Z0-9]{2,6}$/', $prefix) === 1 || throw ProblemException::invalid('invoicePrefix', '2-6 capital letters or digits');

        $data = $raw;
        $changed = [];
        $key = $this->config->secretKey();
        if ($b->has('secretKey')) {
            $new = $b->optionalString('secretKey', 0, 300) ?? '';
            if ($new === '') {
                unset($data['secretKey']);
                $key = null;
            } else {
                BillingConfig::keyMode($new) !== null || throw new ProblemException(422, 'billing.key_invalid');
                $data['secretKey'] = $this->config->encrypt($new);
                $key = $new;
            }
            $data['connection'] = [];
            $changed[] = 'secretKey';
        }
        if ($b->has('webhookSecret')) {
            $new = $b->optionalString('webhookSecret', 0, 300) ?? '';
            $new === '' || preg_match('/^whsec_[A-Za-z0-9+\/=_-]{8,}$/', $new) === 1 || throw ProblemException::invalid('webhookSecret', 'whsec_…');
            if (isset($data['webhookSecret'])) { // the replaced secret keeps verifying for 24 hours
                $data['previousWebhookSecret'] = $data['webhookSecret'];
                $data['previousWebhookUntil'] = $this->config->rotationUntil();
            }
            $new === '' ? $data = array_diff_key($data, ['webhookSecret' => 1]) : $data['webhookSecret'] = $this->config->encrypt($new);
            $changed[] = 'webhookSecret';
        }
        $enabled = $b->optionalBool('enabled') ?? throw ProblemException::invalid('enabled', 'required');
        $key !== null && BillingConfig::keyMode($key) !== $mode && throw new ProblemException(422, 'billing.mode_mismatch');
        $enabled && $key === null && throw new ProblemException(422, 'billing.key_invalid');

        $next = [
            'enabled' => $enabled, 'provider' => $provider, 'mode' => $mode, 'publishableKey' => $publishable === '' ? null : $publishable, 'currency' => $currency, 'taxMode' => $taxMode,
            'pricesIncludeTax' => $b->optionalBool('pricesIncludeTax') ?? true, 'invoicePrefix' => $prefix === '' ? null : $prefix, 'graceDays' => $graceDays, 'reminderDays' => $reminders,
            'graceEndingNoticeDays' => $b->optionalInt('graceEndingNoticeDays', 1, 14) ?? 3, 'reconcileIntervalMinutes' => $b->optionalInt('reconcileIntervalMinutes', 15, 1440) ?? 60,
        ];
        foreach ($next as $field => $value) {
            ($old[$field] ?? null) === $value || $changed[] = $field;
        }
        $this->config->store($next + $data);
        if ($mode !== $old['mode'] || $currency !== $old['currency']) { // prices and customers exist per mode (and per currency)
            $this->prices->reset();
            $mode !== $old['mode'] && $this->em->createQuery('DELETE '.BillingCustomer::class.' c')->execute();
        }
        $this->audit->record($user->getEmail(), 'billing.settings.changed', 'billing', ['fields' => array_values(array_unique($changed)), 'mode' => $mode, 'enabled' => $enabled]);

        return $this->json($this->config->view());
    }

    #[Op('POST', '/system/billing/test-connection', 'testBillingConnection', 'billing.manage')]
    public function test(): JsonResponse
    {
        $this->singleOwner->forbidWhenOn('billing.test');
        $key = $this->config->secretKey() ?? throw ProblemException::conflict('billing.not_enabled');
        $state = ['state' => 'ok', 'checkedAt' => gmdate('Y-m-d\TH:i:s\Z'), 'accountName' => null, 'livemode' => BillingConfig::keyMode($key) === 'live'];
        if (BillingConfig::keyMode($key) !== $this->config->get('mode')) {
            $state['state'] = 'mode_mismatch';
        } else {
            try {
                $account = $this->stripe->get('/v1/account');
                $name = $account['settings']['dashboard']['display_name'] ?? $account['business_profile']['name'] ?? $account['email'] ?? null;
                $state['accountName'] = is_string($name) ? mb_substr($name, 0, 120) : null;
                isset($account['livemode']) && $state['livemode'] = $account['livemode'] === true;
                $state['livemode'] === ($this->config->get('mode') === 'live') || $state['state'] = 'mode_mismatch';
            } catch (BillingException $e) {
                $state['state'] = $e->errorCode === 'billing.key_invalid' ? 'key_invalid' : 'unreachable';
            }
        }
        $this->config->patch(['connection' => $state]);

        return $this->json($this->config->connection());
    }

    #[Op('GET', '/system/billing/prices', 'listBillingPrices', 'billing.read')]
    public function listPrices(): JsonResponse
    {
        $this->operatorOnly();

        return $this->json(['items' => $this->prices->all()]);
    }

    #[Op('PUT', '/system/billing/prices/{planId}', 'setBillingPriceMapping', 'billing.manage')]
    public function setPrices(string $planId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->singleOwner->forbidWhenOn('billing.prices');
        $plan = $this->em->find(ServicePlan::class, $planId) ?? throw ProblemException::notFound('serviceplan.not_found');
        $entries = Body::from($request)->all()['prices'] ?? throw ProblemException::invalid('prices', 'required');
        is_array($entries) && count($entries) <= 2 || throw ProblemException::invalid('prices', 'at most 2 entries');
        $view = $this->prices->set($plan, array_values(array_filter($entries, 'is_array')));
        $this->audit->record($user->getEmail(), 'billing.prices.mapped', $planId, ['plan' => $plan->getName(), 'intervals' => array_column($view['prices'], 'interval')]);

        return $this->json($view);
    }

    #[Op('POST', '/system/billing/prices/sync', 'syncBillingPrices', 'billing.manage')]
    public function syncPrices(#[CurrentUser] User $user): JsonResponse
    {
        $this->singleOwner->forbidWhenOn('billing.prices');
        $this->config->requireEnabled();

        return $this->accepted($this->jobs->enqueue('billing.sync_prices', $user, 'billing', []));
    }

    #[Op('POST', '/system/billing/reconcile', 'reconcileBilling', 'billing.manage')]
    public function reconcile(#[CurrentUser] User $user): JsonResponse
    {
        $this->singleOwner->forbidWhenOn('billing.reconcile');
        $this->config->requireEnabled();

        return $this->accepted($this->jobs->enqueue('billing.reconcile', $user, 'billing', []));
    }

    #[Op('GET', '/system/billing/webhook-events', 'listBillingWebhookEvents', 'billing.read')]
    public function events(Request $request): JsonResponse
    {
        $this->operatorOnly();
        $status = $request->query->get('status');
        $qb = $this->em->createQueryBuilder()->select('e')->from(BillingEvent::class, 'e');
        if (is_string($status)) {
            in_array($status, ['processed', 'duplicate', 'ignored', 'failed', 'out_of_order'], true) || throw ProblemException::invalid('status', 'invalid');
            $qb->andWhere('e.status = :st')->setParameter('st', $status);
        }

        return $this->json(Page::from($request)->query($qb, 'e', ['e.id', 'e.type'], ['receivedAt' => 'e.receivedAt'], '-receivedAt', static fn (BillingEvent $e) => [
            'id' => $e->id, 'type' => $e->type, 'receivedAt' => $e->receivedAt->format('Y-m-d\TH:i:s\Z'), 'processedAt' => $e->processedAt?->format('Y-m-d\TH:i:s\Z'),
            'status' => $e->status === 'received' ? 'failed' : $e->status, 'error' => $e->errorCode === null ? null : ['code' => $e->errorCode],
        ]));
    }

    #[Op('GET', '/billing/overview', 'getBillingOverview', 'billing.read')]
    public function overview(): JsonResponse
    {
        $this->operatorOnly();
        $this->config->requireEnabled();
        $counts = ['trial' => 0, 'active' => 0, 'pastDue' => 0, 'unpaid' => 0, 'canceled' => 0, 'suspendedForNonpayment' => 0, 'graceEnding' => 0];
        $mrr = 0;
        $rows = [];
        $now = new \DateTimeImmutable();
        $notice = (int) $this->config->get('graceEndingNoticeDays');
        $currency = (string) $this->config->get('currency');
        foreach ($this->em->getRepository(BillingSubscription::class)->findAll() as $l) {
            $key = ['past_due' => 'pastDue'][$l->status] ?? $l->status;
            isset($counts[$key]) && ++$counts[$key];
            $l->suspendedForNonpayment && ++$counts['suspendedForNonpayment'];
            $l->graceEndsAt !== null && in_array($l->status, ['past_due', 'unpaid'], true) && !$l->suspendedForNonpayment && $l->graceEndsAt <= $now->modify('+'.$notice.' days') && ++$counts['graceEnding'];
            if (in_array($l->status, ['active', 'past_due'], true) && $l->amount !== null && ($l->currency ?? $currency) === $currency) {
                $mrr += $l->interval === 'year' ? intdiv($l->amount, 12) : $l->amount;
            }
            $subscription = $this->em->find(\App\Entity\Subscription::class, $l->subscriptionId);
            $rows[] = [
                'customerId' => $l->customerId, 'customerName' => $this->em->find(Customer::class, $l->customerId)?->getName() ?? $l->customerId, 'subscriptionId' => $l->subscriptionId,
                'subscriptionName' => $subscription?->getName() ?? $l->subscriptionId, 'planName' => $subscription?->getPlan()->getName(), 'status' => $l->status, 'interval' => $l->interval,
                'amount' => $l->amount, 'currency' => $l->currency, 'pastDueSince' => $l->pastDueSince?->format('Y-m-d\TH:i:s\Z'), 'graceEndsAt' => $l->graceEndsAt?->format('Y-m-d\TH:i:s\Z'),
                'suspendedForNonpayment' => $l->suspendedForNonpayment, 'lastVerifiedAt' => $l->lastVerifiedAt?->format('Y-m-d\TH:i:s\Z'),
            ];
        }
        usort($rows, static fn (array $a, array $b) => [$a['customerName'], $a['subscriptionName']] <=> [$b['customerName'], $b['subscriptionName']]);
        $mismatches = count($this->em->getRepository(Finding::class)->findBy(['source' => 'billing', 'status' => ['open', 'acknowledged']]));

        return $this->json([
            'currency' => $currency, 'mrr' => ['amount' => $mrr, 'asOf' => gmdate('Y-m-d\TH:i:s\Z')], 'counts' => $counts, 'openMismatches' => $mismatches,
            'connection' => $this->config->connection(), 'subscriptions' => $rows,
        ]);
    }

    #[Op('GET', '/customers/{customerId}/billing', 'getCustomerBilling', 'billing.read')]
    public function show(string $customerId): JsonResponse
    {
        $customer = $this->access->load(Customer::class, $customerId);
        $this->config->requireEnabled();

        return $this->json($this->service->view($customer, $this->access->permissions($customer, ['billing.'])));
    }

    #[Op('POST', '/customers/{customerId}/billing/refresh', 'refreshCustomerBilling', 'billing.read')]
    public function refresh(string $customerId): JsonResponse
    {
        $customer = $this->access->load(Customer::class, $customerId);
        $this->singleOwner->forbidWhenOn('billing.refresh');
        $this->config->requireEnabled();
        $limit = $this->refreshLimiter->create($customerId)->consume();
        $limit->isAccepted() || throw new ProblemException(429, 'rate_limit.exceeded', ['retryAfter' => max(1, $limit->getRetryAfter()->getTimestamp() - time())]);
        $this->service->refresh($customer);

        return $this->json($this->service->view($customer, $this->access->permissions($customer, ['billing.'])));
    }

    #[Op('POST', '/customers/{customerId}/billing/checkout', 'createCheckoutSession', 'billing.checkout')]
    public function checkout(string $customerId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $customer = $this->payer($customerId);
        $this->singleOwner->forbidWhenOn('billing.checkout');
        $b = Body::from($request);
        $subscriptionId = $b->has('subscriptionId') ? $b->optionalString('subscriptionId', 1, 26) : null;

        return $this->json($this->service->checkout($customer, $b->string('planId', 1, 26), $b->string('interval'), $subscriptionId, $b->optionalString('subscriptionName', 0, 60), $user->getEmail()));
    }

    #[Op('POST', '/customers/{customerId}/billing/portal', 'createBillingPortalSession', 'billing.checkout')]
    public function portal(string $customerId, #[CurrentUser] User $user): JsonResponse
    {
        $customer = $this->payer($customerId);
        $this->singleOwner->forbidWhenOn('billing.portal');

        return $this->json($this->service->portal($customer, $user->getEmail()));
    }

    #[Op('GET', '/customers/{customerId}/invoices', 'listCustomerInvoices', 'billing.read')]
    public function invoices(string $customerId, Request $request): JsonResponse
    {
        $customer = $this->access->load(Customer::class, $customerId);
        $this->config->requireEnabled();
        $page = Page::from($request);
        $sort = $page->sortField(['issuedAt'], '-issuedAt');
        $result = $this->service->invoices($customer);
        $items = $result['items'];
        if (is_string($status = $request->query->get('status'))) {
            $items = array_values(array_filter($items, static fn (array $i) => $i['status'] === $status));
        }
        if (is_string($sub = $request->query->get('subscriptionId'))) {
            $items = array_values(array_filter($items, static fn (array $i) => $i['subscriptionId'] === $sub));
        }
        usort($items, static fn (array $a, array $b) => str_starts_with($sort, '-') ? $b['issuedAt'] <=> $a['issuedAt'] : $a['issuedAt'] <=> $b['issuedAt']);

        return $this->json($page->slice($items, static fn (array $i) => (string) ($i['number'] ?? $i['id'])) + ['stale' => $result['stale']]);
    }

    /** Settings, prices, events and the overview are the operator's; owners and admins hold `billing.read` only for their customer. */
    private function operatorOnly(): void
    {
        $this->access->require(null, 'billing.manage');
    }

    /** Hosted pages are opened by the customer's owners and admins, never by an operator in their name (contracts/billing.md "Fähigkeiten") */
    private function payer(string $customerId): Customer
    {
        $customer = $this->access->load(Customer::class, $customerId);
        $this->access->grants()->customers[$customerId] ?? throw new ProblemException(403, 'auth.forbidden', ['capability' => 'billing.checkout']);

        return $customer;
    }
}
