<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Billing\StripeSignature;
use App\Entity\AuditEvent;
use App\Entity\BillingEvent;
use App\Entity\BillingSubscription;
use App\Entity\Customer;
use App\Entity\Event;
use App\Entity\Finding;
use App\Entity\ServicePlan;
use App\Entity\Subscription;
use App\Entity\User;
use App\Tests\ApiTestCase;
use App\Tests\Support\FakeAiHttp;

/** The Stripe connector (Q16): settings, price mapping, hosted checkout, verified webhooks, dunning. Stripe is never called: `FakeAiHttp` answers in order. */
final class BillingTest extends ApiTestCase
{
    private const WHSEC = 'whsec_testsecret0123456789';
    private const KEY = 'sk_test_abcdefghij1234567890';

    private FakeAiHttp $http;
    private User $operator;
    private User $owner;
    private Customer $customer;
    private ServicePlan $plan;
    private int $eventCounter = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->http = static::getContainer()->get(FakeAiHttp::class);
        $this->http->reset();
        $this->operator = $this->user('operator@example.test', operator: true);
        $this->owner = $this->user('owner@example.test');
        $this->customer = $this->customer('Acme GmbH', $this->owner);
        $this->plan = $this->plan('Starter');
    }

    // ───────── helpers ─────────

    private function enable(array $extra = []): array
    {
        $settings = $this->api('PUT', '/system/billing', $this->operator, $extra + ['enabled' => true, 'provider' => 'stripe', 'mode' => 'test', 'currency' => 'eur', 'secretKey' => self::KEY, 'webhookSecret' => self::WHSEC]);
        self::assertSame(200, $this->statusCode(), json_encode($settings));

        return $settings;
    }

    /** @return array<string, mixed> */
    private function price(string $id = 'price_starter1', array $extra = []): array
    {
        return $extra + ['id' => $id, 'active' => true, 'currency' => 'eur', 'unit_amount' => 1900, 'recurring' => ['interval' => 'month', 'interval_count' => 1], 'product' => 'prod_starter1'];
    }

    private function mapPrice(string $id = 'price_starter1'): void
    {
        $this->http->json($this->price($id));
        $this->api('PUT', '/system/billing/prices/'.$this->plan->getId(), $this->operator, ['prices' => [['interval' => 'month', 'providerPriceId' => $id]]]);
        self::assertSame(200, $this->statusCode());
    }

    /** @return array<string, mixed> */
    private function providerSubscription(string $status = 'active', string $price = 'price_starter1', string $id = 'sub_test1'): array
    {
        return ['id' => $id, 'status' => $status, 'cancel_at_period_end' => false, 'current_period_end' => time() + 30 * 86400, 'trial_end' => null,
            'items' => ['data' => [['id' => 'si_1', 'price' => ['id' => $price, 'unit_amount' => 1900, 'currency' => 'eur', 'recurring' => ['interval' => 'month']]]]]];
    }

    /** A billed, active subscription of the customer: enabled connector, mapped price, completed checkout. */
    private function billedSubscription(): Subscription
    {
        $this->enable();
        $this->mapPrice();
        $this->http->json(['id' => 'cus_test1']);
        $this->http->json(['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1']);
        $this->api('POST', "/customers/{$this->customer->getId()}/billing/checkout", $this->owner, ['planId' => $this->plan->getId(), 'interval' => 'month', 'subscriptionName' => 'Shop']);
        self::assertSame(200, $this->statusCode());
        $this->http->json(['id' => 'cs_test_1', 'status' => 'complete', 'payment_status' => 'paid', 'customer' => 'cus_test1', 'subscription' => 'sub_test1']);
        $this->http->json($this->providerSubscription());
        $this->webhook($this->event('checkout.session.completed', ['id' => 'cs_test_1']));
        self::assertSame(200, $this->statusCode());

        return $this->em->getRepository(Subscription::class)->findOneBy(['name' => 'Shop']);
    }

    /** @param array<string, mixed> $object @return array<string, mixed> */
    private function event(string $type, array $object, ?string $id = null, ?int $created = null): array
    {
        return ['id' => $id ?? 'evt_'.++$this->eventCounter, 'type' => $type, 'created' => $created ?? time(), 'data' => ['object' => $object]];
    }

    /** @param array<string, mixed> $event @return array<string, mixed> */
    private function webhook(array $event, ?string $secret = self::WHSEC, ?int $timestamp = null, ?string $raw = null): array
    {
        $raw ??= json_encode($event);
        $t = $timestamp ?? time();
        $signature = 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$raw, (string) $secret);
        $this->client->request('POST', '/api/v1/billing/webhooks/stripe', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => $signature], content: $raw);

        return json_decode($this->client->getResponse()->getContent() ?: '[]', true);
    }

    private function link(): BillingSubscription
    {
        $this->em->clear();

        return $this->em->getRepository(BillingSubscription::class)->findOneBy(['providerSubscriptionId' => 'sub_test1']);
    }

    private function events(string $key): int
    {
        return count($this->em->getRepository(Event::class)->findBy(['key' => $key]));
    }

    // ───────── settings ─────────

    public function testSettingsAreWriteOnlyModeCheckedAndAudited(): void
    {
        $settings = $this->enable();
        self::assertTrue($settings['secretKeySet']);
        self::assertTrue($settings['webhookSecretSet']);
        self::assertSame('sk_test_…7890', $settings['secretKeyHint']);
        self::assertStringNotContainsString(self::KEY, json_encode($settings));
        self::assertStringNotContainsString(self::WHSEC, json_encode($settings));
        self::assertStringEndsWith('/api/v1/billing/webhooks/stripe', $settings['webhookUrl']);
        self::assertSame($settings['secretKeyHint'], $this->api('GET', '/system/billing', $this->operator)['secretKeyHint']);

        $this->api('PUT', '/system/billing', $this->operator, ['enabled' => true, 'provider' => 'stripe', 'mode' => 'live', 'currency' => 'eur']);
        $this->assertProblem(422, 'billing.mode_mismatch');
        $this->api('PUT', '/system/billing', $this->operator, ['enabled' => true, 'provider' => 'stripe', 'mode' => 'test', 'currency' => 'eur', 'secretKey' => 'not-a-key']);
        $this->assertProblem(422, 'billing.key_invalid');
        $this->api('PUT', '/system/billing', $this->operator, ['enabled' => true, 'provider' => 'stripe', 'mode' => 'test', 'currency' => 'EUR']);
        $this->assertProblem(422, 'validation.failed');
        $this->api('PUT', '/system/billing', $this->operator, ['enabled' => true, 'provider' => 'stripe', 'mode' => 'test', 'currency' => 'eur', 'graceDays' => 5, 'reminderDays' => [0, 7]]);
        $this->assertProblem(422, 'validation.failed');

        foreach ($this->em->getRepository(AuditEvent::class)->findAll() as $event) {
            self::assertStringNotContainsString(self::KEY, json_encode($event, JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '');
        }
    }

    public function testOnlyOperatorsSeeAndChangeSettings(): void
    {
        $this->enable();
        foreach ([['GET', '/system/billing'], ['GET', '/system/billing/prices'], ['GET', '/billing/overview'], ['GET', '/system/billing/webhook-events']] as [$method, $path]) {
            $this->api($method, $path, $this->owner);
            self::assertSame(403, $this->statusCode(), $path);
        }
        $this->api('PUT', '/system/billing', $this->owner, ['enabled' => false, 'provider' => 'stripe', 'mode' => 'test', 'currency' => 'eur']);
        self::assertSame(403, $this->statusCode());
        $this->api('POST', '/system/billing/reconcile', $this->owner);
        self::assertSame(403, $this->statusCode());
    }

    public function testConnectionTestReadsTheAccountFromTheFixedHost(): void
    {
        $this->enable();
        $this->http->json(['id' => 'acct_1', 'settings' => ['dashboard' => ['display_name' => 'Hosting AG']]]);
        $connection = $this->api('POST', '/system/billing/test-connection', $this->operator);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['ok', 'Hosting AG'], [$connection['state'], $connection['accountName']]);
        self::assertSame('https://api.stripe.com/v1/account', $this->http->requests[0]['url']);
        self::assertContains('Authorization: Bearer '.self::KEY, $this->http->requests[0]['options']['normalized_headers']['authorization'] ?? []);

        $this->http->status(401);
        self::assertSame('key_invalid', $this->api('POST', '/system/billing/test-connection', $this->operator)['state']);
        $this->http->status(503);
        self::assertSame('unreachable', $this->api('POST', '/system/billing/test-connection', $this->operator)['state']);
    }

    // ───────── prices ─────────

    public function testPricesAreLinkedCheckedAndCreatedAtTheProvider(): void
    {
        $this->enable();
        $this->http->json($this->price('price_usd123', ['currency' => 'usd']));
        $this->api('PUT', '/system/billing/prices/'.$this->plan->getId(), $this->operator, ['prices' => [['interval' => 'month', 'providerPriceId' => 'price_usd123']]]);
        $this->assertProblem(422, 'billing.price_currency_mismatch');
        $this->http->status(404);
        $this->api('PUT', '/system/billing/prices/'.$this->plan->getId(), $this->operator, ['prices' => [['interval' => 'month', 'providerPriceId' => 'price_gone123']]]);
        $this->assertProblem(422, 'billing.price_not_found');

        $this->mapPrice();
        $mapping = $this->api('GET', '/system/billing/prices', $this->operator)['items'][0];
        self::assertSame(['ok', 1900, 'eur'], [$mapping['prices'][0]['status'], $mapping['prices'][0]['amount'], $mapping['prices'][0]['currency']]);

        // no price id, an amount: product and price are created, then read back
        $this->http->reset();
        $this->http->json(['id' => 'prod_new1']);
        $this->http->json(['id' => 'price_new_year']);
        $this->http->json($this->price('price_new_year', ['unit_amount' => 19000, 'recurring' => ['interval' => 'year', 'interval_count' => 1]]));
        $this->api('PUT', '/system/billing/prices/'.$this->plan->getId(), $this->operator, ['prices' => [['interval' => 'year', 'amount' => 19000]]]);
        self::assertSame(200, $this->statusCode());
        self::assertSame('https://api.stripe.com/v1/products', $this->http->requests[0]['url']);
        self::assertSame('https://api.stripe.com/v1/prices', $this->http->requests[1]['url']);
        self::assertStringContainsString('unit_amount=19000', (string) $this->http->requests[1]['options']['body']);
        self::assertSame(['year'], array_column($this->api('GET', '/system/billing/prices', $this->operator)['items'][0]['prices'], 'interval'));
    }

    public function testPriceSyncRunsAsAJobAndMarksArchivedPrices(): void
    {
        $this->enable();
        $this->mapPrice();
        $this->http->json($this->price('price_starter1', ['active' => false]));
        $this->api('POST', '/system/billing/prices/sync', $this->operator);
        self::assertSame(202, $this->statusCode());
        self::assertSame('archived', $this->api('GET', '/system/billing/prices', $this->operator)['items'][0]['prices'][0]['status']);
    }

    // ───────── signature ─────────

    public function testSignatureCases(): void
    {
        $body = '{"id":"evt_1"}';
        $now = 1_800_000_000;
        $sign = static fn (int $t, string $secret) => 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$body, $secret);
        $fails = function (string $header, array $secrets, int $at, string $code) use ($body): void {
            try {
                StripeSignature::verify($body, $header, $secrets, $at);
                self::fail('expected '.$code);
            } catch (\App\Api\ProblemException $e) {
                self::assertSame($code, $e->errorCode);
            }
        };

        StripeSignature::verify($body, $sign($now, self::WHSEC), [self::WHSEC], $now);
        StripeSignature::verify($body, $sign($now - 299, self::WHSEC), [self::WHSEC], $now); // inside the tolerance
        StripeSignature::verify($body, $sign($now, 'whsec_old_secret_12345'), [self::WHSEC, 'whsec_old_secret_12345'], $now); // rotation: both verify
        $fails($sign($now, 'whsec_wrong_secret_1234'), [self::WHSEC], $now, 'billing.webhook_signature_invalid');
        $fails($sign($now - 301, self::WHSEC), [self::WHSEC], $now, 'billing.webhook_timestamp_stale'); // replay of an old, validly signed body
        $fails($sign($now + 301, self::WHSEC), [self::WHSEC], $now, 'billing.webhook_timestamp_stale');
        $fails('', [self::WHSEC], $now, 'billing.webhook_signature_invalid');
        $fails('t='.$now.',v1=zz', [self::WHSEC], $now, 'billing.webhook_signature_invalid');
        $fails($sign($now, self::WHSEC), [], $now, 'billing.webhook_signature_invalid');
        $fails(str_replace('v1=', 'v0=', $sign($now, self::WHSEC)), [self::WHSEC], $now, 'billing.webhook_signature_invalid');
        $fails('t='.($now + 5).',v1='.hash_hmac('sha256', $now.'.'.$body, self::WHSEC), [self::WHSEC], $now, 'billing.webhook_signature_invalid'); // timestamp not the signed one
    }

    public function testWebhookRejectsBadSignaturesAndNeedsTheConnector(): void
    {
        $event = $this->event('invoice.paid', ['id' => 'in_1']);
        $this->webhook($event);
        $this->assertProblem(404, 'billing.not_enabled');

        $this->enable();
        $this->webhook($event, 'whsec_wrong_secret_1234');
        $this->assertProblem(401, 'billing.webhook_signature_invalid');
        $this->webhook($event, self::WHSEC, time() - 400);
        $this->assertProblem(401, 'billing.webhook_timestamp_stale');
        $raw = json_encode($event);
        $this->client->request('POST', '/api/v1/billing/webhooks/stripe', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => 't='.time().',v1='.hash_hmac('sha256', time().'.'.$raw, self::WHSEC)], content: $raw.' ');
        self::assertSame(401, $this->statusCode()); // the signature covers the raw body byte for byte
        $this->client->request('POST', '/api/v1/billing/webhooks/stripe', content: $raw);
        self::assertSame(401, $this->statusCode());
        $this->webhook(['id' => 'evt_big', 'type' => 'x', 'pad' => str_repeat('a', 300 * 1024)]);
        $this->assertProblem(413, 'billing.webhook_payload_too_large');
    }

    public function testRepeatedBadSignaturesAreLimitedPerAddress(): void
    {
        $this->enable();
        $event = $this->event('invoice.paid', ['id' => 'in_1']);
        for ($i = 0; $i < 20; ++$i) {
            $this->webhook($event, 'whsec_wrong_secret_1234');
            self::assertSame(401, $this->statusCode());
        }
        $this->webhook($event, 'whsec_wrong_secret_1234');
        self::assertSame(429, $this->statusCode());
    }

    public function testUnknownEventsAreAcknowledgedAndEventsAreDeduplicated(): void
    {
        $this->enable();
        $event = $this->event('charge.refunded', ['id' => 'ch_1'], 'evt_dup');
        self::assertSame(['received' => true, 'status' => 'ignored'], $this->webhook($event));
        self::assertSame('duplicate', $this->webhook($event)['status']);
        self::assertCount(1, $this->em->getRepository(BillingEvent::class)->findAll());

        $list = $this->api('GET', '/system/billing/webhook-events', $this->operator);
        self::assertSame([['evt_dup', 'charge.refunded', 'ignored']], array_map(static fn ($e) => [$e['id'], $e['type'], $e['status']], $list['items']));
        self::assertArrayNotHasKey('payload', $list['items'][0]);
    }

    // ───────── checkout and subscription ─────────

    public function testCheckoutNeedsAnOwnerAndAMappedPriceAndNeverBelievesTheRedirect(): void
    {
        self::assertSame('HOST', $this->enable(['invoicePrefix' => 'HOST'])['invoicePrefix']);
        $path = "/customers/{$this->customer->getId()}/billing/checkout";
        $body = ['planId' => $this->plan->getId(), 'interval' => 'month', 'subscriptionName' => 'Shop'];
        $this->api('POST', $path, $this->owner, $body);
        $this->assertProblem(422, 'billing.plan_not_purchasable');
        $this->mapPrice();

        $this->api('POST', $path, $this->operator, $body);
        self::assertSame(403, $this->statusCode()); // operators open no payment pages in a customer's name
        $other = $this->user('other@example.test');
        $this->customer('Other AG', $other);
        $this->api('POST', $path, $other, $body);
        self::assertSame(404, $this->statusCode());

        $this->http->json(['id' => 'cus_test1']);
        $this->http->json(['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1']);
        $session = $this->api('POST', $path, $this->owner, $body);
        self::assertSame(200, $this->statusCode(), json_encode($session));
        self::assertSame(['checkout', 'https://checkout.stripe.com/c/pay/cs_test_1'], [$session['kind'], $session['url']]);
        self::assertStringContainsString('invoice_prefix=HOST'.strtoupper(substr($this->customer->getId(), -4)), (string) $this->http->requests[1]['options']['body']);
        $params = (string) $this->http->requests[2]['options']['body'];
        self::assertStringContainsString('mode=subscription', $params);
        self::assertStringContainsString('price_starter1', rawurldecode($params));
        self::assertStringNotContainsString('session_id', $params);
        self::assertStringNotContainsString('success', rawurldecode(explode('success_url=', $params)[1] ?? ''));

        $this->api('POST', $path, $this->owner, $body);
        $this->assertProblem(409, 'billing.checkout_in_progress');

        // the return page and its URL prove nothing: no subscription exists until the verified webhook / reconciliation
        self::assertNull($this->em->getRepository(Subscription::class)->findOneBy(['name' => 'Shop']));
        $billing = $this->api('GET', "/customers/{$this->customer->getId()}/billing?success=1&session_id=cs_test_1", $this->owner);
        self::assertSame('open', $billing['pendingCheckout']['status']);
        self::assertSame([], $billing['subscriptions']);
    }

    public function testVerifiedWebhookCreatesTheBilledSubscriptionOnlyWhenSessionPlanAndPriceMatch(): void
    {
        $subscription = $this->billedSubscription();
        self::assertTrue($subscription->isActive());
        $link = $this->link();
        self::assertSame(['active', 'webhook', 'month', 1900], [$link->status, $link->lastVerifiedBy, $link->interval, $link->amount]);

        $billing = $this->api('GET', "/customers/{$this->customer->getId()}/billing", $this->owner);
        self::assertTrue($billing['providerLinked']);
        self::assertSame(['Shop', 'Starter', 'active', 'webhook'], [$billing['subscriptions'][0]['subscriptionName'], $billing['subscriptions'][0]['planName'], $billing['subscriptions'][0]['status'], $billing['subscriptions'][0]['lastVerifiedBy']]);
        self::assertSame('completed', $billing['pendingCheckout']['status']);
        self::assertContains('billing.read', $billing['permissions']);
    }

    public function testCheckoutWithAWrongPriceCreatesNothing(): void
    {
        $this->enable();
        $this->mapPrice();
        $this->http->json(['id' => 'cus_test1']);
        $this->http->json(['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1']);
        $this->api('POST', "/customers/{$this->customer->getId()}/billing/checkout", $this->owner, ['planId' => $this->plan->getId(), 'interval' => 'month', 'subscriptionName' => 'Shop']);
        $this->http->json(['id' => 'cs_test_1', 'status' => 'complete', 'payment_status' => 'paid', 'customer' => 'cus_test1', 'subscription' => 'sub_test1']);
        $this->http->json($this->providerSubscription('active', 'price_cheaper'));
        $this->webhook($this->event('checkout.session.completed', ['id' => 'cs_test_1']));

        self::assertNull($this->em->getRepository(Subscription::class)->findOneBy(['name' => 'Shop']));
        self::assertSame('failed', $this->em->getRepository(BillingEvent::class)->findAll()[0]->status);
        self::assertGreaterThan(0, $this->events('billing.reconciliation_mismatch'));
    }

    public function testRefreshCompletesAnOpenCheckoutWhenTheWebhookIsMissing(): void
    {
        $this->enable();
        $this->mapPrice();
        $this->http->json(['id' => 'cus_test1']);
        $this->http->json(['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1']);
        $this->api('POST', "/customers/{$this->customer->getId()}/billing/checkout", $this->owner, ['planId' => $this->plan->getId(), 'interval' => 'month', 'subscriptionName' => 'Shop']);
        $this->http->json(['id' => 'cs_test_1', 'status' => 'complete', 'payment_status' => 'paid', 'customer' => 'cus_test1', 'subscription' => 'sub_test1']);
        $this->http->json($this->providerSubscription());
        $this->http->json(['id' => 'cus_test1', 'invoice_settings' => ['default_payment_method' => ['card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030, 'number' => '4242424242424242']]]]);

        $billing = $this->api('POST', "/customers/{$this->customer->getId()}/billing/refresh", $this->owner);
        self::assertSame(200, $this->statusCode(), json_encode($billing));
        self::assertSame(['active', 'reconciliation'], [$billing['subscriptions'][0]['status'], $billing['subscriptions'][0]['lastVerifiedBy']]);
        self::assertSame(['type' => 'card', 'brand' => 'visa', 'last4' => '4242', 'expMonth' => 12, 'expYear' => 2030], $billing['paymentMethod']); // no more than the summary
    }

    public function testPortalAndInvoicesComeFromTheProviderWithAStaleFallback(): void
    {
        $this->billedSubscription();
        $base = "/customers/{$this->customer->getId()}";

        $this->http->json(['id' => 'bps_1', 'url' => 'https://billing.stripe.com/p/session/bps_1']);
        $portal = $this->api('POST', "{$base}/billing/portal", $this->owner);
        self::assertSame(['portal', 'https://billing.stripe.com/p/session/bps_1'], [$portal['kind'], $portal['url']]);
        $this->http->json(['id' => 'bps_2', 'url' => 'https://evil.example/phish']);
        $this->api('POST', "{$base}/billing/portal", $this->owner);
        self::assertSame(502, $this->statusCode()); // only hosted pages of the provider are handed out

        $this->http->json(['data' => [
            ['id' => 'in_1', 'number' => 'ON-0001', 'status' => 'paid', 'subscription' => 'sub_test1', 'subtotal' => 1597, 'total' => 1900, 'total_excluding_tax' => 1597, 'amount_due' => 0, 'currency' => 'eur', 'created' => time() - 86400, 'hosted_invoice_url' => 'https://invoice.stripe.com/i/in_1', 'invoice_pdf' => 'https://pay.stripe.com/invoice/in_1/pdf', 'status_transitions' => ['paid_at' => time() - 86000]],
            ['id' => 'in_2', 'number' => 'ON-0002', 'status' => 'open', 'subscription' => 'sub_test1', 'subtotal' => 1597, 'total' => 1900, 'amount_due' => 1900, 'currency' => 'eur', 'created' => time(), 'invoice_pdf' => 'javascript:alert(1)'],
        ]]);
        $list = $this->api('GET', "{$base}/invoices?sort=-issuedAt", $this->owner);
        self::assertSame(['in_2', 'in_1'], array_column($list['items'], 'id'));
        self::assertSame([303, 1900, 'https://pay.stripe.com/invoice/in_1/pdf', null], [$list['items'][1]['tax'], $list['items'][1]['total'], $list['items'][1]['pdfUrl'], $list['items'][0]['pdfUrl']]);
        self::assertFalse($list['stale']);
        self::assertSame(1, $this->api('GET', "{$base}/invoices?status=paid", $this->owner)['total']); // served from the cache: no provider call queued

        // the cache is at most 5 minutes old; when the provider fails later, the last copy is shown as stale
        $item = static::getContainer()->get('cache.app')->getItem('billing_invoices_'.$this->customer->getId());
        $copy = $item->get();
        $copy['at'] = time() - 600;
        static::getContainer()->get('cache.app')->save($item->set($copy));
        $this->http->status(503);
        $stale = $this->api('GET', "{$base}/invoices", $this->owner);
        self::assertTrue($stale['stale']);
        self::assertCount(2, $stale['items']);
    }

    public function testCustomerEndpointsAnswer409WithoutConnectorAndRespectScope(): void
    {
        $base = "/customers/{$this->customer->getId()}";
        $this->api('GET', "{$base}/billing", $this->owner);
        $this->assertProblem(409, 'billing.not_enabled');
        $this->enable();
        $this->api('GET', "{$base}/billing", $this->owner);
        self::assertSame(200, $this->statusCode());
        $this->api('GET', "{$base}/billing", $this->operator);
        self::assertSame(200, $this->statusCode());
        $stranger = $this->user('stranger@example.test');
        $this->customer('Fremd AG', $stranger);
        foreach (['GET' => 'billing', 'POST' => 'billing/refresh'] as $method => $suffix) {
            $this->api($method, "{$base}/{$suffix}", $stranger);
            self::assertSame(404, $this->statusCode());
        }
        $this->api('GET', "{$base}/invoices", $stranger);
        self::assertSame(404, $this->statusCode());
        $this->api('POST', "{$base}/billing/portal", $this->owner);
        $this->assertProblem(409, 'billing.portal_unavailable');
    }

    public function testRefreshIsLimitedPerCustomer(): void
    {
        $this->enable();
        for ($i = 0; $i < 6; ++$i) {
            $this->api('POST', "/customers/{$this->customer->getId()}/billing/refresh", $this->owner);
            self::assertSame(200, $this->statusCode());
        }
        $this->api('POST', "/customers/{$this->customer->getId()}/billing/refresh", $this->owner);
        self::assertSame(429, $this->statusCode());
    }

    // ───────── events and dunning ─────────

    public function testOlderEventsNeverOverwriteNewerState(): void
    {
        $this->billedSubscription();
        $this->http->json($this->providerSubscription('past_due'));
        $this->webhook($this->event('customer.subscription.updated', ['id' => 'sub_test1'], 'evt_new', time() + 100));
        self::assertSame('past_due', $this->link()->status);

        $this->http->json($this->providerSubscription('active'));
        self::assertSame('ignored', $this->webhook($this->event('customer.subscription.updated', ['id' => 'sub_test1'], 'evt_old', time() - 100))['status']);
        self::assertSame('past_due', $this->link()->status);
        self::assertSame('out_of_order', $this->em->find(BillingEvent::class, 'evt_old')->status);
    }

    public function testFailedPaymentStartsTheGraceClockAndPaymentEndsIt(): void
    {
        $this->billedSubscription();
        $this->http->json($this->providerSubscription('past_due'));
        $this->webhook($this->event('invoice.payment_failed', ['id' => 'in_9', 'subscription' => 'sub_test1', 'amount_due' => 1900, 'currency' => 'eur', 'attempt_count' => 1]));
        $link = $this->link();
        self::assertSame('past_due', $link->status);
        self::assertNotNull($link->graceEndsAt);
        self::assertEqualsWithDelta(14 * 86400, $link->graceEndsAt->getTimestamp() - $link->pastDueSince->getTimestamp(), 5);
        self::assertSame([1, 1], [$this->events('billing.payment_failed'), $this->events('billing.past_due')]);

        $this->http->json($this->providerSubscription('active'));
        $this->webhook($this->event('invoice.paid', ['id' => 'in_9', 'subscription' => 'sub_test1', 'amount_paid' => 1900, 'currency' => 'eur']));
        $link = $this->link();
        self::assertSame(['active', null], [$link->status, $link->graceEndsAt]);
        self::assertSame(1, $this->events('billing.payment_succeeded'));
    }

    public function testDunningSendsRemindersThenChecksTheProviderBeforeSuspendingAndPaymentResumes(): void
    {
        $subscription = $this->billedSubscription();
        $this->http->json($this->providerSubscription('past_due'));
        $this->webhook($this->event('invoice.payment_failed', ['id' => 'in_9', 'subscription' => 'sub_test1', 'amount_due' => 1900, 'currency' => 'eur']));
        $dunning = static::getContainer()->get(\App\Billing\BillingDunning::class);

        // day 8: reminders of day 3 and 7 are due; grace (14 days) has not ended; nothing is asked at the provider
        $link = $this->link();
        $link->pastDueSince = new \DateTimeImmutable('-8 days');
        $link->graceEndsAt = new \DateTimeImmutable('+6 days');
        $this->em->flush();
        self::assertSame(2, $dunning->run()['reminders']);
        self::assertSame(0, $dunning->run()['reminders']); // each reminder once

        // notice shortly before the end
        $link = $this->link();
        $link->graceEndsAt = new \DateTimeImmutable('+2 days');
        $this->em->flush();
        self::assertSame(1, $dunning->run()['notices']);
        self::assertSame(1, $this->events('billing.grace_ending'));

        // grace over, but the provider says the customer paid: no consequence
        $link = $this->link();
        $link->graceEndsAt = new \DateTimeImmutable('-1 hour');
        $this->em->flush();
        $this->http->json($this->providerSubscription('active'));
        $stats = $dunning->run();
        self::assertSame([0, 1], [$stats['suspended'], $stats['recovered']]);
        self::assertSame('active', $this->link()->status);
        self::assertTrue($this->em->find(Subscription::class, $subscription->getId())->isActive());

        // again past due, grace over, provider confirms: suspended by billing, never deleted
        $this->http->json($this->providerSubscription('past_due'));
        $this->webhook($this->event('invoice.payment_failed', ['id' => 'in_10', 'subscription' => 'sub_test1', 'amount_due' => 1900, 'currency' => 'eur'], null, time() + 50));
        $link = $this->link();
        $link->graceEndsAt = new \DateTimeImmutable('-1 hour');
        $this->em->flush();
        $this->http->json($this->providerSubscription('past_due'));
        self::assertSame(1, $dunning->run()['suspended']);
        $this->em->clear();
        $fresh = $this->em->find(Subscription::class, $subscription->getId());
        self::assertSame(['suspended', 'billing'], [$fresh->getStatus(), $fresh->getSuspendedBy()]);
        self::assertSame(1, $this->events('billing.suspended_for_nonpayment'));
        self::assertSame(0, $dunning->run()['suspended']); // once

        // payment: verified webhook resumes, because the suspension is the billing one
        $this->http->json($this->providerSubscription('active'));
        $this->webhook($this->event('invoice.paid', ['id' => 'in_10', 'subscription' => 'sub_test1', 'amount_paid' => 1900, 'currency' => 'eur'], null, time() + 100));
        $this->em->clear();
        self::assertTrue($this->em->find(Subscription::class, $subscription->getId())->isActive());
        self::assertSame(1, $this->events('billing.resumed'));
    }

    public function testPaymentNeverLiftsAnOperatorSuspension(): void
    {
        $subscription = $this->billedSubscription();
        $this->api('POST', "/subscriptions/{$subscription->getId()}/suspend", $this->operator, ['confirm' => true]);
        $this->em->clear();
        self::assertSame('operator', $this->em->find(Subscription::class, $subscription->getId())->getSuspendedBy());

        $this->http->json($this->providerSubscription('active'));
        $this->webhook($this->event('invoice.paid', ['id' => 'in_11', 'subscription' => 'sub_test1', 'amount_paid' => 1900, 'currency' => 'eur']));
        $this->em->clear();
        self::assertTrue($this->em->find(Subscription::class, $subscription->getId())->isSuspended());
        self::assertSame(0, $this->events('billing.resumed'));
    }

    public function testDunningFreezesWhileTheProviderIsUnreachableOrTheConnectorIsOff(): void
    {
        $subscription = $this->billedSubscription();
        $this->http->json($this->providerSubscription('past_due'));
        $this->webhook($this->event('invoice.payment_failed', ['id' => 'in_9', 'subscription' => 'sub_test1', 'amount_due' => 1900, 'currency' => 'eur']));
        $link = $this->link();
        $link->graceEndsAt = new \DateTimeImmutable('-1 day');
        $this->em->flush();
        $dunning = static::getContainer()->get(\App\Billing\BillingDunning::class);

        $this->http->status(503); // cannot ask: no consequence
        self::assertSame(0, $dunning->run()['suspended']);
        self::assertTrue($this->em->find(Subscription::class, $subscription->getId())->isActive());

        $this->api('PUT', '/system/billing', $this->operator, ['enabled' => false, 'provider' => 'stripe', 'mode' => 'test', 'currency' => 'eur']);
        self::assertSame(200, $this->statusCode());
        self::assertSame(0, $dunning->run()['suspended']);
        self::assertTrue($this->em->find(Subscription::class, $subscription->getId())->isActive());
    }

    public function testCancellationSuspendsAndDeletingTheSubscriptionCancelsAtPeriodEnd(): void
    {
        $subscription = $this->billedSubscription();
        $this->http->json($this->providerSubscription('canceled'));
        $this->webhook($this->event('customer.subscription.deleted', ['id' => 'sub_test1']));
        $this->em->clear();
        self::assertSame(['suspended', 'billing'], [$this->em->find(Subscription::class, $subscription->getId())->getStatus(), $this->em->find(Subscription::class, $subscription->getId())->getSuspendedBy()]);
        self::assertSame(1, $this->events('billing.subscription_canceled'));
    }

    public function testDeletingABilledSubscriptionCancelsItAtTheEndOfThePeriod(): void
    {
        $subscription = $this->billedSubscription();
        $before = count($this->http->requests);
        $this->http->json(['id' => 'sub_test1', 'cancel_at_period_end' => true]);
        $this->api('DELETE', "/subscriptions/{$subscription->getId()}", $this->owner, ['confirm' => true]);
        self::assertContains($this->statusCode(), [200, 202]);
        $request = $this->http->requests[$before];
        self::assertSame(['POST', 'https://api.stripe.com/v1/subscriptions/sub_test1'], [$request['method'], $request['url']]);
        self::assertStringContainsString('cancel_at_period_end=true', (string) $request['options']['body']);
        self::assertTrue($this->link()->cancelAtPeriodEnd);
    }

    public function testReconcileCorrectsMissedEventsAndReportsAMergedMismatchWithoutSuspending(): void
    {
        $subscription = $this->billedSubscription();
        $this->http->json($this->providerSubscription('unpaid'));
        $this->http->json($this->price()); // price sync at the end of the run
        $this->api('POST', '/system/billing/reconcile', $this->operator);
        self::assertSame(202, $this->statusCode());
        self::assertSame('unpaid', $this->link()->status);
        self::assertSame('reconciliation', $this->link()->lastVerifiedBy);
        $findings = $this->em->getRepository(Finding::class)->findBy(['source' => 'billing']);
        self::assertCount(1, $findings);
        self::assertNull($findings[0]->getRuleId());
        self::assertTrue($this->em->find(Subscription::class, $subscription->getId())->isActive()); // a difference alone never suspends
        self::assertNotNull($this->api('GET', '/system/billing', $this->operator)['connection']['lastReconciledAt']);

        $overview = $this->api('GET', '/billing/overview', $this->operator);
        self::assertSame(['eur', 1, 1], [$overview['currency'], $overview['counts']['unpaid'], $overview['openMismatches']]);
        self::assertSame(['Acme GmbH', 'Shop', 'unpaid'], [$overview['subscriptions'][0]['customerName'], $overview['subscriptions'][0]['subscriptionName'], $overview['subscriptions'][0]['status']]);
    }

    public function testAProviderPlanChangeMovesTheLimitsOnlyAfterAVerifiedWebhook(): void
    {
        $subscription = $this->billedSubscription();
        $big = $this->plan('Business', limits: ['maxServices' => 9]);
        $this->http->json($this->price('price_business1'));
        $this->api('PUT', '/system/billing/prices/'.$big->getId(), $this->operator, ['prices' => [['interval' => 'month', 'providerPriceId' => 'price_business1']]]);
        $this->http->json($this->providerSubscription('active', 'price_business1'));
        $this->webhook($this->event('customer.subscription.updated', ['id' => 'sub_test1']));
        $this->em->clear();
        self::assertSame($big->getId(), $this->em->find(Subscription::class, $subscription->getId())->getPlan()->getId());
    }

    public function testMeTellsWhetherBillingIsActive(): void
    {
        self::assertFalse($this->api('GET', '/me', $this->owner)['billingEnabled']);
        $this->enable();
        self::assertTrue($this->api('GET', '/me', $this->owner)['billingEnabled']);
    }
}
