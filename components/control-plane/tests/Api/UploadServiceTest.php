<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Environment;
use App\Entity\User;
use App\Hosting\Stream\StreamRelay;
use App\Nexusd\NexusdException;
use App\Tests\ApiTestCase;
use App\Tests\Support\FakeStreamRelay;

/** A Node.js app from an uploaded archive ("ZIP hochladen und los"): create, upload address, look into the archive, deploy, new version, address as PUBLIC_URL. */
final class UploadServiceTest extends ApiTestCase
{
    private User $owner;
    private Environment $environment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('owner@example.test');
        $this->environment = $this->environment($this->customer('Demo', $this->owner), 'demo', $this->plan('P', limits: ['maxServices' => 3]));
    }

    private function relay(): FakeStreamRelay
    {
        $relay = static::getContainer()->get(FakeStreamRelay::class);
        $relay->enabled = true;

        return $relay;
    }

    /** @return array<string, mixed> */
    private function app(array $node = []): array
    {
        $job = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'game', 'kind' => 'app', 'app' => [
            'runtime' => 'node', 'source' => ['type' => 'upload'], 'port' => 3000, 'node' => $node + ['version' => '22'],
        ]]);
        self::assertSame(202, $this->statusCode(), json_encode($job));

        return $this->api('GET', '/services/'.$job['resource']['id'], $this->owner);
    }

    /** @return string the upload id of an archive that was announced */
    private function uploaded(array $service, string $fileName = 'game.zip'): string
    {
        $link = $this->api('POST', "/services/{$service['id']}/upload-link", $this->owner, ['fileName' => $fileName, 'sizeBytes' => 30000]);
        self::assertSame(200, $this->statusCode(), json_encode($link));

        return $link['uploadId'];
    }

    public function testCreatingTheServiceWaitsForTheFirstArchive(): void
    {
        $service = $this->app();

        self::assertSame('provisioning', $service['status']);
        self::assertNull($service['currentDeploymentId']);
        self::assertSame([], $this->nexusd->callsOf('workload.deploy'), 'nothing runs before an archive exists');
        self::assertSame(['type' => 'upload'], $service['app']['source']);
        self::assertSame('22', $service['app']['node']['version']);
        self::assertNull($service['app']['node']['startCommand'], 'empty = detected in the archive');
        self::assertMatchesRegularExpression('#^https://[a-z0-9-]+\.demo\.nexus\.localhost$#', (string) $service['url'], 'the address comes with the service');
    }

    public function testTheUploadAddressAnnouncesOneArchiveAtTheRelay(): void
    {
        $relay = $this->relay();
        $service = $this->app();
        $link = $this->api('POST', "/services/{$service['id']}/upload-link", $this->owner, ['fileName' => 'Game.ZIP', 'sizeBytes' => 30000]);

        self::assertSame(200, $this->statusCode(), json_encode($link));
        self::assertMatchesRegularExpression('/^[a-f0-9]{24}\.zip$/', $link['uploadId']);
        self::assertSame(200 * 1048576, $link['maxBytes']);
        $r = $relay->registered[0];
        self::assertSame([StreamRelay::UPLOAD, 200 * 1048576], [$r['kind'], $r['maxBytes']]);
        self::assertStringEndsWith('/stream/upload/'.$r['token'], $link['url']);
        $prepare = $this->nexusd->callsOf('workload.upload.prepare')[0];
        self::assertSame([$link['uploadId'], 200 * 1048576, 's-'.strtolower($service['id'])], [$prepare['name'], $prepare['maxBytes'], $prepare['service']]);

        $this->api('POST', "/services/{$service['id']}/upload-link", $this->owner, ['fileName' => 'game.rar']);
        $this->assertProblem(422, 'validation.failed');
        $this->api('POST', "/services/{$service['id']}/upload-link", $this->owner, ['fileName' => 'game.zip', 'sizeBytes' => 201 * 1048576]);
        $this->assertProblem(413, 'files.too_large');
    }

    public function testWithoutARelayThereIsNoUpload(): void
    {
        $service = $this->app();
        $this->api('POST', "/services/{$service['id']}/upload-link", $this->owner, ['fileName' => 'game.zip']);
        $this->assertProblem(409, 'files.stream_unavailable');
    }

    public function testOnlyUploadServicesTakeAnUpload(): void
    {
        $job = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'static']]);
        $this->relay();
        $this->api('POST', '/services/'.$job['resource']['id'].'/upload-link', $this->owner, ['fileName' => 'a.zip']);
        $this->assertProblem(409, 'service.kind_invalid');
    }

    public function testInspectShowsTheDetectedStartCommandBeforeTheDeploy(): void
    {
        $this->relay();
        $service = $this->app();
        $id = $this->uploaded($service);
        $info = $this->api('GET', "/services/{$service['id']}/uploads/{$id}", $this->owner);

        self::assertSame(200, $this->statusCode(), json_encode($info));
        self::assertSame(['node', 'apps/server/dist/server.mjs'], $info['start']);
        self::assertSame('node apps/server/dist/server.mjs', $info['startCommand']);
        self::assertSame(['wellKnown', '22', 'game'], [$info['startSource'], $info['nodeHint'], $info['stripPrefix']]);
        self::assertSame([], $this->nexusd->callsOf('workload.deploy'));
        $call = $this->nexusd->callsOf('workload.upload.inspect')[0];
        self::assertSame($id, $call['name']);
        self::assertSame(['maxArchiveBytes' => 200 * 1048576, 'maxUnpackedBytes' => 1073741824, 'maxEntries' => 20000], $call['limits'], 'the plan and the system setting bound the archive');

        $this->nexusd->uploadInspect = ['start' => null, 'startSource' => 'none', 'candidates' => ['a/dist/server.js', 'b/dist/server.js']];
        $info = $this->api('GET', "/services/{$service['id']}/uploads/{$id}", $this->owner);
        self::assertSame([null, null, ['a/dist/server.js', 'b/dist/server.js']], [$info['start'], $info['startCommand'], $info['candidates']]);

        $this->nexusd->uploadError = new NexusdException('files.archive_unsafe', 400);
        $this->api('GET', "/services/{$service['id']}/uploads/{$id}", $this->owner);
        $this->assertProblem(422, 'files.archive_unsafe');
        $this->nexusd->uploadError = new NexusdException('upload.not_found', 404);
        $this->api('GET', "/services/{$service['id']}/uploads/{$id}", $this->owner);
        $this->assertProblem(404, 'upload.not_found');
        $this->api('GET', "/services/{$service['id']}/uploads/not-an-id", $this->owner);
        $this->assertProblem(422, 'validation.failed');
    }

    public function testDeployNamesTheArchiveAndSetsTheEnvironmentOfThePlatform(): void
    {
        $this->relay();
        $service = $this->app(['startCommand' => 'node apps/server/dist/server.mjs']);
        $this->api('PATCH', "/services/{$service['id']}/env", $this->owner, ['set' => [['key' => 'GAME_MODE', 'value' => 'fast']]]);
        $id = $this->uploaded($service);
        $job = $this->api('POST', "/services/{$service['id']}/deployments", $this->owner, ['uploadId' => $id]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status'], json_encode($job));

        $deploy = $this->nexusd->callsOf('workload.deploy')[0];
        self::assertSame(['app', 'node', 3000], [$deploy['kind'], $deploy['runtime'], $deploy['port']]);
        self::assertSame(['upload' => ['name' => $id, 'limits' => ['maxArchiveBytes' => 200 * 1048576, 'maxUnpackedBytes' => 1073741824, 'maxEntries' => 20000]]], $deploy['source']);
        self::assertSame(['node', 'apps/server/dist/server.mjs'], $deploy['node']['startCommand']);
        self::assertSame([], $deploy['node']['installCommand'], 'a prebuilt app is not installed by the control plane');
        self::assertSame('22', $deploy['node']['version']);
        $url = 'https://'.parse_url($this->api('GET', '/services/'.$service['id'], $this->owner)['url'], PHP_URL_HOST);
        self::assertEquals((object) ['GAME_MODE' => 'fast', 'PUBLIC_URL' => $url, 'TRUST_PROXY' => '1'], (object) $deploy['env'], 'PORT is set by nexusd, the other two by the platform');
        self::assertSame([], $this->nexusd->callsOf('build.run'), 'no build for an archive');
        self::assertSame([], $this->nexusd->callsOf('runtime.install'), 'nexusd installs Node.js itself while deploying');

        $after = $this->api('GET', '/services/'.$service['id'], $this->owner);
        self::assertSame('online', $after['status']);
        $deployments = $this->items("/services/{$service['id']}/deployments", $this->owner);
        self::assertSame('upload:'.$id, $deployments[0]['ref']);
    }

    public function testANewArchiveIsANewDeploymentAndTheDigestTravels(): void
    {
        $this->relay();
        $service = $this->app();
        $first = $this->uploaded($service);
        $this->api('POST', "/services/{$service['id']}/deployments", $this->owner, ['uploadId' => $first]);
        $second = $this->uploaded($service, 'v2.tar.gz');
        self::assertStringEndsWith('.tar.gz', $second);
        $sha = str_repeat('ab', 32);
        $job = $this->api('POST', "/services/{$service['id']}/deployments", $this->owner, ['uploadId' => $second, 'sha256' => $sha]);
        self::assertSame('succeeded', $job['status'], json_encode($job));

        $deploys = $this->nexusd->callsOf('workload.deploy');
        self::assertCount(2, $deploys);
        self::assertSame([$second, $sha], [$deploys[1]['source']['upload']['name'], $deploys[1]['source']['upload']['sha256']]);
        self::assertCount(2, $this->items("/services/{$service['id']}/deployments", $this->owner));
    }

    public function testADeploymentOfAnUploadServiceNeedsTheArchiveAndNoGitRef(): void
    {
        $service = $this->app();
        $this->api('POST', "/services/{$service['id']}/deployments", $this->owner, []);
        $this->assertProblem(422, 'validation.failed');
        $this->api('POST', "/services/{$service['id']}/deployments", $this->owner, ['uploadId' => 'x']);
        $this->assertProblem(422, 'validation.failed');
        $this->api('POST', "/services/{$service['id']}/deployments", $this->owner, ['uploadId' => str_repeat('a', 24).'.zip', 'ref' => 'main']);
        $this->assertProblem(422, 'validation.failed');
    }

    public function testTheVariablesOfThePlatformCannotBeOverridden(): void
    {
        $service = $this->app();
        foreach (['PORT', 'PUBLIC_URL', 'TRUST_PROXY'] as $key) {
            $this->api('PATCH', "/services/{$service['id']}/env", $this->owner, ['set' => [['key' => $key, 'value' => 'x']]]);
            $this->assertProblem(422, 'env.platform_managed');
        }
        $effective = $this->api('GET', "/services/{$service['id']}/env/effective", $this->owner);
        $rows = array_column($effective['items'] ?? $effective, null, 'key');
        self::assertSame(['system', 'system', 'system'], [$rows['PORT']['source'], $rows['PUBLIC_URL']['source'], $rows['TRUST_PROXY']['source']], 'shown read-only');
        self::assertSame(['3000', '1'], [$rows['PORT']['value'], $rows['TRUST_PROXY']['value']]);
        self::assertStringStartsWith('https://', (string) $rows['PUBLIC_URL']['value']);
    }

    public function testStartCommandAndInstallCommandAreValidated(): void
    {
        foreach ([['startCommand' => 'sh -c ls'], ['startCommand' => 'node a.js; rm x'], ['installCommand' => 'npm ci'], ['version' => '18'], ['version' => '99']] as $node) {
            $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'bad', 'kind' => 'app', 'app' => ['runtime' => 'node', 'source' => ['type' => 'upload'], 'port' => 3000, 'node' => $node]]);
            self::assertSame(422, $this->statusCode(), json_encode($node));
        }
        $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'bad', 'kind' => 'app', 'app' => ['runtime' => 'container', 'source' => ['type' => 'upload'], 'port' => 3000]]);
        self::assertSame(422, $this->statusCode());
    }

    public function testAGitServiceTakesNoUploadId(): void
    {
        $job = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'git', 'kind' => 'app', 'app' => ['source' => ['type' => 'git', 'url' => 'https://github.com/example/app.git'], 'port' => 3000]]);
        $this->api('POST', '/services/'.$job['resource']['id'].'/deployments', $this->owner, ['uploadId' => str_repeat('a', 24).'.zip']);
        $this->assertProblem(422, 'validation.failed');
    }

    public function testAnOwnDomainBecomesPublicUrlAndTheAppRestartsWithIt(): void
    {
        $this->relay();
        $service = $this->app();
        $this->api('POST', "/services/{$service['id']}/deployments", $this->owner, ['uploadId' => $this->uploaded($service)]);
        self::assertSame([], $this->nexusd->callsOf('workload.restart'));

        $domain = $this->api('POST', "/environments/{$this->environment->getId()}/domains", $this->owner, ['hostname' => 'spiel.example.com', 'serviceId' => $service['id']]);
        static::getContainer()->get(\App\Tests\Support\FakeDnsResolver::class)->records['_opennexus-challenge.spiel.example.com'] = [$domain['verification']['txtValue']];
        $this->api('POST', "/domains/{$domain['id']}/verify", $this->owner);

        $restart = $this->nexusd->callsOf('workload.restart');
        self::assertNotSame([], $restart, 'the app follows its primary address');
        self::assertSame('https://spiel.example.com', ((array) $restart[array_key_last($restart)]['env'])['PUBLIC_URL']);
        self::assertSame('1', ((array) $restart[array_key_last($restart)]['env'])['TRUST_PROXY']);
        $count = count($restart);
        $this->api('POST', "/environments/{$this->environment->getId()}/domains", $this->owner, ['hostname' => 'other.example.com', 'serviceId' => $service['id']]);
        self::assertCount($count, $this->nexusd->callsOf('workload.restart'), 'an unverified domain changes nothing');
    }
}
