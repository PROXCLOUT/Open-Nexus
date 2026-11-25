<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Audit\Audit;
use App\Entity\Customer;
use App\Entity\Environment;
use App\Entity\User;
use App\Security\Role;
use App\Support\SupportAccessService;
use App\Tests\ApiTestCase;

/** Support grants: only with the customer's time-limited approval, every use visible to the customer, expiry and revocation at once, isolation between customers. */
final class SupportAccessTest extends ApiTestCase
{
    private User $owner;
    private User $operator;
    private Customer $customer;
    private Environment $environment;
    private string $serviceId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('owner@example.test');
        $this->operator = $this->user('op@example.test', operator: true, operatorRole: 'support');
        $this->customer = $this->customer('Support GmbH', $this->owner);
        $this->environment = $this->environment($this->customer, 'shop');
        $job = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $this->serviceId = $job['resource']['id'];
    }

    private function subscriptionId(): string
    {
        return (string) $this->environment->subscriptionId();
    }

    private function grant(array $override = []): array
    {
        return $this->api('POST', "/subscriptions/{$this->subscriptionId()}/support-access", $this->owner, $override + ['scope' => ['type' => 'subscription'], 'reason' => 'Fehlersuche im Shop', 'durationMinutes' => 60, 'contentTypes' => ['logs']]);
    }

    public function testAnOperatorNeedsAGrantForCustomerContentButMembersDoNot(): void
    {
        $this->api('GET', "/services/{$this->serviceId}/logs", $this->owner);
        self::assertSame(200, $this->statusCode(), 'members see their own content');
        $this->api('GET', "/services/{$this->serviceId}/logs", $this->operator);
        $this->assertProblem(403, 'support.access_required');
        $this->api('GET', "/services/{$this->serviceId}/env", $this->operator);
        $this->assertProblem(403, 'support.access_required');
        $denied = $this->items('/system/audit?action=support_access.denied', $this->operator);
        self::assertSame('denied', $denied[0]['result']);
        // an operator who is also a member of the customer sees what a member sees
        $both = $this->user('both@example.test', operator: true);
        $this->member($both, $this->environment->getProject()->getSubscription(), Role::Developer);
        $this->api('GET', "/services/{$this->serviceId}/logs", $both);
        self::assertSame(200, $this->statusCode());
    }

    public function testGrantUseIsVisibleToTheCustomerAndLimitedToScopeAndContentType(): void
    {
        $this->autoReauth = false;
        $this->grant();
        $this->assertProblem(403, 'auth.reauth_required');
        $this->autoReauth = true;
        $grant = $this->grant();
        self::assertSame(201, $this->statusCode(), json_encode($grant));
        self::assertSame(['active', 'customer', ['logs']], [$grant['status'], $grant['grantedBy']['type'], $grant['contentTypes']]);
        self::assertLessThanOrEqual(3600 + 5, strtotime($grant['expiresAt']) - time());

        $this->api('GET', "/services/{$this->serviceId}/logs", $this->operator);
        self::assertSame(200, $this->statusCode());
        $this->api('GET', "/services/{$this->serviceId}/env", $this->operator);
        $this->assertProblem(403, 'support.access_required'); // logs only
        $listed = $this->items("/subscriptions/{$this->subscriptionId()}/support-access", $this->owner);
        self::assertSame([1, 'active'], [$listed[0]['useCount'], $listed[0]['status']]);
        self::assertNotNull($listed[0]['lastUsedAt']);
        $used = $this->items("/subscriptions/{$this->subscriptionId()}/audit?action=support_access.used", $this->owner);
        self::assertSame($grant['id'], $used[0]['metadata']['grant_id'], 'the customer sees every use in their own audit');
        self::assertSame('support', $used[0]['actor']['type']);
        $keys = array_column($this->items('/notifications', $this->owner), 'key');
        self::assertContains('support_access.used', $keys);
        self::assertContains('support_access.granted', $keys);

        // other scopes do not match
        $this->api('DELETE', "/subscriptions/{$this->subscriptionId()}/support-access/{$grant['id']}", $this->owner);
        self::assertSame(204, $this->statusCode());
        $project = $this->grant(['scope' => ['type' => 'project', 'id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ']]);
        $this->assertProblem(422, 'validation.failed');
        $scoped = $this->grant(['scope' => ['type' => 'environment', 'id' => $this->environment->getId()]]);
        self::assertSame(201, $this->statusCode(), json_encode($scoped));
        $this->api('GET', "/services/{$this->serviceId}/logs", $this->operator);
        self::assertSame(200, $this->statusCode());
    }

    public function testRevokeAndExpiryEndTheAccessAtOnce(): void
    {
        $grant = $this->grant();
        $this->api('GET', "/services/{$this->serviceId}/logs", $this->operator);
        self::assertSame(200, $this->statusCode());
        $this->api('DELETE', "/subscriptions/{$this->subscriptionId()}/support-access/{$grant['id']}", $this->owner);
        self::assertSame(204, $this->statusCode());
        $this->api('GET', "/services/{$this->serviceId}/logs", $this->operator);
        $this->assertProblem(403, 'support.access_required');
        self::assertContains('support_access.revoked', array_column($this->items('/notifications', $this->owner), 'key'));
        $this->api('DELETE', "/subscriptions/{$this->subscriptionId()}/support-access/{$grant['id']}", $this->owner);
        $this->assertProblem(409, 'support_access.not_active');

        // expiry: the clock decides, no sweeper needed for the refusal; the sweeper makes it visible
        $second = $this->grant(['durationMinutes' => 15]);
        $this->em->getConnection()->executeStatement('UPDATE support_access SET expires_at = ? WHERE id = ?', [(new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s'), $second['id']]);
        $this->api('GET', "/services/{$this->serviceId}/logs", $this->operator);
        $this->assertProblem(403, 'support.access_required');
        self::assertSame('expired', $this->items("/subscriptions/{$this->subscriptionId()}/support-access?status=expired", $this->owner)[0]['status']);
        self::assertSame(0, static::getContainer()->get(SupportAccessService::class)->expireDue(), 'listing already lapsed it');
        self::assertNotEmpty($this->items('/system/audit?action=support_access.expired', $this->operator));
        self::assertContains('support_access.expired', array_column($this->items('/notifications', $this->owner), 'key'));
    }

    public function testDurationReasonAndGranteeAreValidated(): void
    {
        $this->grant(['durationMinutes' => 1441]);
        $this->assertProblem(422, 'validation.failed');
        $this->grant(['durationMinutes' => 14]);
        $this->assertProblem(422, 'validation.failed');
        $this->grant(['reason' => 'x']);
        $this->assertProblem(422, 'validation.failed');
        $this->grant(['contentTypes' => ['everything']]);
        $this->assertProblem(422, 'validation.failed');
        $this->grant(['granteeUserId' => $this->owner->getId()]);
        $this->assertProblem(422, 'validation.failed'); // only an operator can be a grantee

        $other = $this->user('op2@example.test', operator: true, operatorRole: 'support');
        $this->grant(['granteeUserId' => $other->getId()]);
        self::assertSame(201, $this->statusCode());
        $this->api('GET', "/services/{$this->serviceId}/logs", $this->operator);
        $this->assertProblem(403, 'support.access_required'); // the grant names another person
        $this->api('GET', "/services/{$this->serviceId}/logs", $other);
        self::assertSame(200, $this->statusCode());
    }

    public function testCustomersCannotTouchEachOthersGrants(): void
    {
        $grant = $this->grant();
        $stranger = $this->user('stranger@example.test');
        $this->customer('Other GmbH', $stranger);
        $this->api('GET', "/subscriptions/{$this->subscriptionId()}/support-access", $stranger);
        self::assertSame(404, $this->statusCode());
        $this->api('DELETE', "/subscriptions/{$this->subscriptionId()}/support-access/{$grant['id']}", $stranger);
        self::assertSame(404, $this->statusCode());
        $this->api('POST', "/subscriptions/{$this->subscriptionId()}/support-access", $stranger, ['scope' => ['type' => 'subscription'], 'reason' => 'ich auch', 'durationMinutes' => 60]);
        self::assertSame(404, $this->statusCode());
        // a developer of the subscription has no right to manage grants
        $developer = $this->user('dev@example.test');
        $this->member($developer, $this->environment->getProject()->getSubscription(), Role::Developer);
        $this->api('POST', "/subscriptions/{$this->subscriptionId()}/support-access", $developer, ['scope' => ['type' => 'subscription'], 'reason' => 'Fehlersuche', 'durationMinutes' => 60]);
        self::assertSame(403, $this->statusCode());
        // a grant of another customer does not open this one
        $third = $this->user('third@example.test');
        $strangerEnvironment = $this->environment($this->customer('Third GmbH', $third), 'third');
        $this->api('POST', "/subscriptions/{$strangerEnvironment->subscriptionId()}/support-access", $third, ['scope' => ['type' => 'subscription'], 'reason' => 'Fehlersuche', 'durationMinutes' => 60]);
        $this->api('GET', "/services/{$this->serviceId}/logs", $this->operator);
        self::assertSame(200, $this->statusCode(), 'this customer granted access');
        $this->api('DELETE', "/subscriptions/{$this->subscriptionId()}/support-access/{$grant['id']}", $this->owner);
        $this->api('GET', "/services/{$this->serviceId}/logs", $this->operator);
        $this->assertProblem(403, 'support.access_required');
    }

    public function testAnOperatorGrantWaitsForTheCustomerWhenTheSubscriptionAsksForApproval(): void
    {
        $this->api('PUT', "/subscriptions/{$this->subscriptionId()}/security-settings", $this->owner, ['supportAccessRequiresApproval' => true]);
        self::assertSame(200, $this->statusCode());
        $grant = $this->api('POST', "/subscriptions/{$this->subscriptionId()}/support-access", $this->operator, ['scope' => ['type' => 'subscription'], 'reason' => 'Störung: Shop antwortet nicht', 'durationMinutes' => 120, 'contentTypes' => ['logs']]);
        self::assertSame(201, $this->statusCode(), json_encode($grant));
        self::assertSame(['pending', 'operator'], [$grant['status'], $grant['grantedBy']['type']]);
        $this->api('GET', "/services/{$this->serviceId}/logs", $this->operator);
        $this->assertProblem(403, 'support.access_required');
        self::assertSame('pending', $this->items("/subscriptions/{$this->subscriptionId()}/support-access", $this->owner)[0]['status'], 'visible to the customer at once');

        $approved = $this->api('POST', "/subscriptions/{$this->subscriptionId()}/support-access/{$grant['id']}/approve", $this->owner);
        self::assertSame(200, $this->statusCode(), json_encode($approved));
        self::assertSame('active', $approved['status']);
        self::assertGreaterThan(time() + 7000, strtotime($approved['expiresAt']), 'the clock starts with the approval');
        $this->api('GET', "/services/{$this->serviceId}/logs", $this->operator);
        self::assertSame(200, $this->statusCode());
        $this->api('POST', "/subscriptions/{$this->subscriptionId()}/support-access/{$grant['id']}/approve", $this->owner);
        $this->assertProblem(409, 'support_access.not_pending');
        // approving needs a fresh proof of the person
        $this->autoReauth = false;
        $again = $this->api('POST', "/subscriptions/{$this->subscriptionId()}/support-access/{$grant['id']}/approve", $this->owner);
        $this->assertProblem(403, 'auth.reauth_required');
        $this->autoReauth = true;
    }

    public function testEveryGrantActionIsInTheAuditWithoutContent(): void
    {
        $grant = $this->grant();
        $this->api('GET', "/services/{$this->serviceId}/logs", $this->operator);
        $this->api('DELETE', "/subscriptions/{$this->subscriptionId()}/support-access/{$grant['id']}", $this->owner);
        $actions = array_column($this->items('/system/audit?perPage=100&action=support_access.*', $this->operator), 'action');
        foreach (['support_access.granted', 'support_access.used', 'support_access.revoked'] as $expected) {
            self::assertContains($expected, $actions);
        }
        $dump = json_encode($this->items('/system/audit?action=support_access.*', $this->operator));
        self::assertStringNotContainsString('hello', $dump, 'the log lines the operator read are not in the audit');
        self::assertInstanceOf(Audit::class, static::getContainer()->get(Audit::class));
    }
}
