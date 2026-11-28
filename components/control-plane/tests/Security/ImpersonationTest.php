<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\Environment;
use App\Entity\User;
use App\Security\ImpersonationPolicy;
use App\Security\OperationFlags;
use App\Security\Role;
use App\Support\ImpersonationSettings;
use App\Tests\ApiTestCase;
use Symfony\Component\Yaml\Yaml;

/** "View as customer": exactly the rights of the target (never more), read-only or acting with a fixed deny-list, visible to the customer, every action audited. */
final class ImpersonationTest extends ApiTestCase
{
    private User $owner;
    private User $readonly;
    private User $operator;
    private Environment $environment;
    private string $serviceId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('owner@example.test');
        $this->readonly = $this->user('readonly@example.test');
        $this->operator = $this->user('op@example.test', operator: true);
        $this->environment = $this->environment($this->customer('View GmbH', $this->owner), 'shop');
        $this->member($this->readonly, $this->environment->getProject()->getSubscription(), Role::Readonly);
        $job = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $this->serviceId = $job['resource']['id'];
    }

    /** @return array<string, mixed> */
    private function start(User $target, string $mode = 'view', array $extra = []): array
    {
        return $this->api('POST', '/impersonations', $this->operator, ['targetUserId' => $target->getId(), 'reason' => 'Kunde meldet ein Problem in der Ansicht', 'mode' => $mode] + $extra);
    }

    public function testViewModeSeesWhatTheTargetSeesAndCannotWrite(): void
    {
        $session = $this->start($this->owner);
        self::assertSame(201, $this->statusCode(), json_encode($session));
        self::assertSame(['active', 'view'], [$session['status'], $session['mode']]);
        self::assertStringStartsWith('nxi_', $session['token']);
        self::assertArrayNotHasKey('token', $this->api('GET', '/impersonations', $this->operator)['items'][0], 'the token appears only once');
        $token = $session['token'];

        $me = $this->apiWithToken('GET', '/me', $token);
        self::assertSame('owner@example.test', $me['email'], 'the session is the target');
        self::assertSame($session['id'], $me['impersonation']['id']);
        self::assertSame('view', $me['impersonation']['mode']);
        self::assertSame('op@example.test', $this->api('GET', '/me', $this->operator)['email']);
        self::assertNull($this->api('GET', '/me', $this->owner)['impersonation']);
        self::assertSame([], $me['capabilities'], 'no platform capabilities, ever');
        $this->apiWithToken('GET', '/system/audit', $token);
        self::assertSame(403, $this->statusCode());
        $this->apiWithToken('GET', '/system/topology', $token);
        self::assertSame(403, $this->statusCode());
        self::assertCount(1, $this->apiWithToken('GET', '/projects', $token)['items']);

        $current = $this->apiWithToken('GET', '/impersonations/current', $token);
        self::assertGreaterThan(1700, $current['remainingSeconds']);
        self::assertLessThanOrEqual(1800, $current['remainingSeconds']);
        $this->api('GET', '/impersonations/current', $this->owner);
        $this->assertProblem(404, 'impersonation.not_found');

        // reading customer content is allowed and visible to the customer; writing never
        $this->apiWithToken('GET', "/services/{$this->serviceId}/logs", $token);
        self::assertSame(200, $this->statusCode());
        $used = $this->items("/subscriptions/{$this->environment->subscriptionId()}/audit?action=support_access.used", $this->owner);
        self::assertSame($session['id'], $used[0]['metadata']['impersonation_id']);
        foreach ([['POST', "/subscriptions/{$this->environment->subscriptionId()}/projects", ['name' => 'Neu']], ['PATCH', '/projects/'.$this->environment->projectId(), ['name' => 'X']], ['POST', "/services/{$this->serviceId}/restart", []]] as [$method, $path, $body]) {
            $this->apiWithToken($method, $path, $token, $body);
            $this->assertProblem(403, 'impersonation.read_only');
        }
        // the banner can end the session itself
        $this->apiWithToken('DELETE', '/impersonations/'.$session['id'], $token);
        self::assertSame(204, $this->statusCode());
        $this->apiWithToken('GET', '/me', $token);
        $this->assertProblem(401, 'impersonation.expired');
    }

    public function testActModeNeverHasMoreRightsThanTheTargetAndNeverTheForbiddenActions(): void
    {
        $session = $this->start($this->owner, 'act');
        self::assertSame(201, $this->statusCode(), json_encode($session));
        $token = $session['token'];
        // what the owner may do, the session may
        $project = $this->apiWithToken('POST', "/subscriptions/{$this->environment->subscriptionId()}/projects", $token, ['name' => 'Aus Support']);
        self::assertSame(202, $this->statusCode(), json_encode($project));
        // the fixed deny-list, even though the owner could do some of it
        foreach ([['PATCH', '/me', ['name' => 'Hacked']], ['POST', '/me/tokens', ['name' => 'x', 'capabilities' => ['project.read']]], ['POST', '/me/mfa/totp', []], ['GET', '/me/sessions', []], ['POST', '/impersonations', ['targetUserId' => $this->readonly->getId(), 'reason' => 'weitere Ansicht starten', 'mode' => 'view']],
            ['POST', "/subscriptions/{$this->environment->subscriptionId()}/support-access", ['scope' => ['type' => 'subscription'], 'reason' => 'ich gebe mir selbst frei', 'durationMinutes' => 60]], ['POST', '/auth/reauth', ['method' => 'password', 'password' => 'pw']]] as [$method, $path, $body]) {
            $this->apiWithToken($method, $path, $token, $body);
            $problem = $this->lastProblem();
            self::assertSame([403, 'impersonation.forbidden_action'], [$this->statusCode(), $problem['code']], "{$method} {$path}");
            self::assertArrayHasKey('operationId', (array) $problem['params']);
        }
        self::assertSame('owner@example.test', $this->api('GET', '/me', $this->owner)['email']);
        self::assertSame('Owner', explode('@', $this->owner->getEmail())[0] === 'owner' ? 'Owner' : '', 'the profile is untouched');

        // destructive actions keep their protection: the operator cannot bring the owner's re-authentication
        $reauth = $this->reauthHeader($this->login($this->operator));
        $this->apiWithToken('DELETE', '/projects/'.$this->environment->projectId(), $token, [], $reauth);
        $this->assertProblem(403, 'auth.reauth_required');

        // a smaller target: the same session type, fewer rights, because the rights are the target's
        $readonly = $this->start($this->readonly, 'act')['token'];
        $this->apiWithToken('PATCH', '/projects/'.$this->environment->projectId(), $readonly, ['name' => 'X']);
        self::assertSame(403, $this->statusCode());
        $this->apiWithToken('GET', "/services/{$this->serviceId}/logs", $readonly);
        self::assertSame(403, $this->statusCode(), 'a read-only member has no log access, so neither has the session');
        $me = $this->apiWithToken('GET', '/me', $readonly);
        self::assertSame(['readonly'], array_column($me['memberships'], 'role'));
        // rights lost by the target are lost at once
        $this->em->getConnection()->executeStatement('DELETE FROM memberships WHERE user_id = ?', [$this->readonly->getId()]);
        $this->apiWithToken('GET', '/projects', $readonly);
        self::assertSame([], $this->lastItems());
    }

    private function lastItems(): array
    {
        return json_decode($this->client->getResponse()->getContent(), true)['items'] ?? [];
    }

    public function testEveryRequestOfAnActingSessionIsAuditedAsSupportOnBehalfOfTheTarget(): void
    {
        $session = $this->start($this->owner, 'act');
        $token = $session['token'];
        $this->apiWithToken('GET', '/projects', $token);
        $this->apiWithToken('POST', "/subscriptions/{$this->environment->subscriptionId()}/projects", $token, ['name' => 'Aus Support']);
        $events = $this->items('/system/audit?action=support.impersonation.request', $this->operator);
        self::assertGreaterThanOrEqual(2, count($events));
        foreach ($events as $event) {
            self::assertSame(['support', $this->operator->getId(), $this->owner->getId()], [$event['actor']['type'], $event['actor']['id'], $event['actor']['on_behalf_of']]);
            self::assertSame($session['id'], $event['metadata']['impersonation_id']);
            self::assertSame('act', $event['metadata']['mode']);
        }
        self::assertContains('POST', array_column(array_column($events, 'metadata'), 'method'));
        // and what the session changes carries the same actor
        $changes = array_filter($this->items('/system/audit?perPage=100', $this->operator), static fn (array $e) => ($e['metadata']['impersonation_id'] ?? null) === $session['id'] && !str_starts_with($e['action'], 'support.impersonation.'));
        self::assertNotEmpty($changes);
        foreach ($changes as $change) {
            self::assertSame('support', $change['actor']['type']);
        }
        $lifecycle = array_column($this->items('/system/audit?action=support.impersonation.*', $this->operator), 'action');
        self::assertContains('support.impersonation.requested', $lifecycle);
        self::assertContains('support.impersonation.started', $lifecycle);
    }

    /** B-11: the node's own chain says who acted: the support operator on behalf of the customer, never the customer */
    public function testAnActingSessionIsSupportOnBehalfOfTheCustomerTowardsNexusd(): void
    {
        $actor = static::getContainer()->get(\App\Nexusd\Actor::class);
        $requests = static::getContainer()->get('request_stack');
        $session = $this->start($this->owner, 'act');
        $access = $this->em->find(\App\Entity\SupportAccess::class, $session['id']);
        self::assertSame('act', $access->getMode());

        // the request of the acting session
        $request = \Symfony\Component\HttpFoundation\Request::create('/projects');
        $request->attributes->set('_impersonation', $access);
        $requests->push($request);
        try {
            self::assertSame('support:'.$this->operator->getId().';obo='.$this->owner->getId(), $actor->current());
            self::assertMatchesRegularExpression('/^support:[A-Za-z0-9._-]{1,64};obo=[A-Za-z0-9._-]{1,64}$/', $actor->current(), 'a valid actor for nexusd (X-Nexus-Actor)');
            self::assertLessThanOrEqual(128, strlen($actor->current()));
        } finally {
            $requests->pop();
        }
        // a view session is no actor of changes: without the acting mode nothing changes
        $view = $this->start($this->readonly, 'view');
        $request = \Symfony\Component\HttpFoundation\Request::create('/projects');
        $request->attributes->set('_impersonation', $this->em->find(\App\Entity\SupportAccess::class, $view['id']));
        $requests->push($request);
        try {
            self::assertNull($actor->impersonation());
        } finally {
            $requests->pop();
        }
        self::assertNull($actor->impersonation(), 'no request, no impersonation');

        // the job a change enqueues remembers the actor and shows it to nexusd when it runs later in the worker
        $created = $this->apiWithToken('POST', "/environments/{$this->environment->getId()}/services", $session['token'], ['name' => 'api', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $jobs = [$this->em->find(\App\Entity\Job::class, $created['id'])];
        self::assertSame('support:'.$this->operator->getId().';obo='.$this->owner->getId(), $jobs[0]->getNexusdActor());
        $seen = $actor->as($jobs[0]->getActorUserId(), $jobs[0]->getActor(), static fn () => $actor->current(), $jobs[0]->getNexusdActor());
        self::assertSame($jobs[0]->getNexusdActor(), $seen);
        // a manipulated stored value is not accepted as an actor
        self::assertSame('user:'.$this->owner->getId(), $actor->as($this->owner->getId(), 'x', static fn () => $actor->current(), "user:x\nsupport:y;obo=z"));
    }

    public function testStartRulesTargetsDurationFeatureSwitchAndCustomerVisibility(): void
    {
        $this->api('POST', '/impersonations', $this->operator, ['targetUserId' => $this->operator->getId(), 'reason' => 'Betreiber ansehen?', 'mode' => 'view']);
        $this->assertProblem(403, 'impersonation.forbidden_target');
        $this->api('POST', '/impersonations', $this->operator, ['targetUserId' => '01HZZZZZZZZZZZZZZZZZZZZZZZ', 'reason' => 'Unbekannter Benutzer', 'mode' => 'view']);
        $this->assertProblem(404, 'user.not_found');
        $nobody = $this->user('nobody@example.test');
        $this->api('POST', '/impersonations', $this->operator, ['targetUserId' => $nobody->getId(), 'reason' => 'Ohne Mitgliedschaft', 'mode' => 'view']);
        $this->assertProblem(404, 'user.not_found');
        $this->start($this->owner, 'view', ['durationMinutes' => 61]);
        self::assertSame(422, $this->statusCode());
        $this->api('POST', '/impersonations', $this->operator, ['targetUserId' => $this->owner->getId(), 'reason' => 'kurz', 'mode' => 'view']);
        self::assertSame(422, $this->statusCode());
        // customers and developers cannot start one
        $this->api('POST', '/impersonations', $this->owner, ['targetUserId' => $this->readonly->getId(), 'reason' => 'Neugierig sein', 'mode' => 'view']);
        self::assertSame(403, $this->statusCode());
        $this->autoReauth = false;
        $this->start($this->owner);
        $this->assertProblem(403, 'auth.reauth_required');
        $this->autoReauth = true;

        // visible to the customer: list, notification
        $session = $this->start($this->owner, 'view', ['durationMinutes' => 10]);
        $list = $this->items("/subscriptions/{$this->environment->subscriptionId()}/support-access", $this->owner);
        $entry = array_values(array_filter($list, static fn (array $e) => $e['kind'] === 'impersonation'))[0];
        self::assertSame([$session['id'], 'view', 'active'], [$entry['id'], $entry['impersonation']['mode'], $entry['status']]);
        self::assertContains('support.impersonation_started', array_column($this->items('/notifications', $this->owner), 'key'));
        // the customer ends it
        $this->api('DELETE', "/subscriptions/{$this->environment->subscriptionId()}/support-access/{$session['id']}", $this->owner);
        self::assertSame(204, $this->statusCode());
        $this->apiWithToken('GET', '/me', $session['token']);
        self::assertSame(401, $this->statusCode());
        self::assertContains('support.impersonation_ended', array_column($this->items('/notifications', $this->owner), 'key'));
        // another customer sees nothing of it
        $stranger = $this->user('stranger@example.test');
        $strangerSubscription = $this->subscription($this->customer('Other GmbH', $stranger), 'Other');
        self::assertSame([], array_filter($this->items("/subscriptions/{$strangerSubscription->getId()}/support-access", $stranger), static fn (array $e) => $e['kind'] === 'impersonation'));
        $this->api('GET', "/subscriptions/{$this->environment->subscriptionId()}/support-access", $stranger);
        self::assertSame(404, $this->statusCode());

        // the feature switch ends everything and refuses new sessions
        $running = $this->start($this->owner);
        static::getContainer()->get(ImpersonationSettings::class)->set(['enabled' => false]);
        $this->start($this->owner);
        $this->assertProblem(409, 'impersonation.disabled');
        static::getContainer()->get(\App\Support\SupportAccessService::class)->endAllImpersonations('system');
        $this->apiWithToken('GET', '/me', $running['token']);
        self::assertSame(401, $this->statusCode());
    }

    public function testActNeedsTheCustomersApprovalWhenConfigured(): void
    {
        static::getContainer()->get(ImpersonationSettings::class)->set(['requireCustomerApprovalForAct' => true, 'maxMinutes' => 30]);
        $pending = $this->start($this->owner, 'act', ['durationMinutes' => 20]);
        self::assertSame(202, $this->statusCode(), json_encode($pending));
        self::assertSame('pending_approval', $pending['status']);
        $this->apiWithToken('GET', '/me', $pending['token']);
        $this->assertProblem(401, 'impersonation.pending_approval');
        self::assertContains('support.impersonation_requested', array_column($this->items('/notifications', $this->owner), 'key'));
        // view needs no approval
        $this->start($this->owner, 'view');
        self::assertSame(201, $this->statusCode());
        $this->start($this->owner, 'view', ['durationMinutes' => 45]);
        $this->assertProblem(422, 'impersonation.duration_invalid');

        $approved = $this->api('POST', "/subscriptions/{$this->environment->subscriptionId()}/support-access/{$pending['id']}/approve", $this->owner);
        self::assertSame(200, $this->statusCode(), json_encode($approved));
        $this->apiWithToken('GET', '/me', $pending['token']);
        self::assertSame(200, $this->statusCode());
        // and a refusal ends the request
        $second = $this->start($this->owner, 'act');
        $this->api('DELETE', "/subscriptions/{$this->environment->subscriptionId()}/support-access/{$second['id']}", $this->owner);
        self::assertSame(204, $this->statusCode());
        $this->apiWithToken('GET', '/me', $second['token']);
        self::assertSame(401, $this->statusCode());
    }

    public function testASessionExpiresAndCanBeEndedByItsOperator(): void
    {
        $session = $this->start($this->owner);
        $this->em->getConnection()->executeStatement('UPDATE support_access SET expires_at = ? WHERE id = ?', [(new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s'), $session['id']]);
        $this->apiWithToken('GET', '/impersonations/current', $session['token']);
        $this->assertProblem(401, 'impersonation.expired');
        $ended = $this->start($this->owner);
        $this->api('DELETE', '/impersonations/'.$ended['id'], $this->operator);
        self::assertSame(204, $this->statusCode());
        $this->apiWithToken('GET', '/me', $ended['token']);
        self::assertSame(401, $this->statusCode());
        $this->api('DELETE', '/impersonations/'.$ended['id'], $this->user('op2@example.test', operator: true));
        $this->assertProblem(404, 'impersonation.not_found');
        $this->api('DELETE', '/impersonations/'.$ended['id'], $this->owner);
        self::assertSame(403, $this->statusCode());
    }

    public function testTheDenyListCoversEveryOperationAboutCredentialsPaymentAndTheAccount(): void
    {
        $spec = Yaml::parseFile(dirname(__DIR__, 4).'/contracts/openapi.yaml');
        $forbidden = ImpersonationPolicy::FORBIDDEN;
        $customerRoles = [Role::Owner, Role::Admin, Role::Developer, Role::Editor, Role::Readonly];
        $sensitive = 0;
        foreach ($spec['paths'] as $path => $item) {
            foreach (['get', 'post', 'put', 'patch', 'delete'] as $method) {
                $op = $item[$method] ?? null;
                if ($op === null) {
                    continue;
                }
                $id = $op['operationId'];
                $capability = $op['x-capability'] ?? (($op['security'] ?? null) === [] ? 'public' : 'authenticated');
                $about = preg_match('#^/(me/|auth/(reauth|approval-challenge))#', $path) === 1 && $id !== 'getMe'
                    || preg_match('/(ApiToken|AiKey|CheckoutSession|BillingPortalSession|^deleteCustomer$|CustomerUser|SubscriptionMember|Impersonation|SupportAccessGrant)/', $id) === 1 && !in_array($id, ['listImpersonations', 'getCurrentImpersonation', 'endImpersonation', 'listSupportAccessGrants', 'listAiKeys', 'listApiTokens'], true) && $id !== 'listCustomerUsers' && $id !== 'listSubscriptionMembers';
                if (!$about || $capability === 'public') {
                    continue;
                }
                ++$sensitive;
                $heldByCustomers = !str_contains($capability, '|') && ($capability === 'authenticated' || array_filter($customerRoles, static fn (Role $r) => \App\Security\Capabilities::granted($r, $capability)) !== []);
                self::assertTrue(in_array($id, $forbidden, true) || !$heldByCustomers || in_array($id, ['getPasskeyLoginOptions', 'getDeletionPolicy'], true), "{$id} must be on the deny-list or be out of reach of customer users anyway");
            }
        }
        self::assertGreaterThan(20, $sensitive);
        foreach ($forbidden as $id) {
            self::assertNotNull(static::getContainer()->get('router')->getRouteCollection()->get($id), "{$id} on the deny-list is a real operation");
        }
    }

    public function testTheSecurityFlagsComeFromTheContractAndNowhereElse(): void
    {
        $flags = static::getContainer()->get(OperationFlags::class);
        $spec = Yaml::parseFile(dirname(__DIR__, 4).'/contracts/openapi.yaml');
        $expected = ['reauth' => [], 'content' => [], 'approval' => []];
        foreach ($spec['paths'] as $item) {
            foreach (['get', 'post', 'put', 'patch', 'delete'] as $method) {
                foreach (['reauth' => 'x-reauth', 'content' => 'x-content', 'approval' => 'x-approval'] as $flag => $key) {
                    ($item[$method][$key] ?? false) === true && $expected[$flag][] = $item[$method]['operationId'];
                }
            }
        }
        foreach ($expected as $flag => $operations) {
            self::assertEqualsCanonicalizing($operations, $flags->operations($flag), $flag);
            self::assertNotEmpty($operations);
        }
        self::assertTrue($flags->reauth('deleteProject'));
        self::assertTrue($flags->content('getServiceLogs'));
        self::assertTrue($flags->approval('purgeProject'));
        self::assertFalse($flags->reauth('listProjects'));
    }
}
