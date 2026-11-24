<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Backup;
use App\Entity\Domain;
use App\Entity\ExtensionInstallation;
use App\Entity\HelpRequest;
use App\Entity\Membership;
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

    public function testMeShowsMembershipsInTheThreeScopesWithTheirCapabilities(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $owner = $this->user('owner@example.test');
        $dev = $this->user('dev@example.test');
        $subscription = $this->subscription($customer = $this->customer('Demo', $owner), 'demo');
        $this->member($dev, $subscription, Role::Developer);

        $platform = $this->api('GET', '/me', $operator)['memberships'];
        self::assertSame(['platform', null, null, 'operator'], [$platform[0]['scope'], $platform[0]['id'], $platform[0]['name'], $platform[0]['role']]);
        self::assertContains('system.update', $platform[0]['capabilities']);
        self::assertContains('system.read', $platform[0]['capabilities']);
        self::assertContains('system.update', $this->api('GET', '/me', $operator)['capabilities']);

        $own = $this->api('GET', '/me', $owner);
        self::assertSame([], $own['capabilities'], 'the platform capabilities stay empty for customers');
        self::assertSame(['customer', $customer->getId(), 'Demo', 'owner'], [$own['memberships'][0]['scope'], $own['memberships'][0]['id'], $own['memberships'][0]['name'], $own['memberships'][0]['role']]);
        self::assertSame(Capabilities::forRole(Role::Owner), $own['memberships'][0]['capabilities']);
        foreach (['subscription.read', 'service.read', 'domain.manage', 'project.create', 'project.delete'] as $capability) {
            self::assertContains($capability, $own['memberships'][0]['capabilities']);
        }
        self::assertNotContains('system.read', $own['memberships'][0]['capabilities']);

        $developer = $this->api('GET', '/me', $dev)['memberships'][0];
        self::assertSame(['subscription', $subscription->getId(), 'demo', 'developer'], [$developer['scope'], $developer['id'], $developer['name'], $developer['role']]);
        self::assertContains('project.manage', $developer['capabilities']);
        self::assertNotContains('project.create', $developer['capabilities']);
    }

    /** Every resource type of another customer answers 404, whatever the user's role at home. */
    public function testCustomersCannotReachEachOthersResources(): void
    {
        $mine = $this->user('mine@example.test');
        $theirs = $this->user('theirs@example.test');
        $this->environment($this->customer('Mine', $mine), 'mine');
        $customer = $this->customer('Theirs', $theirs);
        $environment = $this->environment($customer, 'theirs');
        $project = $environment->getProject();
        $subscription = $environment->getSubscription();
        $service = new Service($environment, 'web', 'website', ['runtime' => 'php', 'source' => null, 'documentRoot' => '.']);
        $domain = new Domain($environment, 'theirs.example.com', $service);
        $backup = new Backup($environment, 'b', 'manual');
        $help = new HelpRequest($subscription, null, 'x', 's', 'm', []);
        $webhook = new Webhook($subscription->getId(), 'https://example.com', 'whsec_x', ['*']);
        $extension = new ExtensionInstallation($project, null, 'opennexus.uptime-probe', 'Uptime Probe', '1.0.0', 'sha256:x', 'declarative', 'official', [], [], 'x');
        array_map($this->em->persist(...), [$service, $domain, $backup, $help, $webhook, $extension]);
        $this->em->flush();

        $id = fn (object $o) => $o->getId();
        foreach ([
            ['GET', "/customers/{$id($customer)}"],
            ['GET', "/customers/{$id($customer)}/users"],
            ['POST', "/customers/{$id($customer)}/users"],
            ['GET', "/subscriptions/{$id($subscription)}"],
            ['PATCH', "/subscriptions/{$id($subscription)}"],
            ['GET', "/subscriptions/{$id($subscription)}/projects"],
            ['POST', "/subscriptions/{$id($subscription)}/projects"],
            ['GET', "/subscriptions/{$id($subscription)}/members"],
            ['GET', "/subscriptions/{$id($subscription)}/webhooks"],
            ['GET', "/subscriptions/{$id($subscription)}/help-requests"],
            ['GET', "/projects/{$id($project)}"],
            ['PATCH', "/projects/{$id($project)}"],
            ['DELETE', "/projects/{$id($project)}"],
            ['POST', "/projects/{$id($project)}/undelete"],
            ['POST', "/projects/{$id($project)}/purge"],
            ['GET', "/projects/{$id($project)}/egress"],
            ['PUT', "/projects/{$id($project)}/egress"],
            ['GET', "/projects/{$id($project)}/environments"],
            ['POST', "/projects/{$id($project)}/environments"],
            ['GET', "/projects/{$id($project)}/extensions"],
            ['POST', "/projects/{$id($project)}/extensions"],
            ['GET', "/projects/{$id($project)}/extensions/{$id($extension)}"],
            ['DELETE', "/projects/{$id($project)}/extensions/{$id($extension)}"],
            ['GET', "/environments/{$id($environment)}"],
            ['PATCH', "/environments/{$id($environment)}"],
            ['DELETE', "/environments/{$id($environment)}"],
            ['POST', "/environments/{$id($environment)}/promote"],
            ['GET', "/environments/{$id($environment)}/egress"],
            ['POST', "/environments/{$id($environment)}/compose-check"],
            ['POST', "/environments/{$id($environment)}/services"],
            ['POST', "/environments/{$id($environment)}/domains"],
            ['POST', "/environments/{$id($environment)}/backups"],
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
        foreach (['/subscriptions', '/projects', '/services', '/domains', '/backups', '/help-requests', '/jobs', '/customers'] as $list) {
            $items = $this->items($list, $mine);
            self::assertNotContains($id($subscription), array_column($items, 'id'), $list);
            self::assertNotContains($id($project), array_column($items, 'id'), $list);
            self::assertNotContains('theirs.example.com', array_column($items, 'hostname'), $list);
            self::assertNotContains($id($service), array_column($items, 'id'), $list);
        }
        // filters cannot be used to look behind the wall
        foreach (["/projects?subscriptionId={$id($subscription)}", "/services?projectId={$id($project)}", "/services?customerId={$id($customer)}", "/domains?environmentId={$id($environment)}", "/backups?environmentId={$id($environment)}"] as $filtered) {
            self::assertSame([], $this->items($filtered, $mine), $filtered);
        }
        self::assertSame(1, $this->api('GET', '/subscriptions', $mine)['total']);
        self::assertSame(1, $this->api('GET', '/projects', $mine)['total']);
        $this->api('POST', '/subscriptions', $mine, ['customerId' => $customer->getId(), 'planId' => $this->plan('X', true)->getId(), 'name' => 'Intruder']);
        self::assertSame(404, $this->statusCode());
    }

    public function testSystemEndpointsAreOperatorOnly(): void
    {
        $owner = $this->user('owner@example.test');
        $this->subscription($this->customer('Demo', $owner), 'demo');
        $operator = $this->user('op@example.test', operator: true);

        foreach ([['GET', '/system/nodes'], ['GET', '/system/cells'], ['GET', '/system/audit'], ['GET', '/system/updates'], ['POST', '/system/updates/check'], ['GET', '/system/maintenance'],
            ['GET', '/system/webhooks'], ['GET', '/system/help-requests'], ['GET', '/system/nodes/join-tokens'], ['POST', '/system/nodes/join-tokens'], ['POST', '/customers'], ['POST', '/plans'], ['GET', '/system/ai/providers'], ['GET', '/system/topology'], ['POST', '/system/updates/postpone']] as [$method, $path]) {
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
        $developer = $this->user('dev@example.test');
        $admin = $this->user('admin@example.test');
        $customer = $this->customer('Demo', $owner);
        $this->em->persist(new Membership($admin, Role::Admin, $customer));
        $environment = $this->environment($customer, 'demo');
        $subscription = $environment->getSubscription();
        $project = $environment->getProject();
        $this->member($readonly, $subscription, Role::Readonly);
        $this->member($editor, $subscription, Role::Editor);
        $this->member($developer, $subscription, Role::Developer);
        $service = new Service($environment, 'web', 'website', ['runtime' => 'php', 'source' => null, 'documentRoot' => '.']);
        $service->setStatus('online');
        $this->nexusd->services[$environment->cellId()][$service->getWorkload()] = ['kind' => 'website', 'state' => 'running', 'health' => 'healthy', 'revision' => 'r', 'restarts' => 0, 'env' => []];
        $this->em->persist($service);
        $this->em->flush();
        $sid = $service->getId();

        $this->api('GET', "/subscriptions/{$subscription->getId()}", $readonly);
        self::assertSame(200, $this->statusCode());
        $this->api('GET', "/projects/{$project->getId()}", $readonly);
        self::assertSame(200, $this->statusCode());
        foreach ([['GET', "/services/{$sid}/logs"], ['GET', "/services/{$sid}/env"], ['POST', "/services/{$sid}/deployments"], ['POST', "/services/{$sid}/restart"], ['POST', "/environments/{$environment->getId()}/backups"], ['PATCH', "/projects/{$project->getId()}"], ['POST', "/subscriptions/{$subscription->getId()}/projects"]] as [$method, $path]) {
            $this->api($method, $path, $readonly);
            $this->assertProblem(403, 'auth.forbidden', "readonly {$method} {$path}");
        }
        foreach ([['GET', "/services/{$sid}/env"], ['PATCH', "/services/{$sid}/env"], ['POST', "/environments/{$environment->getId()}/backups"], ['GET', "/subscriptions/{$subscription->getId()}/members"], ['PATCH', "/projects/{$project->getId()}"]] as [$method, $path]) {
            $this->api($method, $path, $editor);
            self::assertSame(403, $this->statusCode(), "editor {$method} {$path}");
        }
        $this->api('GET', "/services/{$sid}/logs", $editor);
        self::assertSame(200, $this->statusCode());

        // developers manage projects and environments but neither create nor delete projects, nor move them
        $this->api('PATCH', "/projects/{$project->getId()}", $developer, ['name' => 'Renamed']);
        self::assertSame(200, $this->statusCode());
        foreach ([['POST', "/subscriptions/{$subscription->getId()}/projects"], ['DELETE', "/projects/{$project->getId()}"], ['POST', "/projects/{$project->getId()}/move"], ['POST', "/projects/{$project->getId()}/purge"]] as [$method, $path]) {
            $this->api($method, $path, $developer, ['name' => 'Second', 'nodeId' => 'x']);
            $this->assertProblem(403, 'auth.forbidden', "developer {$method} {$path}");
        }
        // admins create projects but cannot delete them
        $this->api('POST', "/subscriptions/{$subscription->getId()}/projects", $admin, ['name' => 'Second']);
        self::assertSame(202, $this->statusCode());
        $this->api('DELETE', "/projects/{$project->getId()}", $admin);
        self::assertSame(403, $this->statusCode());
        $this->api('DELETE', "/projects/{$project->getId()}", $owner);
        self::assertSame(200, $this->statusCode()); // owners may (plan only here)

        self::assertSame([], array_intersect(['service.logs', 'service.deploy', 'service.manage'], $this->api('GET', "/services/{$sid}", $readonly)['permissions']));
        self::assertContains('service.logs', $this->api('GET', "/services/{$sid}", $editor)['permissions']);
        self::assertContains('service.manage', $this->api('GET', "/services/{$sid}", $owner)['permissions']);
        self::assertContains('project.delete', $this->api('GET', "/projects/{$project->getId()}", $owner)['permissions']);
        self::assertNotContains('project.delete', $this->api('GET', "/projects/{$project->getId()}", $developer)['permissions']);
    }

    public function testCapabilityMapMatchesTheDocumentedMatrix(): void
    {
        self::assertSame(['subscription.read', 'project.read', 'extension.read', 'service.read', 'domain.read', 'backup.read', 'automation.read', 'help.read', 'help.create', 'dns.read', 'certificate.read', 'mail.read', 'waf.read', 'monitor.read', 'php.read'], Capabilities::forRole(Role::Readonly));
        self::assertNotContains('project.delete', Capabilities::forRole(Role::Admin));
        self::assertContains('project.create', Capabilities::forRole(Role::Admin));
        self::assertNotContains('project.create', Capabilities::forRole(Role::Developer));
        self::assertContains('project.manage', Capabilities::forRole(Role::Developer));
        self::assertSame(['project.move'], array_values(array_intersect(['project.move'], Capabilities::forRole(Role::Operator))));
        self::assertNotContains('project.move', Capabilities::forRole(Role::Owner));
        self::assertNotContains('subscription.delete', Capabilities::forRole(Role::Admin));
        self::assertContains('subscription.delete', Capabilities::forRole(Role::Owner));
        self::assertNotContains('subscription.limits', Capabilities::forRole(Role::Owner));
        self::assertContains('ai.consent', Capabilities::forRole(Role::Admin));
        self::assertNotContains('ai.consent', Capabilities::forRole(Role::Developer));
    }
}
