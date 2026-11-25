<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\AuditEvent;
use App\Entity\BillingCustomer;
use App\Entity\BillingSubscription;
use App\Entity\Environment;
use App\Entity\ExtensionInstallation;
use App\Entity\StoreCharge;
use App\Entity\Subscription;
use App\Entity\User;
use App\Tests\ApiTestCase;
use App\Tests\Support\FakeAiHttp;

/** Price and entitlements of Store entries: free-for rules, payment without billing, and the Stripe items for paid installations. */
final class StorePricingTest extends ApiTestCase
{
    private const KEY = 'sk_test_abcdefghij1234567890';

    private FakeAiHttp $http;
    private User $operator;
    private User $owner;
    private Environment $environment;
    private Subscription $subscription;
    private string $extensions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->http = static::getContainer()->get(FakeAiHttp::class);
        $this->http->reset();
        $this->operator = $this->user('ops@example.test', true);
        $this->owner = $this->user('owner@example.test');
        $this->environment = $this->environment($this->customer('Demo', $this->owner), 'demo');
        $this->subscription = $this->environment->getSubscription();
        $this->extensions = "/projects/{$this->environment->projectId()}/extensions";
    }

    /** @return array<string, mixed> */
    private function paid(string $interval = 'monthly', array $freeFor = []): array
    {
        return ['type' => 'paid', 'price' => ['amount' => 1900, 'currency' => 'eur', 'interval' => $interval], 'freeFor' => $freeFor];
    }

    /** A published paid entry. */
    private function item(?array $pricing = null): void
    {
        $this->api('POST', '/system/store/items', $this->operator, [
            'slug' => 'paid-tool', 'name' => 'Paid Tool', 'category' => 'development', 'visibility' => ['mode' => 'all', 'planIds' => []],
            'permissions' => [], 'egress' => [], 'inputs' => [], 'scripts' => ['install' => "echo ok\n", 'update' => null, 'uninstall' => null, 'healthcheck' => null],
            'pricing' => $pricing ?? $this->paid(),
        ]);
        self::assertSame(201, $this->statusCode());
        $this->api('POST', '/system/store/items/local.paid-tool/publish', $this->operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
    }

    /** @return array<string, mixed> */
    private function install(bool $confirm = true): array
    {
        return $this->api('POST', $this->extensions, $this->owner, [
            'storeItemId' => 'local.paid-tool', 'acceptPermissions' => [], 'acceptEgress' => [], 'environmentId' => $this->environment->getId(), 'inputs' => new \stdClass(), 'confirm' => $confirm,
        ]);
    }

    private function enableBilling(): void
    {
        $this->api('PUT', '/system/billing', $this->operator, ['enabled' => true, 'provider' => 'stripe', 'mode' => 'test', 'currency' => 'eur', 'secretKey' => self::KEY, 'webhookSecret' => 'whsec_testsecret0123456789']);
        self::assertSame(200, $this->statusCode());
        $link = new BillingSubscription($this->subscription->getId(), $this->subscription->customerId(), 'sub_test1');
        $link->status = 'active';
        $this->em->persist(new BillingCustomer($this->subscription->customerId(), 'cus_test1'));
        $this->em->persist($link);
        $this->em->flush();
    }

    public function testPricingIsValidatedStoredWithoutNewVersionAndShownToCustomers(): void
    {
        $this->item();
        $detail = $this->api('GET', '/system/store/items/local.paid-tool', $this->operator);
        self::assertSame('paid', $detail['pricing']['type']);
        self::assertSame(1900, $detail['pricing']['price']['amount']);

        $this->api('PATCH', '/system/store/items/local.paid-tool', $this->operator, ['pricing' => ['type' => 'paid', 'price' => ['amount' => 0, 'currency' => 'eur', 'interval' => 'once']]]);
        $this->assertProblem(422, 'validation.failed');
        $this->api('PATCH', '/system/store/items/local.paid-tool', $this->operator, ['pricing' => $this->paid('weekly')]);
        $this->assertProblem(422, 'validation.failed');
        $this->api('PATCH', '/system/store/items/local.paid-tool', $this->operator, ['pricing' => $this->paid('monthly', ['planIds' => ['nope']])]);
        $this->assertProblem(422, 'validation.failed');

        $planId = $this->subscription->getPlan()->getId();
        $updated = $this->api('PATCH', '/system/store/items/local.paid-tool', $this->operator, ['pricing' => $this->paid('yearly', ['planIds' => [$planId]])]);
        self::assertSame(200, $this->statusCode());
        self::assertFalse($updated['versionCreated']);
        self::assertSame('1.0.0', $updated['headVersion']);
        self::assertSame([$planId], $updated['pricing']['freeFor']['planIds']);

        $shown = $this->api('GET', '/store/local.paid-tool', $this->owner);
        self::assertSame(['type' => 'paid', 'amount' => 1900, 'currency' => 'eur', 'interval' => 'yearly', 'free' => true, 'freeReason' => 'plan'], $shown['pricing']);
        self::assertArrayNotHasKey('freeFor', $shown['pricing']);

        $this->api('PATCH', '/system/store/items/local.paid-tool', $this->operator, ['pricing' => $this->paid()]);
        self::assertFalse($this->api('GET', '/store/local.paid-tool', $this->owner)['pricing']['free']);
        $this->api('PATCH', '/system/store/items/local.paid-tool', $this->operator, ['pricing' => ['type' => 'free']]);
        self::assertSame(['type' => 'free', 'free' => true], array_intersect_key($this->api('GET', '/store/local.paid-tool', $this->owner)['pricing'], ['type' => 1, 'free' => 1]));
    }

    public function testPaidInstallWithoutBillingIsRefusedUnlessEntitledOrOperator(): void
    {
        $this->item();
        $this->install();
        $this->assertProblem(409, 'store.payment_required');
        self::assertSame(0, $this->em->getRepository(ExtensionInstallation::class)->count([]));

        $planId = $this->subscription->getPlan()->getId();
        foreach ([
            ['planIds' => [$planId]], ['customerIds' => [$this->subscription->customerId()]], ['subscriptionIds' => [$this->subscription->getId()]], ['everyone' => true],
        ] as $i => $freeFor) {
            $this->api('PATCH', '/system/store/items/local.paid-tool', $this->operator, ['pricing' => $this->paid('monthly', $freeFor)]);
            $job = $this->install();
            self::assertSame(202, $this->statusCode(), json_encode($freeFor).json_encode($job));
            $this->em->clear();
            $installation = $this->em->getRepository(ExtensionInstallation::class)->findOneBy([]);
            $this->api('DELETE', "{$this->extensions}/{$installation->getId()}", $this->owner, ['confirm' => true]);
            $this->api('POST', "{$this->extensions}/{$installation->getId()}/purge", $this->owner, ['confirm' => true]);
            self::assertSame(0, $this->em->getRepository(ExtensionInstallation::class)->count([]), 'case '.$i);
        }
        self::assertSame([], $this->http->requests, 'nothing was charged');
        self::assertSame(0, $this->em->getRepository(StoreCharge::class)->count([]));

        // another plan's subscription of the same customer is not covered by a subscription entitlement
        $this->api('PATCH', '/system/store/items/local.paid-tool', $this->operator, ['pricing' => $this->paid('monthly', ['subscriptionIds' => ['01JZZZZZZZZZZZZZZZZZZZZZZZ']])]);
        $this->assertProblem(422, 'validation.failed');
    }

    public function testRecurringItemBecomesAStripeSubscriptionItemAndIsReleasedOnRemoval(): void
    {
        $this->item();
        $this->enableBilling();

        $plan = $this->install(false);
        self::assertSame(200, $this->statusCode());
        $steps = array_column($plan['steps'], 'key');
        self::assertContains('plan.store_charge_monthly', $steps);
        $price = $plan['steps'][array_search('plan.store_charge_monthly', $steps, true)]['params'];
        self::assertSame(['name' => 'Paid Tool', 'price' => '19,00 EUR'], (array) $price);
        self::assertSame([], $this->http->requests, 'the plan has no side effects');

        $this->http->json(['id' => 'prod_store1']);
        $this->http->json(['id' => 'price_store12345']);
        $this->http->json(['id' => 'si_store1']);
        $this->install();
        self::assertSame(202, $this->statusCode());
        self::assertSame(['/v1/products', '/v1/prices', '/v1/subscription_items'], array_map(static fn (array $r) => parse_url($r['url'], PHP_URL_PATH), $this->http->requests));
        $items = $this->http->requests[2]['options']['body'];
        self::assertStringContainsString('subscription=sub_test1', (string) $items);
        self::assertStringContainsString('price=price_store12345', (string) $items);
        self::assertStringContainsString('recurring%5Binterval%5D=month', (string) $this->http->requests[1]['options']['body']);

        $view = $this->api('GET', "/customers/{$this->subscription->customerId()}/billing", $this->owner);
        self::assertSame('local.paid-tool', $view['storeItems'][0]['itemId']);
        self::assertSame(1900, $view['storeItems'][0]['amount']);

        self::assertNotNull($this->em->getRepository(AuditEvent::class)->findOneBy(['action' => 'store.item.charged']));

        $this->em->clear();
        $installation = $this->em->getRepository(ExtensionInstallation::class)->findOneBy([]);
        $this->http->json(['id' => 'si_store1', 'deleted' => true]);
        $this->api('DELETE', "{$this->extensions}/{$installation->getId()}", $this->owner, ['confirm' => true]);
        $last = $this->http->requests[count($this->http->requests) - 1];
        self::assertSame('DELETE', $last['method']);
        self::assertSame('/v1/subscription_items/si_store1', parse_url($last['url'], PHP_URL_PATH));
        self::assertSame('released', $this->em->getRepository(StoreCharge::class)->findOneBy([])->status);
        self::assertSame([], $this->api('GET', "/customers/{$this->subscription->customerId()}/billing", $this->owner)['storeItems']);
    }

    public function testOneTimeItemBecomesAnInvoiceItemAndOperatorsPayNothing(): void
    {
        $this->item($this->paid('once'));
        $this->enableBilling();
        $this->http->json(['id' => 'ii_store1']);
        $this->install();
        self::assertSame(202, $this->statusCode());
        self::assertCount(1, $this->http->requests);
        self::assertStringEndsWith('/v1/invoiceitems', $this->http->requests[0]['url']);
        $body = (string) $this->http->requests[0]['options']['body'];
        self::assertStringContainsString('customer=cus_test1', $body);
        self::assertStringContainsString('amount=1900', $body);

        // a subscription without a card or billed subscription is refused, an operator installs for free
        $this->http->reset();
        $this->api('POST', $this->extensions, $this->operator, [
            'storeItemId' => 'local.paid-tool', 'acceptPermissions' => [], 'acceptEgress' => [], 'environmentId' => $this->environment->getId(), 'inputs' => new \stdClass(), 'confirm' => true,
        ]);
        self::assertSame([], $this->http->requests);
    }

    public function testAFailedPaidTemplateInstallReleasesTheCharge(): void
    {
        $this->api('POST', '/system/store/items', $this->operator, [
            'slug' => 'paid-cms', 'name' => 'Paid CMS', 'kind' => 'template', 'category' => 'cms', 'visibility' => ['mode' => 'all', 'planIds' => []],
            'permissions' => [], 'egress' => [], 'inputs' => [], 'scripts' => ['install' => "echo boom\nexit 1\n", 'update' => null, 'uninstall' => null, 'healthcheck' => null],
            'pricing' => $this->paid(),
        ]);
        self::assertSame(201, $this->statusCode());
        $this->api('POST', '/system/store/items/local.paid-cms/publish', $this->operator, ['confirm' => true]);
        $this->enableBilling();
        $path = "/environments/{$this->environment->getId()}/services";
        $body = ['name' => 'cms', 'kind' => 'catalog', 'catalog' => ['catalogId' => 'local.paid-cms', 'inputs' => new \stdClass()]];

        $plan = $this->api('POST', $path, $this->owner, $body);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame('plan.store_charge_monthly', $plan['steps'][0]['key']);
        self::assertSame([], $this->http->requests);

        $this->http->json(['id' => 'prod_cms1']);
        $this->http->json(['id' => 'price_cms123456']);
        $this->http->json(['id' => 'si_cms1']);
        $this->http->json(['id' => 'si_cms1', 'deleted' => true]);
        $job = $this->api('POST', $path, $this->owner, $body + ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame('failed', $job['status']);

        $last = $this->http->requests[count($this->http->requests) - 1];
        self::assertSame(['DELETE', '/v1/subscription_items/si_cms1'], [$last['method'], parse_url($last['url'], PHP_URL_PATH)]);
        self::assertSame('released', $this->em->getRepository(StoreCharge::class)->findOneBy([])->status);
        self::assertNotNull($this->em->getRepository(AuditEvent::class)->findOneBy(['action' => 'store.item.charge_released']));
        self::assertSame([], $this->api('GET', "/customers/{$this->subscription->customerId()}/billing", $this->owner)['storeItems']);
    }
}
