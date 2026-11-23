<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Backup;
use App\Entity\Domain;
use App\Entity\HelpRequest;
use App\Entity\Service;
use App\Entity\Webhook;
use App\Security\Capabilities;
use App\Security\Role;
use App\Tests\ApiTestCase;

final class AuthAndAccessTest extends ApiTestCase
{
    public function testHealthIsPublic(): void
    {
        self::assertTrue($this->api('GET', '/health')['ok']);
    }

    public function testLoginReturnsTokenThatAuthenticatesAndLogoutRevokesIt(): void
    {
        $user = $this->user('a@example.test');
        $login = $this->api('POST', '/auth/login', null, ['email' => 'a@example.test', 'password' => 'pw']);
        self::assertSame(200, $this->statusCode());
        self::assertArrayHasKey('expiresAt', $login);

        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$login['token']];
        $me = $this->api('GET', '/me', null, [], $headers);
        self::assertSame('a@example.test', $me['email']);
        self::assertSame([], $me['capabilities']);
        self::assertSame([], $me['memberships']);

        $this->api('POST', '/auth/logout', null, [], $headers);
        self::assertSame(204, $this->statusCode());
        $this->api('GET', '/me', null, [], $headers);
        self::assertSame(401, $this->statusCode());
    }

    public function testWrongPasswordAndMissingTokenAreProblems(): void
    {
        $this->user('a@example.test');
        $this->api('POST', '/auth/login', null, ['email' => 'a@example.test', 'password' => 'nope']);
        $this->assertProblem(401, 'auth.invalid_credentials');
        self::assertStringContainsString('application/problem+json', $this->client->getResponse()->headers->get('Content-Type'));

        $this->api('GET', '/subscriptions');
        $this->assertProblem(401, 'auth.unauthorized');
    }

    public function testLoginIsRateLimitedPerIpAndEmail(): void
    {
        $this->user('a@example.test');
        for ($i = 0; $i < 5; ++$i) {
            $this->api('POST', '/auth/login', null, ['email' => 'a@example.test', 'password' => 'bad']);
            self::assertSame(401, $this->statusCode());
        }
        $this->api('POST', '/auth/login', null, ['email' => 'a@example.test', 'password' => 'pw']);
        $this->assertProblem(429, 'auth.too_many_attempts');
    }

    public function testProblemTitleIsLocalized(): void
    {
        $en = $this->api('POST', '/auth/login', null, ['email' => 'x@example.test', 'password' => 'x'], ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertSame('E-mail or password is incorrect.', $en['title']);
        $default = $this->api('POST', '/auth/login', null, ['email' => 'x@example.test', 'password' => 'x'], ['HTTP_ACCEPT_LANGUAGE' => 'ja']);
        self::assertSame('E-Mail oder Passwort ist falsch.', $default['title']);
        $de = $this->user('de@example.test');
        $enUser = $this->user('en@example.test', locale: 'en');
        $this->customer('Demo', $de);
        $this->customer('Demo EN', $enUser);
        self::assertSame('Abonnement nicht gefunden.', $this->api('GET', '/subscriptions/unknown', $de)['title']);
        self::assertSame('Subscription not found.', $this->api('GET', '/subscriptions/unknown', $enUser)['title']);
    }

    public function testMeShowsMembershipsInTheThreeScopes(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $owner = $this->user('owner@example.test');
        $dev = $this->user('dev@example.test');
        $subscription = $this->subscription($customer = $this->customer('Demo', $owner), 'demo');
        $this->member($dev, $subscription, Role::Developer);

        self::assertSame([['scope' => 'platform', 'id' => null, 'name' => null, 'role' => 'operator']], $this->api('GET', '/me', $operator)['memberships']);
        self::assertContains('system.update', $this->api('GET', '/me', $operator)['capabilities']);
        self::assertSame([['scope' => 'customer', 'id' => $customer->getId(), 'name' => 'Demo', 'role' => 'owner']], $this->api('GET', '/me', $owner)['memberships']);
        self::assertSame([['scope' => 'subscription', 'id' => $subscription->getId(), 'name' => 'demo', 'role' => 'developer']], $this->api('GET', '/me', $dev)['memberships']);
    }

    /** Every resource type of another customer answers 404, whatever the user's role at home. */
    public function testCustomersCannotReachEachOthersResources(): void
    {
        $mine = $this->user('mine@example.test');
        $theirs = $this->user('theirs@example.test');
        $this->subscription($this->customer('Mine', $mine), 'mine');
        $customer = $this->customer('Theirs', $theirs);
        $subscription = $this->subscription($customer, 'theirs');
        $service = new Service($subscription, 'web', 'website', ['runtime' => 'php', 'source' => null, 'documentRoot' => '.']);
        $domain = new Domain($subscription, 'theirs.example.com', $service);
        $backup = new Backup($subscription, 'b', 'manual');
        $help = new HelpRequest($subscription, null, 'x', 's', 'm', []);
        $webhook = new Webhook($subscription->getId(), 'https://example.com', 'whsec_x', ['*']);
        array_map($this->em->persist(...), [$service, $domain, $backup, $help, $webhook]);
        $this->em->flush();

        $id = fn (object $o) => $o->getId();
        foreach ([
            ['GET', "/customers/{$id($customer)}"],
            ['GET', "/customers/{$id($customer)}/users"],
            ['POST', "/customers/{$id($customer)}/users"],
            ['GET', "/subscriptions/{$id($subscription)}"],
            ['PATCH', "/subscriptions/{$id($subscription)}"],
            ['GET', "/subscriptions/{$id($subscription)}/services"],
            ['GET', "/subscriptions/{$id($subscription)}/domains"],
            ['GET', "/subscriptions/{$id($subscription)}/backups"],
            ['POST', "/subscriptions/{$id($subscription)}/backups"],
            ['GET', "/subscriptions/{$id($subscription)}/members"],
            ['GET', "/subscriptions/{$id($subscription)}/webhooks"],
            ['GET', "/subscriptions/{$id($subscription)}/help-requests"],
            ['GET', "/services/{$id($service)}"],
            ['GET', "/services/{$id($service)}/logs"],
            ['GET', "/services/{$id($service)}/env"],
            ['PATCH', "/services/{$id($service)}/env"],
            ['GET', "/services/{$id($service)}/deployments"],
            ['POST', "/services/{$id($service)}/restart"],
            ['GET', "/domains/{$id($domain)}"],
            ['DELETE', "/domains/{$id($domain)}"],
            ['GET', "/backups/{$id($backup)}"],
            ['POST', "/backups/{$id($backup)}/restore"],
            ['DELETE', "/subscriptions/{$id($subscription)}/webhooks/{$id($webhook)}"],
        ] as [$method, $path]) {
            $this->api($method, $path, $mine, $method === 'GET' ? [] : ['confirm' => true, 'email' => 'a@example.test', 'role' => 'admin']);
            self::assertSame(404, $this->statusCode(), "{$method} {$path}");
        }

        // Lists only contain what is visible
        foreach (['/subscriptions', '/domains', '/jobs', '/customers'] as $list) {
            $items = $this->items($list, $mine);
            self::assertNotContains($id($subscription), array_column($items, 'id'), $list);
            self::assertNotContains('theirs.example.com', array_column($items, 'hostname'), $list);
        }
        self::assertSame(1, $this->api('GET', '/subscriptions', $mine)['total']);
        $this->api('POST', '/subscriptions', $mine, ['customerId' => $customer->getId(), 'planId' => $this->plan('X', true)->getId(), 'name' => 'Intruder']);
        self::assertSame(404, $this->statusCode());
    }

    public function testSystemEndpointsAreOperatorOnly(): void
    {
        $owner = $this->user('owner@example.test');
        $this->subscription($this->customer('Demo', $owner), 'demo');
        $operator = $this->user('op@example.test', operator: true);

        foreach ([['GET', '/system/nodes'], ['GET', '/system/cells'], ['GET', '/system/audit'], ['GET', '/system/updates'], ['POST', '/system/updates/check'], ['GET', '/system/maintenance'],
            ['GET', '/system/webhooks'], ['GET', '/system/help-requests'], ['GET', '/system/nodes/join-tokens'], ['POST', '/system/nodes/join-tokens'], ['POST', '/customers'], ['POST', '/plans'], ['GET', '/system/ai/providers']] as [$method, $path]) {
            $this->api($method, $path, $owner, ['name' => 'x']);
            self::assertSame(403, $this->statusCode(), "{$method} {$path} as owner");
            $this->api($method, $path, null);
            self::assertSame(401, $this->statusCode(), "{$method} {$path} anonymous");
        }
        self::assertSame('local', $this->items('/system/nodes', $operator)[0]['name']);
    }

    public function testRolesLimitActions(): void
    {
        $owner = $this->user('owner@example.test');
        $readonly = $this->user('ro@example.test');
        $editor = $this->user('ed@example.test');
        $subscription = $this->subscription($this->customer('Demo', $owner), 'demo');
        $this->member($readonly, $subscription, Role::Readonly);
        $this->member($editor, $subscription, Role::Editor);
        $service = new Service($subscription, 'web', 'website', ['runtime' => 'php', 'source' => null, 'documentRoot' => '.']);
        $service->setStatus('online');
        $this->nexusd->services['demo']['web'] = ['kind' => 'website', 'state' => 'running', 'health' => 'healthy', 'revision' => 'r', 'restarts' => 0];
        $this->em->persist($service);
        $this->em->flush();
        $sid = $service->getId();

        $this->api('GET', "/subscriptions/{$subscription->getId()}", $readonly);
        self::assertSame(200, $this->statusCode());
        foreach ([['GET', "/services/{$sid}/logs"], ['GET', "/services/{$sid}/env"], ['POST', "/services/{$sid}/deployments"], ['POST', "/services/{$sid}/restart"], ['POST', "/subscriptions/{$subscription->getId()}/backups"]] as [$method, $path]) {
            $this->api($method, $path, $readonly);
            $this->assertProblem(403, 'auth.forbidden', "readonly {$method} {$path}");
        }
        foreach ([['GET', "/services/{$sid}/env"], ['PATCH', "/services/{$sid}/env"], ['POST', "/subscriptions/{$subscription->getId()}/backups"], ['GET', "/subscriptions/{$subscription->getId()}/members"]] as [$method, $path]) {
            $this->api($method, $path, $editor);
            self::assertSame(403, $this->statusCode(), "editor {$method} {$path}");
        }
        $this->api('GET', "/services/{$sid}/logs", $editor);
        self::assertSame(200, $this->statusCode());
        self::assertSame([], array_intersect(['service.logs', 'service.deploy', 'service.manage'], $this->api('GET', "/services/{$sid}", $readonly)['permissions']));
        self::assertContains('service.logs', $this->api('GET', "/services/{$sid}", $editor)['permissions']);
        self::assertContains('service.manage', $this->api('GET', "/services/{$sid}", $owner)['permissions']);
    }

    public function testCapabilityMapMatchesTheDocumentedMatrix(): void
    {
        self::assertSame(['subscription.read', 'service.read', 'domain.read', 'backup.read', 'automation.read', 'help.read', 'help.create'], Capabilities::forRole(Role::Readonly));
        self::assertNotContains('subscription.delete', Capabilities::forRole(Role::Admin));
        self::assertContains('subscription.delete', Capabilities::forRole(Role::Owner));
        self::assertNotContains('subscription.limits', Capabilities::forRole(Role::Owner));
        self::assertContains('ai.consent', Capabilities::forRole(Role::Admin));
        self::assertNotContains('ai.consent', Capabilities::forRole(Role::Developer));
    }
}
