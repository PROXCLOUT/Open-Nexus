<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Customer;
use App\Entity\User;
use App\Tests\ApiTestCase;

/** Single-owner mode ("Einzelbetrieb"): toggle with re-authentication, refusal while customers exist, direct project creation, 409 for hidden areas, restore. */
final class SingleOwnerTest extends ApiTestCase
{
    private User $operator;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operator = $this->user('op@example.test', operator: true);
        $this->owner = $this->user('owner@example.test');
    }

    private function toggle(bool $on): array
    {
        $version = $this->api('GET', '/system/settings/general', $this->operator)['version'];

        return $this->api('PATCH', '/system/settings/general', $this->operator, ['version' => $version, 'changes' => ['singleOwnerMode' => $on]]);
    }

    public function testTheModeIsOffByDefaultAndTurnsOnWithAnInternalOwner(): void
    {
        $status = $this->api('GET', '/system/single-owner-mode', $this->operator);
        self::assertSame([false, null, null, []], [$status['enabled'], $status['ownerCustomerId'], $status['subscriptionId'], $status['blockers']]);
        self::assertFalse($this->api('GET', '/me', $this->operator)['singleOwnerMode']);

        $saved = $this->toggle(true);
        self::assertSame([200, true], [$this->statusCode(), $saved['singleOwnerMode']]);
        $status = $this->api('GET', '/system/single-owner-mode', $this->operator);
        self::assertTrue($status['enabled']);
        self::assertNotNull($status['ownerCustomerId']);
        self::assertTrue($this->api('GET', '/me', $this->operator)['singleOwnerMode']);

        $customer = $this->api('GET', '/customers/'.$status['ownerCustomerId'], $this->operator);
        $subscription = $this->api('GET', '/subscriptions/'.$status['subscriptionId'], $this->operator);
        self::assertSame(['Eigene Projekte', 'active'], [$customer['name'], $subscription['status']]);

        // idempotent: switching off and on again reuses the same internal customer and subscription
        $this->toggle(false);
        $this->toggle(true);
        $again = $this->api('GET', '/system/single-owner-mode', $this->operator);
        self::assertSame([$status['ownerCustomerId'], $status['subscriptionId']], [$again['ownerCustomerId'], $again['subscriptionId']]);
        self::assertSame(1, $this->em->getRepository(Customer::class)->count([]));
    }

    public function testTheChangeNeedsReauthenticationAndAnOperator(): void
    {
        $this->autoReauth = false;
        $this->toggle(true);
        self::assertSame(403, $this->statusCode());
        self::assertFalse($this->api('GET', '/system/single-owner-mode', $this->operator)['enabled']);

        $this->autoReauth = true;
        $this->api('PATCH', '/system/settings/general', $this->owner, ['version' => 0, 'changes' => ['singleOwnerMode' => true]]);
        self::assertSame(403, $this->statusCode());
        $this->api('GET', '/system/single-owner-mode', $this->owner);
        self::assertSame(403, $this->statusCode());
    }

    public function testTurningItOnIsRefusedWhileOtherCustomersHaveActiveSubscriptions(): void
    {
        $customer = $this->customer('Bäckerei Müller', $this->owner);
        $this->subscription($customer, 'Shop');

        $status = $this->api('GET', '/system/single-owner-mode', $this->operator);
        self::assertSame([['customerId' => $customer->getId(), 'name' => 'Bäckerei Müller', 'subscriptions' => 1]], $status['blockers']);

        $this->toggle(true);
        $this->assertProblem(409, 'system.single_owner_blocked');
        self::assertSame(['count' => 1, 'customers' => 'Bäckerei Müller (1)'], $this->lastProblem()['params']);
        self::assertFalse($this->api('GET', '/system/settings/general', $this->operator)['singleOwnerMode']);
        self::assertSame(1, $this->em->getRepository(Customer::class)->count([]), 'nothing was created');
    }

    public function testProjectsAreCreatedDirectlyWithoutASubscription(): void
    {
        $this->api('POST', '/projects', $this->operator, ['name' => 'Mein Shop']);
        $this->assertProblem(409, 'system.single_owner_mode_off');

        $this->toggle(true);
        $job = $this->api('POST', '/projects', $this->operator, ['name' => 'Mein Shop']);
        self::assertSame([202, 'project', 'succeeded'], [$this->statusCode(), $job['resource']['type'], $job['status']], json_encode($job));
        $project = $this->api('GET', '/projects/'.$job['resource']['id'], $this->operator);
        $status = $this->api('GET', '/system/single-owner-mode', $this->operator);
        self::assertSame([$status['subscriptionId'], 'active', 'mein-shop'], [$project['subscriptionId'], $project['status'], $project['slug']]);

        $this->api('POST', '/projects', $this->owner, ['name' => 'Fremd']);
        self::assertContains($this->statusCode(), [403, 404], 'no access to the owner subscription without a grant');
    }

    public function testCreatingCustomersSubscriptionsPlansAndBillingActionsAnswer409ButReadsStayOpen(): void
    {
        $customer = $this->customer('Demo', $this->owner);
        $plan = $this->plan('Basis');
        $this->toggle(true);
        // the internal customer is the only active one, "Demo" has no subscription: nothing blocked above

        $this->api('POST', '/customers', $this->operator, ['name' => 'Neu', 'kind' => 'company', 'contactEmail' => 'neu@example.test']);
        $this->assertProblem(409, 'system.single_owner_mode');
        $this->api('POST', '/subscriptions', $this->operator, ['customerId' => $customer->getId(), 'planId' => $plan->getId(), 'name' => 'X1']);
        $this->assertProblem(409, 'system.single_owner_mode');
        $this->api('POST', '/plans', $this->operator, ['name' => 'Neu', 'limits' => []]);
        $this->assertProblem(409, 'system.single_owner_mode');
        $this->api('POST', '/system/billing/reconcile', $this->operator, []);
        $this->assertProblem(409, 'system.single_owner_mode');
        $this->api('POST', "/customers/{$customer->getId()}/billing/portal", $this->owner, []);
        $this->assertProblem(409, 'system.single_owner_mode');

        foreach (['/customers', '/subscriptions', '/plans', '/system/billing', '/system/billing/prices'] as $read) {
            $this->api('GET', $read, $this->operator);
            self::assertSame(200, $this->statusCode(), $read);
        }
    }

    public function testTurningItOffRestoresEverythingAndTheInternalCustomerStaysVisible(): void
    {
        $this->toggle(true);
        $owner = $this->api('GET', '/system/single-owner-mode', $this->operator)['ownerCustomerId'];
        $this->toggle(false);
        self::assertFalse($this->api('GET', '/me', $this->operator)['singleOwnerMode']);

        $created = $this->api('POST', '/customers', $this->operator, ['name' => 'Neu', 'kind' => 'company', 'contactEmail' => 'neu@example.test']);
        self::assertSame(201, $this->statusCode(), json_encode($created));
        $names = array_column($this->items('/customers', $this->operator), 'name', 'id');
        self::assertSame('Eigene Projekte', $names[$owner]);

        // the internal customer is a normal customer now; an active subscription of another customer blocks the mode again
        $this->subscription($this->em->find(Customer::class, $created['id']), 'Fremd');
        $this->toggle(true);
        $this->assertProblem(409, 'system.single_owner_blocked');
    }
}
