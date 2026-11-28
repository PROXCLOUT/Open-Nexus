<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Environment;
use App\Entity\User;
use App\Security\Role;
use App\Service\WebSettings;
use App\Tests\ApiTestCase;

/** Web server settings and maintenance mode: plan, confirm, route options at the edge, passwords write-only, authorization. */
final class WebSettingsTest extends ApiTestCase
{
    private const PASSWORD = 'Ein-langes-Passwort-1';

    private User $owner;
    private Environment $environment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('owner@example.test');
        $this->environment = $this->environment($this->customer('Demo', $this->owner), 'demo', $this->plan('P', limits: ['maxServices' => 3, 'maxDatabases' => 2]));
    }

    /** @return array<string, mixed> */
    private function site(string $name = 'web'): array
    {
        $job = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => $name, 'kind' => 'website', 'website' => ['runtime' => 'static']]);
        self::assertSame('succeeded', $job['status'], json_encode($job));

        return $this->api('GET', '/services/'.$job['resource']['id'], $this->owner);
    }

    /** @return array<string, mixed> the options of the last route.set */
    private function lastOptions(): array
    {
        $calls = $this->nexusd->callsOf('route.set');
        self::assertNotEmpty($calls);

        return (array) json_decode(json_encode(end($calls)), true);
    }

    public function testDefaultsAreEmptyAndPlanChangesNothing(): void
    {
        $service = $this->site();
        $web = $this->api('GET', "/services/{$service['id']}/web-settings", $this->owner);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['www' => 'none', 'https' => false], $web['redirect']);
        self::assertSame([], $web['access']['users']);
        self::assertFalse($web['maintenance']);
        self::assertTrue($web['ipRulesAvailable']);

        $before = count($this->nexusd->callsOf('route.set'));
        $plan = $this->api('PUT', "/services/{$service['id']}/web-settings", $this->owner, ['redirect' => ['www' => 'to_apex', 'https' => true], 'maxUploadMB' => 64]);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame(['service.web_settings'], [$plan['action']]);
        self::assertSame(['redirect', 'upload'], $plan['changed']);
        self::assertContains('plan.web_settings_no_restart', array_column($plan['steps'], 'key'));
        self::assertSame('none', $this->api('GET', "/services/{$service['id']}/web-settings", $this->owner)['redirect']['www']);
        self::assertCount($before, $this->nexusd->callsOf('route.set'));

        $this->api('PUT', "/services/{$service['id']}/web-settings", $this->owner, []);
        $this->assertProblem(409, 'web_settings.no_change');
    }

    public function testConfirmRoutesTheDomainsWithTheOptionsAndNoRestart(): void
    {
        $service = $this->site();
        $deploys = count($this->nexusd->callsOf('workload.deploy'));
        $job = $this->api('PUT', "/services/{$service['id']}/web-settings", $this->owner, [
            'confirm' => true,
            'redirect' => ['www' => 'to_apex', 'https' => true],
            'errorPages' => ['404' => '/404.html', '500' => null],
            'access' => ['realm' => 'Intern', 'users' => [['name' => 'anna', 'password' => self::PASSWORD]], 'ipAllow' => ['203.0.113.0/24'], 'ipDeny' => ['203.0.113.9']],
            'headers' => ['preset' => 'security', 'custom' => ['X-Robots-Tag' => 'noindex']],
            'cacheStaticSeconds' => 86400,
            'maxUploadMB' => 64,
        ]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame('service.web_settings', $job['type']);
        self::assertCount($deploys, $this->nexusd->callsOf('workload.deploy'));
        self::assertSame([], $this->nexusd->callsOf('workload.restart'));

        $options = $this->lastOptions()['options'];
        self::assertSame(['www' => 'to_apex', 'https' => true], $options['redirect']);
        self::assertSame(['404' => '/404.html'], $options['errorPages']);
        self::assertSame('Intern', $options['basicAuth']['realm']);
        self::assertSame('anna', $options['basicAuth']['users'][0]['name']);
        self::assertStringStartsWith('$2y$', $options['basicAuth']['users'][0]['hash']);
        self::assertTrue(password_verify(self::PASSWORD, $options['basicAuth']['users'][0]['hash']));
        self::assertSame(['203.0.113.0/24'], $options['ipAllow']);
        self::assertSame(['203.0.113.9'], $options['ipDeny']);
        self::assertSame('nosniff', $options['headers']['X-Content-Type-Options']);
        self::assertSame('noindex', $options['headers']['X-Robots-Tag']);
        self::assertSame(86400, $options['staticCacheSeconds']);
        self::assertSame(64, $options['maxBodyMB']);

        // passwords and hashes never come back
        $web = $this->api('GET', "/services/{$service['id']}/web-settings", $this->owner);
        self::assertSame([['name' => 'anna', 'updatedAt' => $web['access']['users'][0]['updatedAt']]], $web['access']['users']);
        foreach ([json_encode($web), json_encode($job), json_encode($this->api('GET', "/services/{$service['id']}", $this->owner))] as $json) {
            self::assertStringNotContainsString(self::PASSWORD, $json);
            self::assertStringNotContainsString('$2y$', $json);
        }
        self::assertSame('security', $web['headers']['preset']);
        self::assertSame('noindex', $web['effectiveHeaders']['X-Robots-Tag']);

        // a user without a new password keeps the old one, a removed user is gone; PATCH of the service keeps the settings
        $this->api('PUT', "/services/{$service['id']}/web-settings", $this->owner, ['confirm' => true, 'access' => ['users' => [['name' => 'anna'], ['name' => 'ben', 'password' => self::PASSWORD.'2']]]]);
        $users = $this->lastOptions()['options']['basicAuth']['users'];
        self::assertSame(['anna', 'ben'], array_column($users, 'name'));
        self::assertTrue(password_verify(self::PASSWORD, $users[0]['hash']));
        $this->api('PATCH', "/services/{$service['id']}", $this->owner, ['website' => ['runtime' => 'static']]);
        self::assertSame(200, $this->statusCode());
        self::assertCount(2, $this->api('GET', "/services/{$service['id']}/web-settings", $this->owner)['access']['users']);

        // everything off: the route is sent without options again
        $job = $this->api('PUT', "/services/{$service['id']}/web-settings", $this->owner, ['confirm' => true, 'redirect' => ['www' => 'none', 'https' => false], 'errorPages' => ['404' => null], 'access' => ['users' => []], 'headers' => ['preset' => 'none', 'custom' => []], 'cacheStaticSeconds' => 0, 'maxUploadMB' => null]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertArrayNotHasKey('options', $this->lastOptions());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function invalid(): array
    {
        return [
            'www value' => [['redirect' => ['www' => 'sideways']]],
            'error page path' => [['errorPages' => ['404' => '../etc/passwd.html']]],
            'error page type' => [['errorPages' => ['404' => 'shell.php']]],
            'new user without password' => [['access' => ['users' => [['name' => 'anna']]]]],
            'short password' => [['access' => ['users' => [['name' => 'anna', 'password' => 'kurz']]]]],
            'user name' => [['access' => ['users' => [['name' => 'a:b', 'password' => 'Ein-langes-Passwort-1']]]]],
            'duplicate user' => [['access' => ['users' => [['name' => 'a', 'password' => 'Ein-langes-Passwort-1'], ['name' => 'a', 'password' => 'Ein-langes-Passwort-1']]]]],
            'ip' => [['access' => ['ipAllow' => ['999.1.1.1']]]],
            'cidr' => [['access' => ['ipDeny' => ['10.0.0.0/40']]]],
            'header name' => [['headers' => ['custom' => ['Bad Name' => 'x']]]],
            'header host' => [['headers' => ['custom' => ['Host' => 'x']]]],
            'header cookie' => [['headers' => ['custom' => ['Set-Cookie' => 'a=b']]]],
            'header nexus' => [['headers' => ['custom' => ['X-Nexus-Debug' => '1']]]],
            'header placeholder' => [['headers' => ['custom' => ['X-A' => '{env.SECRET}']]]],
            'header newline' => [['headers' => ['custom' => ['X-A' => "a\r\nSet-Cookie: x"]]]],
            'preset' => [['headers' => ['preset' => 'everything']]],
            'cache' => [['cacheStaticSeconds' => 12]],
            'upload' => [['maxUploadMB' => 5000]],
            'unknown' => [['redirectz' => []]],
        ];
    }

    /** @param array<string, mixed> $body @dataProvider invalid */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalid')]
    public function testInvalidInputIsRefused(array $body): void
    {
        $service = $this->site();
        $this->api('PUT', "/services/{$service['id']}/web-settings", $this->owner, $body + ['confirm' => true]);
        self::assertSame(422, $this->statusCode(), json_encode($body));
    }

    public function testMaintenanceModeShowsTheMaintenancePageAndLeavesTheServiceRunning(): void
    {
        $service = $this->site();
        $plan = $this->api('PUT', "/services/{$service['id']}/maintenance", $this->owner, ['enabled' => true]);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertContains('plan.maintenance_on', array_column($plan['steps'], 'key'));
        self::assertFalse($this->api('GET', "/services/{$service['id']}/web-settings", $this->owner)['maintenance']);

        $job = $this->api('PUT', "/services/{$service['id']}/maintenance", $this->owner, ['enabled' => true, 'confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame('maintenance', $this->lastOptions()['page']);
        self::assertTrue($this->api('GET', "/services/{$service['id']}/web-settings", $this->owner)['maintenance']);
        self::assertSame('online', $this->api('GET', "/services/{$service['id']}", $this->owner)['status']);
        self::assertSame([], $this->nexusd->callsOf('workload.stop'));

        $this->api('PUT', "/services/{$service['id']}/maintenance", $this->owner, ['enabled' => true]);
        $this->assertProblem(409, 'maintenance.no_change');
        $job = $this->api('PUT', "/services/{$service['id']}/maintenance", $this->owner, ['enabled' => false, 'confirm' => true]);
        self::assertSame('succeeded', $job['status']);
        self::assertArrayNotHasKey('page', $this->lastOptions());
    }

    public function testDatabasesHaveNoWebSettings(): void
    {
        $db = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'main-db', 'kind' => 'database', 'database' => ['engine' => 'postgres', 'version' => '16']]);
        $this->api('GET', '/services/'.$db['resource']['id'].'/web-settings', $this->owner);
        $this->assertProblem(409, 'service.kind_invalid');
        $this->api('PUT', '/services/'.$db['resource']['id'].'/maintenance', $this->owner, ['enabled' => true, 'confirm' => true]);
        $this->assertProblem(409, 'service.kind_invalid');
    }

    public function testAuthorization(): void
    {
        $service = $this->site();
        $reader = $this->user('reader@example.test');
        $this->member($reader, $this->environment->getSubscription(), Role::Readonly);
        $stranger = $this->user('stranger@example.test');
        $this->customer('Other', $stranger);
        $body = ['confirm' => true, 'maxUploadMB' => 8];

        $this->api('GET', "/services/{$service['id']}/web-settings", $reader);
        self::assertSame(200, $this->statusCode(), 'reading is allowed for read-only members');
        $this->api('PUT', "/services/{$service['id']}/web-settings", $reader, $body);
        self::assertSame(403, $this->statusCode());
        $this->api('PUT', "/services/{$service['id']}/maintenance", $reader, ['enabled' => true, 'confirm' => true]);
        self::assertSame(403, $this->statusCode());
        foreach ([['GET', 'web-settings', []], ['PUT', 'web-settings', $body], ['PUT', 'maintenance', ['enabled' => true, 'confirm' => true]]] as [$method, $what, $payload]) {
            $this->api($method, "/services/{$service['id']}/{$what}", $stranger, $payload);
            self::assertSame(404, $this->statusCode(), "other customer: {$method} {$what}");
        }
        self::assertSame('none', $this->api('GET', "/services/{$service['id']}/web-settings", $this->owner)['redirect']['www']);
        self::assertFalse($this->api('GET', "/services/{$service['id']}/web-settings", $this->owner)['maintenance']);
    }

    public function testRouteOptionsInTunnelModeLeaveTheIpListsOut(): void
    {
        $spec = ['web' => ['access' => ['realm' => '', 'users' => [], 'ipAllow' => ['10.0.0.0/8'], 'ipDeny' => ['1.2.3.4']], 'maxUploadMB' => 5]];
        self::assertSame(['ipAllow' => ['10.0.0.0/8'], 'ipDeny' => ['1.2.3.4'], 'maxBodyMB' => 5], WebSettings::routeOptions($spec, false));
        self::assertSame(['maxBodyMB' => 5], WebSettings::routeOptions($spec, true));
        self::assertNull(WebSettings::routeOptions([], false));
    }
}
