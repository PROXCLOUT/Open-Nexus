<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\AuditEvent;
use App\Entity\BillingCustomer;
use App\Entity\Customer;
use App\Entity\User;
use App\Security\Role;
use App\Tests\ApiTestCase;
use App\Tests\Support\FakeAiHttp;

/** Billing address and VAT ID of a customer: validation, who may edit, audit, and the sync to the provider (Stripe is never called, answers are queued). */
final class CustomerProfileTest extends ApiTestCase
{
    private const KEY = 'sk_test_abcdefghij1234567890';
    private const ADDRESS = ['addressLine1' => 'Musterstraße 1', 'postalCode' => '1010', 'city' => 'Wien', 'country' => 'AT', 'vatId' => 'ATU12345678'];

    private User $operator;
    private User $owner;
    private Customer $customer;
    private FakeAiHttp $http;

    protected function setUp(): void
    {
        parent::setUp();
        $this->http = static::getContainer()->get(FakeAiHttp::class);
        $this->http->reset();
        $this->operator = $this->user('operator@example.test', operator: true);
        $this->owner = $this->user('owner@example.test');
        $this->customer = $this->customer('Acme GmbH', $this->owner);
    }

    private function path(): string
    {
        return '/customers/'.$this->customer->getId();
    }

    public function testSavesNormalizesAndReturnsTheProfileAndClearsWithNull(): void
    {
        $saved = $this->api('PATCH', $this->path(), $this->operator, ['companyName' => 'Acme Handels GmbH', 'billingEmail' => 'Rechnung@Example.test', 'region' => 'Wien', 'addressLine2' => 'Hof', 'country' => 'at', 'vatId' => 'atu 1234.5678'] + self::ADDRESS);
        self::assertSame(200, $this->statusCode(), json_encode($saved));
        self::assertSame(['Acme Handels GmbH', 'rechnung@example.test', 'AT', 'ATU12345678', 'Musterstraße 1', 'Wien'], [$saved['companyName'], $saved['billingEmail'], $saved['country'], $saved['vatId'], $saved['addressLine1'], $saved['region']]);
        self::assertSame('ATU12345678', $this->api('GET', $this->path(), $this->owner)['vatId']);

        $cleared = $this->api('PATCH', $this->path(), $this->owner, ['vatId' => null, 'addressLine2' => '', 'region' => null]);
        self::assertSame([null, null, null, 'Wien'], [$cleared['vatId'], $cleared['addressLine2'], $cleared['region'], $cleared['city']]);
        $plain = $this->api('PATCH', $this->path(), $this->owner, ['name' => 'Acme AG']);
        self::assertSame(['Acme AG', 'Wien'], [$plain['name'], $plain['city']], 'untouched fields stay');
    }

    public function testCreateAcceptsTheProfileAndAllFieldsAreOptional(): void
    {
        $bare = $this->api('POST', '/customers', $this->operator, ['name' => 'Ohne Adresse', 'kind' => 'person', 'contactEmail' => 'a@example.test']);
        self::assertSame(201, $this->statusCode());
        self::assertSame([null, null, null], [$bare['vatId'], $bare['country'], $bare['addressLine1']]);
        $full = $this->api('POST', '/customers', $this->operator, ['name' => 'Mit Adresse', 'kind' => 'company', 'contactEmail' => 'b@example.test', 'vatId' => 'DE123456789', 'country' => 'DE', 'city' => 'Berlin']);
        self::assertSame(201, $this->statusCode());
        self::assertSame(['DE123456789', 'DE'], [$full['vatId'], $full['country']]);
        $this->api('POST', '/customers', $this->operator, ['name' => 'Falsch', 'kind' => 'company', 'contactEmail' => 'c@example.test', 'vatId' => 'DE1', 'country' => 'DE']);
        $this->assertProblem(422, 'customer.vat_invalid');
        self::assertCount(0, $this->em->getRepository(Customer::class)->findBy(['name' => 'Falsch']));
    }

    public function testValidationCodes(): void
    {
        $this->api('PATCH', $this->path(), $this->operator, ['country' => 'XX']);
        $this->assertProblem(422, 'validation.failed');
        $this->api('PATCH', $this->path(), $this->operator, ['country' => 'AT', 'vatId' => 'DE123456789']);
        $this->assertProblem(422, 'customer.vat_country_mismatch');
        self::assertSame(['DE', 'AT'], [$this->lastProblem()['params']['vatPrefix'] ?? null, $this->lastProblem()['params']['expected'] ?? null]);
        $this->api('PATCH', $this->path(), $this->operator, ['country' => 'GR', 'vatId' => 'EL123456789']);
        self::assertSame(200, $this->statusCode(), 'Greece uses EL');
        $this->api('PATCH', $this->path(), $this->operator, ['country' => 'AT']);
        $this->assertProblem(422, 'customer.vat_country_mismatch'); // changing only the country re-checks the stored VAT ID
        $this->api('PATCH', $this->path(), $this->operator, ['billingEmail' => 'kein-mail']);
        $this->assertProblem(422, 'validation.failed');
        $this->api('PATCH', $this->path(), $this->operator, ['postalCode' => str_repeat('1', 21)]);
        $this->assertProblem(422, 'validation.failed');
        $this->api('PATCH', $this->path(), $this->operator, ['kind' => 'person', 'companyName' => 'Nope']);
        $this->assertProblem(422, 'validation.failed');
        self::assertSame('EL123456789', $this->api('GET', $this->path(), $this->operator)['vatId'], 'a rejected request changes nothing');
    }

    public function testACompanyNameIsDroppedWhenTheCustomerBecomesAPerson(): void
    {
        $this->api('PATCH', $this->path(), $this->operator, ['companyName' => 'Acme Handels GmbH']);
        $person = $this->api('PATCH', $this->path(), $this->operator, ['kind' => 'person']);
        self::assertNull($person['companyName']);
    }

    public function testAuthorization(): void
    {
        $stranger = $this->user('stranger@example.test');
        $this->customer('Fremd AG', $stranger);
        $this->api('PATCH', $this->path(), $stranger, self::ADDRESS);
        self::assertSame(404, $this->statusCode(), 'a foreign customer does not exist for you');

        $developer = $this->user('dev@example.test');
        $this->member($developer, $this->subscription($this->customer, 'shop'), Role::Developer);
        $this->api('PATCH', $this->path(), $developer, self::ADDRESS);
        self::assertContains($this->statusCode(), [403, 404]);
        self::assertNull($this->em->find(Customer::class, $this->customer->getId())->profile()['vatId']);

        $self = $this->api('PATCH', $this->path(), $this->owner, self::ADDRESS); // self-service: the owner maintains the address
        self::assertSame([200, 'ATU12345678'], [$this->statusCode(), $self['vatId']]);
        self::assertContains('customer.update', $self['permissions']);
    }

    public function testTheChangeIsAuditedWithFieldNamesOnly(): void
    {
        $this->api('PATCH', $this->path(), $this->owner, self::ADDRESS);
        $found = null;
        foreach ($this->em->getRepository(AuditEvent::class)->findAll() as $event) {
            if (($event->toArray()['action'] ?? '') === 'customer.updated') {
                $found = $event;
            }
        }
        self::assertNotNull($found);
        $json = $found->getBody();
        self::assertStringContainsString('vatId', $json);
        self::assertStringNotContainsString('ATU12345678', $json);
        $this->api('PATCH', $this->path(), $this->owner, ['city' => 'Wien']); // nothing changed: no second event
        self::assertCount(1, array_filter($this->em->getRepository(AuditEvent::class)->findAll(), static fn (AuditEvent $e) => ($e->toArray()['action'] ?? '') === 'customer.updated'));
    }

    public function testSingleOwnerModeAndNoConnectorMeanNoProviderCall(): void
    {
        $this->api('PATCH', $this->path(), $this->operator, self::ADDRESS);
        self::assertSame(200, $this->statusCode());
        self::assertSame([], $this->http->requests);
    }

    // ───────── provider sync ─────────

    private function enableBilling(): void
    {
        $this->api('PUT', '/system/billing', $this->operator, ['enabled' => true, 'provider' => 'stripe', 'mode' => 'test', 'currency' => 'eur', 'secretKey' => self::KEY, 'webhookSecret' => 'whsec_testsecret0123456789']);
        self::assertSame(200, $this->statusCode());
        $this->em->persist(new BillingCustomer($this->customer->getId(), 'cus_test1'));
        $this->em->flush();
        $this->http->reset();
    }

    private function form(int $request): array
    {
        $body = $this->http->requests[$request]['options']['body'] ?? [];
        if (is_string($body)) {
            parse_str($body, $body);
        }

        return $body;
    }

    public function testAddressAndTaxIdGoToTheProviderCustomer(): void
    {
        $this->enableBilling();
        $this->http->json(['id' => 'cus_test1']); // update customer
        $this->http->json(['data' => []]);         // tax ids: none yet
        $this->http->json(['id' => 'txi_1']);      // add
        $this->api('PATCH', $this->path(), $this->owner, ['companyName' => 'Acme Handels GmbH'] + self::ADDRESS);
        self::assertSame(200, $this->statusCode());

        $urls = array_map(static fn (array $r) => $r['method'].' '.$r['url'], $this->http->requests);
        self::assertSame(['POST https://api.stripe.com/v1/customers/cus_test1', 'GET https://api.stripe.com/v1/customers/cus_test1/tax_ids?limit=100', 'POST https://api.stripe.com/v1/customers/cus_test1/tax_ids'], $urls);
        $update = $this->form(0);
        self::assertSame(['Acme Handels GmbH', 'AT', 'Wien', 'Musterstraße 1'], [$update['name'], $update['address']['country'], $update['address']['city'], $update['address']['line1']]);
        self::assertSame(['type' => 'eu_vat', 'value' => 'ATU12345678'], $this->form(2));
        $status = $this->api('GET', $this->path().'/billing', $this->owner);
        self::assertSame(['ok', null], [$status['profileSync']['state'], $status['profileSync']['errorCode']]);
    }

    public function testAChangedTaxIdReplacesTheOldOneAndARemovedOneDeletesIt(): void
    {
        $this->enableBilling();
        $this->http->json(['id' => 'cus_test1']);
        $this->http->json(['data' => [['id' => 'txi_old', 'type' => 'eu_vat', 'value' => 'DE123456789'], ['id' => 'txi_other', 'type' => 'ch_vat', 'value' => 'CHE-1']]]);
        $this->http->json(['id' => 'txi_old', 'deleted' => true]);
        $this->http->json(['id' => 'txi_new']);
        $this->api('PATCH', $this->path(), $this->owner, self::ADDRESS);
        $calls = array_map(static fn (array $r) => $r['method'].' '.substr($r['url'], 22), $this->http->requests);
        self::assertSame(['POST /v1/customers/cus_test1', 'GET /v1/customers/cus_test1/tax_ids?limit=100', 'DELETE /v1/customers/cus_test1/tax_ids/txi_old', 'POST /v1/customers/cus_test1/tax_ids'], $calls, 'other tax id types are left alone');

        $this->http->reset();
        $this->http->json(['id' => 'cus_test1']);
        $this->http->json(['data' => [['id' => 'txi_new', 'type' => 'eu_vat', 'value' => 'ATU12345678']]]);
        $this->http->json(['id' => 'txi_new', 'deleted' => true]);
        $this->api('PATCH', $this->path(), $this->owner, ['vatId' => null]);
        self::assertSame('DELETE', end($this->http->requests)['method']);
    }

    public function testAProviderFailureNeverBlocksTheSaveButShowsInTheBillingStatus(): void
    {
        $this->enableBilling();
        $this->http->status(503);
        $saved = $this->api('PATCH', $this->path(), $this->owner, self::ADDRESS);
        self::assertSame([200, 'ATU12345678'], [$this->statusCode(), $saved['vatId']]);
        $status = $this->api('GET', $this->path().'/billing', $this->owner);
        self::assertSame(['failed', 'billing.provider_unreachable'], [$status['profileSync']['state'], $status['profileSync']['errorCode']]);

        $this->http->json(['id' => 'cus_test1']);
        $this->http->json(['data' => []]);
        $this->http->json(['id' => 'txi_1']);
        $this->api('PATCH', $this->path(), $this->owner, ['city' => 'Graz']); // saving again retries
        self::assertSame('ok', $this->api('GET', $this->path().'/billing', $this->owner)['profileSync']['state']);
    }

    public function testNonEuTaxIdStaysInThePanel(): void
    {
        $this->enableBilling();
        $this->api('PATCH', $this->path(), $this->owner, ['country' => 'CH', 'vatId' => 'CHE-123.456.789 MWST']);
        $post = array_filter($this->http->requests, static fn (array $r) => $r['method'] === 'POST' && str_ends_with($r['url'], '/tax_ids'));
        self::assertSame([], $post, 'free text is not sent as a tax id');
    }
}
