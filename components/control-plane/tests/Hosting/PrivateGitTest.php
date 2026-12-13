<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Entity\Service;
use App\System\Settings\SettingsEngine;

/** ADR-0031: private GitHub repositories via a deploy key. Admin setting AND access switch, key lifecycle, no credentials in URLs. */
final class PrivateGitTest extends HostingTestCase
{
    private const URL = 'https://github.com/acme/secret.git';

    private function env(): string
    {
        return '/environments/'.$this->environment->getId();
    }

    private function adminSetting(bool $on): void
    {
        $engine = static::getContainer()->get(SettingsEngine::class);
        $engine->patch('security', $engine->read('security')['version'], ['privateGit' => ['enabled' => $on]]);
    }

    private function switchFor(bool $on): void
    {
        $this->api('PUT', '/subscriptions/'.$this->subscription->getId().'/access-overrides', $this->operator, ['overrides' => ['privateGit' => $on]]);
        self::assertSame(200, $this->statusCode());
    }

    /** @return array<string, mixed> */
    private function create(string $name = 'api', array $source = [], ?\App\Entity\User $as = null): array
    {
        return $this->api('POST', $this->env().'/services', $as ?? $this->owner, ['name' => $name, 'kind' => 'app', 'app' => [
            'source' => $source + ['type' => 'git', 'url' => self::URL, 'branch' => 'main', 'private' => true], 'port' => 3000, 'runtime' => 'node',
            'node' => ['version' => '22', 'packageManager' => 'npm', 'buildCommand' => 'npm run build', 'startCommand' => 'node server.js'],
        ]]);
    }

    public function testAdminSettingOffBlocksEveryoneIncludingOperators(): void
    {
        $this->switchFor(true);
        $a = $this->api('GET', $this->env().'/private-git', $this->owner);
        self::assertSame([false, false], [$a['enabled'], $a['allowed']]);
        $a = $this->api('GET', $this->env().'/private-git', $this->operator);
        self::assertSame([false, false], [$a['enabled'], $a['allowed']]);

        $this->create();
        $this->assertProblem(403, 'private_git.disabled');
        $this->create('op', [], $this->operator);
        $this->assertProblem(403, 'private_git.disabled');
    }

    public function testSwitchOffBlocksCustomersButNotOperators(): void
    {
        $this->adminSetting(true);
        $a = $this->api('GET', $this->env().'/private-git', $this->owner);
        self::assertSame([true, false], [$a['enabled'], $a['allowed']], 'private_git is off by default for subscriptions');
        $this->create();
        $this->assertProblem(403, 'feature.disabled_for_subscription');
        $a = $this->api('GET', $this->env().'/private-git', $this->operator);
        self::assertSame([true, true], [$a['enabled'], $a['allowed']]);

        $this->switchFor(true);
        $a = $this->api('GET', $this->env().'/private-git', $this->owner);
        self::assertSame([true, true], [$a['enabled'], $a['allowed']]);
    }

    public function testCredentialsInTheUrlAreRefusedAndNormalisationAppliesToPrivateSources(): void
    {
        $this->adminSetting(true);
        $this->switchFor(true);
        $this->create('tok', ['url' => 'https://ghp_secret@github.com/acme/secret.git']);
        $this->assertProblem(422, 'git.url_credentials');
        $this->create('tok2', ['url' => 'https://user:ghp_secret@example.org/r.git', 'private' => false]);
        $this->assertProblem(422, 'git.url_credentials');
        $this->create('other', ['url' => 'https://gitlab.com/acme/secret.git']);
        $this->assertProblem(422, 'git.private_host_unsupported');

        $job = $this->create('scp', ['url' => 'git@github.com:acme/secret.git']);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        $service = $this->em->getRepository(Service::class)->findOneBy(['name' => 'scp']);
        self::assertSame('ssh://git@github.com/acme/secret.git', $service->getSpec()['source']['url']);
        self::assertTrue($service->getSpec()['source']['private']);
    }

    public function testKeyLifecycleAuditAndDeploy(): void
    {
        $this->adminSetting(true);
        $this->switchFor(true);
        $job = $this->create();
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $service = $this->em->getRepository(Service::class)->findOneBy(['name' => 'api']);
        $id = $service->getId();

        $deploy = $this->nexusd->callsOf('workload.deploy')[0];
        self::assertTrue($deploy['source']['private']);
        self::assertSame('ssh://git@github.com/acme/secret.git', $deploy['source']['git']);

        $key = $this->api('GET', '/services/'.$id.'/git-key', $this->owner);
        self::assertSame(200, $this->statusCode(), json_encode($key));
        self::assertStringStartsWith('ssh-ed25519 ', $key['publicKey']);
        self::assertStringStartsWith('SHA256:', $key['fingerprint']);
        self::assertStringNotContainsString('PRIVATE', json_encode($key));
        self::assertSame('SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU', $key['hostKeyFingerprint']);

        $rotated = $this->api('POST', '/services/'.$id.'/git-key/rotate', $this->owner);
        self::assertSame(200, $this->statusCode(), json_encode($rotated));
        self::assertNotSame($key['fingerprint'], $rotated['fingerprint']);

        $ok = $this->api('POST', '/services/'.$id.'/git-key/check', $this->owner);
        self::assertSame([true, null], [$ok['ok'], $ok['code']]);
        $this->nexusd->gitDenied = ['acme/secret'];
        $bad = $this->api('POST', '/services/'.$id.'/git-key/check', $this->owner);
        self::assertSame(200, $this->statusCode());
        self::assertSame([false, 'git.auth_failed'], [$bad['ok'], $bad['code']]);

        $audit = json_encode($this->em->getConnection()->fetchAllAssociative('SELECT * FROM audit_events'));
        foreach (['git_key.created', 'git_key.rotated'] as $a) {
            self::assertStringContainsString($a, $audit);
        }
        self::assertStringNotContainsString('PRIVATE KEY', $audit);

        $this->api('DELETE', '/services/'.$id.'/git-key', $this->owner);
        self::assertSame(204, $this->statusCode());
        self::assertSame([], $this->nexusd->gitKeys);
        $this->em->clear();
        self::assertArrayNotHasKey('private', $this->em->find(Service::class, $id)->getSpec()['source']);
        $this->api('GET', '/services/'.$id.'/git-key', $this->owner);
        $this->assertProblem(409, 'git_key.not_private');
    }

    public function testDeployIsRefusedWhenTheSettingGoesOffAndWhenAUrlHasCredentials(): void
    {
        $this->adminSetting(true);
        $this->switchFor(true);
        $this->create();
        $service = $this->em->getRepository(Service::class)->findOneBy(['name' => 'api']);
        $this->adminSetting(false);
        $before = count($this->nexusd->callsOf('workload.deploy'));
        $r = $this->api('POST', '/services/'.$service->getId().'/restart', $this->owner);
        $this->api('POST', '/services/'.$service->getId().'/deployments', $this->owner, []);
        self::assertCount($before, $this->nexusd->callsOf('workload.deploy'), 'no deploy while the setting is off');

        // a stored URL with credentials (from before ADR-0031) is never stripped silently and never shown in clear text
        $legacy = new Service($this->managed($this->environment->getSubscription() ? $this->environment : $this->environment), 'legacy', 'app', ['runtime' => 'node', 'source' => ['type' => 'git', 'url' => 'https://user:ghp_leak@github.com/acme/r.git', 'branch' => 'main'], 'port' => 80]);
        $this->em->persist($legacy);
        $this->em->flush();
        $view = $this->api('GET', '/services/'.$legacy->getId(), $this->owner);
        self::assertStringNotContainsString('ghp_leak', json_encode($view));
        self::assertSame('https://***@github.com/acme/r.git', $view['app']['source']['url'] ?? null);
    }
}
