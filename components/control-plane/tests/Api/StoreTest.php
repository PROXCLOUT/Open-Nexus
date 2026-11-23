<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Environment;
use App\Entity\User;
use App\Security\Role;
use App\Tests\ApiTestCase;

/** The Store catalog and extensions per project: pinned digest, accepted permissions, never silently more rights, remove = deactivate + retention. */
final class StoreTest extends ApiTestCase
{
    private User $owner;
    private Environment $environment;
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('owner@example.test');
        $this->environment = $this->environment($this->customer('Demo', $this->owner), 'demo');
        $this->path = "/projects/{$this->environment->projectId()}/extensions";
    }

    /** @return array<string, mixed> installed extension */
    private function install(string $item, string $version, array $permissions, array $egress = []): array
    {
        $job = $this->api('POST', $this->path, $this->owner, ['storeItemId' => $item, 'version' => $version, 'acceptPermissions' => $permissions, 'acceptEgress' => $egress, 'confirm' => true]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status']);

        return $this->api('GET', "{$this->path}/{$job['resource']['id']}", $this->owner);
    }

    public function testTheStoreListsTemplatesAndExtensionsWithFilters(): void
    {
        $all = $this->items('/store', $this->owner);
        self::assertGreaterThanOrEqual(10, count($all));
        self::assertSame(['template', 'extension'], array_values(array_unique(array_column($all, 'kind'))));
        self::assertSame(7, count($this->items('/store?kind=template', $this->owner)));
        self::assertSame(['acme.slack-notify'], array_column($this->items('/store?class=connector&trust=verified', $this->owner), 'id'));
        self::assertSame(['wordpress'], array_column($this->items('/store?q=wordpress', $this->owner), 'id'));
        self::assertSame(['monitoring'], array_unique(array_column($this->items('/store?kind=template&category=monitoring', $this->owner), 'category')));
        $wordpress = $this->api('GET', '/store/wordpress', $this->owner);
        self::assertSame(['template', 'official', 1], [$wordpress['kind'], $wordpress['trust'], $wordpress['databases']]);
        self::assertArrayNotHasKey('compose', $wordpress);
        $probe = $this->api('GET', '/store/opennexus.uptime-probe', $this->owner);
        self::assertSame(['declarative', '1.1.0'], [$probe['manifest']['class'], $probe['version']]);
        self::assertMatchesRegularExpression('/^sha256:[0-9a-f]{64}$/', $probe['digest']);
        $this->api('GET', '/store/nope', $this->owner);
        $this->assertProblem(404, 'storeitem.not_found');
        $this->api('GET', '/store');
        self::assertSame(401, $this->statusCode());
    }

    public function testInstallingPinsTheDigestAndNeedsTheExactPermissions(): void
    {
        $body = ['storeItemId' => 'acme.slack-notify', 'acceptPermissions' => ['service.read', 'service.logs'], 'acceptEgress' => ['hooks.slack.com:443']];
        $plan = $this->api('POST', $this->path, $this->owner, $body);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['plan.install_extension', 'plan.extension_permissions', 'plan.extension_egress'], array_column($plan['steps'], 'key'));
        self::assertSame([2, 1], [$plan['steps'][1]['params']['count'], $plan['steps'][2]['params']['count']]);
        self::assertSame([], $this->items($this->path, $this->owner));

        $this->api('POST', $this->path, $this->owner, ['acceptPermissions' => ['service.read']] + $body + ['confirm' => true]);
        $this->assertProblem(422, 'extension.permissions_mismatch');
        $this->api('POST', $this->path, $this->owner, ['acceptEgress' => []] + $body + ['confirm' => true]);
        $this->assertProblem(422, 'extension.permissions_mismatch');
        $this->api('POST', $this->path, $this->owner, ['storeItemId' => 'opennexus.system-agent', 'acceptPermissions' => ['system.read'], 'confirm' => true]);
        $this->assertProblem(422, 'extension.class_not_allowed');
        $this->api('POST', $this->path, $this->owner, ['storeItemId' => 'community.log-export', 'acceptPermissions' => ['service.logs'], 'acceptEgress' => ['logs.example.org:443'], 'confirm' => true]);
        $this->assertProblem(422, 'extension.class_not_allowed'); // community and not declarative: needs strict isolation
        $this->api('POST', $this->path, $this->owner, ['storeItemId' => 'wordpress', 'acceptPermissions' => [], 'confirm' => true]);
        $this->assertProblem(404, 'storeitem.not_found'); // templates are no extensions

        $installed = $this->install('acme.slack-notify', '2.0.0', ['service.read', 'service.logs'], ['hooks.slack.com:443']);
        self::assertSame(['active', '2.0.0', ['service.read', 'service.logs']], [$installed['status'], $installed['version'], $installed['grantedPermissions']]);
        self::assertSame($this->api('GET', '/store/acme.slack-notify', $this->owner)['digest'], $installed['digest'], 'pinned to the digest of the release');
        self::assertNull($installed['updateAvailable']);
        $this->api('POST', $this->path, $this->owner, $body + ['confirm' => true]);
        $this->assertProblem(409, 'extension.exists');
    }

    public function testAnUpdateThatNeedsMoreRightsIsNeverAutomaticAndNeedsConsent(): void
    {
        $old = $this->install('acme.slack-notify', '1.0.0', ['service.read'], ['hooks.slack.com:443']);
        self::assertSame(['2.0.0', true, ['service.logs']], [$old['updateAvailable']['version'], $old['updateAvailable']['permissionsChanged'], $old['updateAvailable']['addedPermissions']]);
        $path = "{$this->path}/{$old['id']}/update";

        $this->api('POST', $path, $this->owner, ['confirm' => true]);
        $this->assertProblem(409, 'extension.permission_change_requires_consent');
        $this->api('POST', $path, $this->owner, ['confirm' => true, 'acceptPermissions' => ['service.read'], 'acceptEgress' => ['hooks.slack.com:443']]);
        $this->assertProblem(409, 'extension.permission_change_requires_consent');
        $plan = $this->api('POST', $path, $this->owner, ['acceptPermissions' => ['service.read', 'service.logs'], 'acceptEgress' => ['hooks.slack.com:443']]);
        self::assertSame(['plan.update_extension', 'plan.extension_permissions_added'], array_column($plan['steps'], 'key'));
        self::assertSame(1, $plan['steps'][1]['params']['count']);
        $this->api('POST', $path, $this->owner, ['confirm' => true, 'acceptPermissions' => ['service.read', 'service.logs'], 'acceptEgress' => ['hooks.slack.com:443']]);
        self::assertSame(202, $this->statusCode());
        $updated = $this->api('GET', "{$this->path}/{$old['id']}", $this->owner);
        self::assertSame(['2.0.0', ['service.read', 'service.logs']], [$updated['version'], $updated['grantedPermissions']]);
        self::assertNotSame($old['digest'], $updated['digest']);
        $this->api('POST', $path, $this->owner, ['confirm' => true]);
        $this->assertProblem(409, 'extension.up_to_date');

        // an update without new rights needs no consent
        $probe = $this->install('opennexus.uptime-probe', '1.0.0', ['service.read']);
        self::assertFalse($probe['updateAvailable']['permissionsChanged']);
        $this->api('POST', "{$this->path}/{$probe['id']}/update", $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame('1.1.0', $this->api('GET', "{$this->path}/{$probe['id']}", $this->owner)['version']);
    }

    public function testRemovingDeactivatesFirstAndKeepsTheDataUntilPurged(): void
    {
        $probe = $this->install('opennexus.uptime-probe', '1.1.0', ['service.read']);
        $one = "{$this->path}/{$probe['id']}";

        $this->api('PATCH', $one, $this->owner, ['enabled' => false]);
        self::assertSame('disabled', $this->api('GET', $one, $this->owner)['status']);
        $this->api('PATCH', $one, $this->owner, ['enabled' => true]);
        self::assertSame('active', $this->api('GET', $one, $this->owner)['status']);

        $this->api('POST', $one.'/purge', $this->owner, ['confirm' => true]);
        $this->assertProblem(409, 'extension.not_removed');
        $plan = $this->api('DELETE', $one, $this->owner);
        self::assertSame(['plan.remove_extension', 'plan.extension_data_retained'], array_column($plan['steps'], 'key'));
        self::assertSame('active', $this->api('GET', $one, $this->owner)['status']);
        $this->api('DELETE', $one, $this->owner, ['confirm' => true]);
        $removed = $this->api('GET', $one, $this->owner);
        self::assertSame('removed', $removed['status']);
        self::assertEqualsWithDelta(time() + 30 * 86400, strtotime($removed['dataRetainedUntil']), 120);
        self::assertContains('extension.removed', array_map(static fn (\App\Entity\Event $e) => $e->getKey(), $this->em->getRepository(\App\Entity\Event::class)->findAll()));

        $this->api('PATCH', $one, $this->owner, ['enabled' => true]); // the way back during retention (N1)
        self::assertSame('active', $this->api('GET', $one, $this->owner)['status']);
        $this->api('DELETE', $one, $this->owner, ['confirm' => true]);
        $plan = $this->api('POST', $one.'/purge', $this->owner);
        self::assertSame(['extension.purge', true], [$plan['action'], $plan['destructive']]);
        $this->api('POST', $one.'/purge', $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        $this->api('GET', $one, $this->owner);
        $this->assertProblem(404, 'extension.not_found');
    }

    public function testOnlyDevelopersManageExtensionsEveryoneReadsThem(): void
    {
        $probe = $this->install('opennexus.uptime-probe', '1.1.0', ['service.read']);
        $readonly = $this->user('ro@example.test');
        $developer = $this->user('dev@example.test');
        $this->member($readonly, $this->environment->getSubscription(), Role::Readonly);
        $this->member($developer, $this->environment->getSubscription(), Role::Developer);

        self::assertCount(1, $this->items($this->path, $readonly));
        $this->api('DELETE', "{$this->path}/{$probe['id']}", $readonly, ['confirm' => true]);
        self::assertSame(403, $this->statusCode());
        $this->api('PATCH', "{$this->path}/{$probe['id']}", $developer, ['enabled' => false]);
        self::assertSame(200, $this->statusCode());
        self::assertSame([], $this->items($this->path.'?status=active', $developer));

        $stranger = $this->user('stranger@example.test');
        $this->environment($this->customer('Stranger', $stranger), 'stranger');
        $this->api('GET', "{$this->path}/{$probe['id']}", $stranger);
        self::assertSame(404, $this->statusCode());
    }
}
