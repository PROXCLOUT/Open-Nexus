<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Entity\Isolation;
use App\Entity\Service;
use App\Nexusd\NexusdException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Container services from curated store templates (ADR-0028, phase 3): validation of the `image` source, operator-only curation, the registry
 * allowlist, the install flow (plan, quota, tier), logs as data, and the terminal into the instance. The digests here are synthetic test values.
 */
final class ImageServiceTest extends HostingTestCase
{
    private const DIGEST = 'sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();
        \App\Tests\Support\FakeNexusd::$actorProbe = static fn (): string => static::getContainer()->get(\App\Nexusd\Actor::class)->current();
    }

    protected function tearDown(): void
    {
        \App\Tests\Support\FakeNexusd::$actorProbe = null;
        parent::tearDown();
    }

    /** @return array<string, mixed> a valid image source (the Crafty shape of contracts/entwurf-container-workloads.md) */
    private static function source(array $override = []): array
    {
        return $override + [
            'type' => 'image',
            'image' => ['name' => 'registry.gitlab.com/crafty-controller/crafty-4', 'tag' => 'latest', 'digest' => self::DIGEST, 'trust' => 'community'],
            'tlsInsecureInternal' => true,
            'ports' => [
                ['name' => 'panel', 'proto' => 'tcp', 'containerPort' => 8443, 'public' => false, 'upstream' => 'https'],
                ['name' => 'game', 'proto' => 'tcp', 'containerPort' => 25565, 'public' => true, 'publicPort' => 25565],
            ],
            'volumes' => [['name' => 'servers', 'path' => '/crafty/servers', 'sizeGB' => 2], ['name' => 'config', 'path' => '/crafty/app/config', 'sizeGB' => 1]],
            'env' => ['TZ' => ['input' => 'TZ', 'default' => 'Europe/Berlin']],
            'resources' => ['memoryMB' => 256, 'diskGB' => 2, 'cpu' => 0.5],
            'network' => ['egress' => ['piston-meta.mojang.com:443', 'api.papermc.io:443']],
            'healthCheck' => ['tcp' => 8443],
        ];
    }

    /** @return array<string, mixed> */
    private function body(array $source = [], array $extra = [], string $slug = 'crafty'): array
    {
        return $extra + [
            'slug' => $slug, 'name' => 'Crafty Controller', 'kind' => 'template', 'category' => 'other', 'visibility' => ['mode' => 'all', 'planIds' => []],
            'source' => self::source($source), 'scripts' => [],
            'inputs' => [['key' => 'TZ', 'type' => 'text', 'label' => 'Zeitzone', 'required' => false, 'default' => 'Europe/Berlin']],
        ];
    }

    /** @return array<string, mixed> the published template */
    private function publish(array $source = []): array
    {
        $item = $this->api('POST', '/system/store/items', $this->operator, $this->body($source));
        self::assertSame(201, $this->statusCode(), json_encode($item));
        $plan = $this->api('POST', "/system/store/items/{$item['id']}/publish", $this->operator, []);
        self::assertContains('plan.store_publish_image', array_column($plan['steps'], 'key'), 'the operator sees the image before it is published');
        self::assertContains('plan.store_publish_image_community', array_column($plan['steps'], 'key'));
        $this->api('POST', "/system/store/items/{$item['id']}/publish", $this->operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());

        return $item;
    }

    /** @return array<string, mixed> */
    private function install(array $inputs = [], bool $confirm = true, string $name = 'crafty'): array
    {
        return $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, [
            'name' => $name, 'kind' => 'catalog', 'confirm' => $confirm, 'catalog' => ['catalogId' => 'local.crafty', 'inputs' => $inputs],
        ]);
    }

    /** Cell and plan: the test plan gives the whole 1 CPU / 1024 MB / 10 GB to the cell, so room for services means a smaller explicit cell. */
    private function makeRoom(): void
    {
        $this->managed($this->environment)->update($this->environment->getName(), null, ['cpu' => 0.25, 'memoryMB' => 256, 'diskGB' => 2]);
        $this->em->flush();
    }

    // ───────── store: validation ─────────

    public function testValidTemplateIsStoredAndShownToCustomersWithItsPinnedImage(): void
    {
        $item = $this->publish();
        $catalog = $this->api('GET', '/store/'.$item['id'], $this->owner);
        self::assertSame(200, $this->statusCode(), json_encode($catalog));
        self::assertSame(self::DIGEST, $catalog['source']['image']['digest']);
        self::assertSame(256, $catalog['minResources']['memoryMB']);
        self::assertEquals(['TZ' => ['input' => 'TZ']], (array) $catalog['source']['env'], 'fixed values of the operator are not shown');
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidSources(): iterable
    {
        yield 'no digest' => [['image' => ['name' => 'ghcr.io/x/y', 'tag' => 'latest']], 'platform.image_unpinned'];
        yield 'empty digest' => [['image' => ['name' => 'ghcr.io/x/y', 'digest' => '']], 'platform.image_unpinned'];
        yield 'md5 digest' => [['image' => ['name' => 'ghcr.io/x/y', 'digest' => 'md5:abc']], 'validation.failed'];
        yield 'short digest' => [['image' => ['name' => 'ghcr.io/x/y', 'digest' => 'sha256:abc']], 'validation.failed'];
        yield 'upper-case digest' => [['image' => ['name' => 'ghcr.io/x/y', 'digest' => 'sha256:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA']], 'validation.failed'];
        yield 'registry not allowed' => [['image' => ['name' => 'evil.example/x/y', 'digest' => self::DIGEST]], 'image.registry_forbidden'];
        yield 'registry with port' => [['image' => ['name' => 'ghcr.io:5000/x/y', 'digest' => self::DIGEST]], 'image.registry_forbidden'];
        yield 'localhost registry' => [['image' => ['name' => 'localhost/x', 'digest' => self::DIGEST]], 'image.registry_forbidden'];
        yield 'tag inside the name' => [['image' => ['name' => 'ghcr.io/x/y:latest', 'digest' => self::DIGEST]], 'validation.failed'];
        yield 'upper-case name' => [['image' => ['name' => 'ghcr.io/X/Y', 'digest' => self::DIGEST]], 'validation.failed'];
        yield 'entrypoint override' => [['entrypoint' => ['/bin/sh']], 'validation.failed'];
        yield 'command override' => [['command' => ['sh', '-c', 'x']], 'validation.failed'];
        yield 'credentials' => [['credentialRef' => 'secret'], 'validation.failed'];
        yield 'host mount' => [['mounts' => [['host' => '/etc', 'path' => '/x']]], 'validation.failed'];
        yield 'volume without size' => [['volumes' => [['name' => 'a', 'path' => '/data']]], 'container.volume_invalid'];
        yield 'volume size 0' => [['volumes' => [['name' => 'a', 'path' => '/data', 'sizeGB' => 0]]], 'container.volume_invalid'];
        yield 'volume path relative' => [['volumes' => [['name' => 'a', 'path' => 'data', 'sizeGB' => 1]]], 'container.volume_invalid'];
        yield 'volume path with ..' => [['volumes' => [['name' => 'a', 'path' => '/data/../etc', 'sizeGB' => 1]]], 'container.volume_invalid'];
        yield 'volume path with //' => [['volumes' => [['name' => 'a', 'path' => '/data//x', 'sizeGB' => 1]]], 'container.volume_invalid'];
        yield 'volume path trailing slash' => [['volumes' => [['name' => 'a', 'path' => '/data/', 'sizeGB' => 1]]], 'container.volume_invalid'];
        yield 'volume path root' => [['volumes' => [['name' => 'a', 'path' => '/', 'sizeGB' => 1]]], 'container.volume_invalid'];
        yield 'volume under /proc' => [['volumes' => [['name' => 'a', 'path' => '/proc/x', 'sizeGB' => 1]]], 'container.volume_invalid'];
        yield 'volume /sys' => [['volumes' => [['name' => 'a', 'path' => '/sys', 'sizeGB' => 1]]], 'container.volume_invalid'];
        yield 'volume under /dev' => [['volumes' => [['name' => 'a', 'path' => '/dev/shm', 'sizeGB' => 1]]], 'container.volume_invalid'];
        yield 'volume under /run' => [['volumes' => [['name' => 'a', 'path' => '/run/x', 'sizeGB' => 1]]], 'container.volume_invalid'];
        yield 'volume overlap' => [['volumes' => [['name' => 'a', 'path' => '/data', 'sizeGB' => 1], ['name' => 'b', 'path' => '/data/sub', 'sizeGB' => 1]]], 'container.volume_invalid'];
        yield 'volume duplicate mount' => [['volumes' => [['name' => 'a', 'path' => '/data', 'sizeGB' => 1], ['name' => 'b', 'path' => '/data', 'sizeGB' => 1]]], 'container.volume_invalid'];
        yield 'volume duplicate name' => [['volumes' => [['name' => 'a', 'path' => '/d1', 'sizeGB' => 1], ['name' => 'a', 'path' => '/d2', 'sizeGB' => 1]]], 'container.volume_invalid'];
        yield 'volume host source' => [['volumes' => [['name' => 'a', 'path' => '/d1', 'sizeGB' => 1, 'source' => '/etc']]], 'container.volume_invalid'];
        yield 'env lower case' => [['env' => ['tz' => ['default' => 'x']]], 'validation.failed'];
        yield 'env PATH' => [['env' => ['PATH' => ['default' => '/x']]], 'validation.failed'];
        yield 'env LD_PRELOAD' => [['env' => ['LD_PRELOAD' => ['default' => '/x']]], 'validation.failed'];
        yield 'env value with newline' => [['env' => ['A' => ['default' => "a\nb"]]], 'validation.failed'];
        yield 'env value with NUL' => [['env' => ['A' => ['default' => "a\0b"]]], 'validation.failed'];
        yield 'env without input or default' => [['env' => ['A' => []]], 'validation.failed'];
        yield 'env of an unknown input' => [['env' => ['A' => ['input' => 'NOPE']]], 'validation.failed'];
        yield 'egress wildcard' => [['network' => ['egress' => ['*.adoptium.net:443']]], 'validation.failed'];
        yield 'egress port range' => [['network' => ['egress' => ['example.org:1000-2000']]], 'validation.failed'];
        yield 'egress port 25' => [['network' => ['egress' => ['mail.example.org:25']]], 'storeitem.script_invalid'];
        yield 'egress private' => [['network' => ['egress' => ['10.0.0.5:443']]], 'storeitem.script_invalid'];
        yield 'egress internal name' => [['network' => ['egress' => ['db.internal:443']]], 'storeitem.script_invalid'];
        yield 'egress without port' => [['network' => ['egress' => ['example.org']]], 'validation.failed'];
        yield 'network with more' => [['network' => ['egress' => [], 'mode' => 'default']], 'validation.failed'];
        yield 'public port reserved' => [['ports' => [['name' => 'p', 'proto' => 'tcp', 'containerPort' => 80, 'public' => true, 'publicPort' => 22]]], 'ports.forbidden'];
        yield 'public port below 1024' => [['ports' => [['name' => 'p', 'proto' => 'tcp', 'containerPort' => 80, 'public' => true, 'publicPort' => 80]]], 'ports.forbidden'];
        yield 'port typed wrong' => [['ports' => [['name' => 'p', 'proto' => 'sctp', 'containerPort' => 80, 'public' => false]]], 'validation.failed'];
        yield 'port without public flag' => [['ports' => [['name' => 'p', 'proto' => 'tcp', 'containerPort' => 80]]], 'validation.failed'];
        yield 'port single and range' => [['ports' => [['name' => 'p', 'proto' => 'udp', 'containerPort' => 80, 'containerPortFrom' => 80, 'containerPortTo' => 90, 'public' => false]]], 'validation.failed'];
        yield 'port range reversed' => [['ports' => [['name' => 'p', 'proto' => 'udp', 'containerPortFrom' => 90, 'containerPortTo' => 80, 'public' => false]]], 'validation.failed'];
        yield 'port range without end' => [['ports' => [['name' => 'p', 'proto' => 'udp', 'containerPortFrom' => 90, 'public' => false]]], 'validation.failed'];
        yield 'public range of another size' => [['ports' => [['name' => 'p', 'proto' => 'udp', 'containerPortFrom' => 3000, 'containerPortTo' => 3003, 'public' => true, 'publicPortFrom' => 30000, 'publicPortTo' => 30001]]], 'validation.failed'];
        yield 'private port with public number' => [['ports' => [['name' => 'p', 'proto' => 'tcp', 'containerPort' => 80, 'public' => false, 'publicPort' => 25565]]], 'validation.failed'];
        yield 'public port as panel' => [['ports' => [['name' => 'p', 'proto' => 'tcp', 'containerPort' => 80, 'public' => true, 'publicPort' => 25565, 'upstream' => 'http']]], 'validation.failed'];
        yield 'two panel ports' => [['ports' => [['name' => 'a', 'proto' => 'tcp', 'containerPort' => 80, 'public' => false, 'upstream' => 'http'], ['name' => 'b', 'proto' => 'tcp', 'containerPort' => 81, 'public' => false, 'upstream' => 'http']], 'tlsInsecureInternal' => false], 'validation.failed'];
        yield 'duplicate port name' => [['ports' => [['name' => 'a', 'proto' => 'tcp', 'containerPort' => 80, 'public' => false], ['name' => 'a', 'proto' => 'tcp', 'containerPort' => 81, 'public' => false]]], 'validation.failed'];
        yield 'insecure tls without an https panel' => [['tlsInsecureInternal' => true, 'ports' => [['name' => 'a', 'proto' => 'tcp', 'containerPort' => 80, 'public' => false, 'upstream' => 'http']]], 'validation.failed'];
        yield 'health check on an undeclared port' => [['healthCheck' => ['tcp' => 9999]], 'validation.failed'];
        yield 'health check path without slash' => [['healthCheck' => ['path' => 'x']], 'validation.failed'];
        yield 'memory without limit' => [['resources' => ['diskGB' => 2, 'cpu' => 1]], 'validation.failed'];
        yield 'cpu 0' => [['resources' => ['memoryMB' => 256, 'diskGB' => 2, 'cpu' => 0]], 'validation.failed'];
        yield 'trust of another kind' => [['image' => ['name' => 'ghcr.io/x/y', 'digest' => self::DIGEST, 'trust' => 'trusted']], 'validation.failed'];
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('invalidSources')]
    public function testInvalidImageSourceIsRefusedWhenSaved(array $override, string $code): void
    {
        $source = $override;
        // the env of an unknown input only fails against the inputs of the entry
        $this->api('POST', '/system/store/items', $this->operator, $this->body($source));
        self::assertContains($this->statusCode(), [422], json_encode($override));
        self::assertSame($code, $this->problemCode(), json_encode($override));
    }

    public function testImageSourceNeedsATemplateAndCarriesNoScriptAndNoStack(): void
    {
        $this->api('POST', '/system/store/items', $this->operator, $this->body([], ['kind' => 'extension']));
        self::assertSame(422, $this->statusCode());
        $this->api('POST', '/system/store/items', $this->operator, $this->body([], ['scripts' => ['install' => "echo hi\n"]]));
        self::assertSame(422, $this->statusCode());
        $this->api('POST', '/system/store/items', $this->operator, $this->body([], ['stack' => ['website' => ['documentRoot' => '.', 'php' => ['version' => '8.4', 'extensions' => []]], 'requires' => []]]));
        self::assertSame(422, $this->statusCode());
    }

    public function testOnlyOperatorsCreateOrEditImageTemplates(): void
    {
        $this->api('POST', '/system/store/items', $this->owner, $this->body());
        self::assertSame(403, $this->statusCode());
        $item = $this->api('POST', '/system/store/items', $this->operator, $this->body());
        $this->api('PATCH', "/system/store/items/{$item['id']}", $this->owner, ['source' => self::source()]);
        self::assertSame(403, $this->statusCode());
        $this->api('POST', '/system/store/items/import', $this->owner, ['format' => 'opennexus-store-item', 'formatVersion' => 1, 'source' => ['id' => 'local.x1', 'version' => '1.0.0'], 'item' => ['name' => 'X', 'kind' => 'template', 'source' => self::source()]]);
        self::assertSame(403, $this->statusCode());
    }

    public function testChangedAllowlistStopsPublishingAndInstalling(): void
    {
        $item = $this->api('POST', '/system/store/items', $this->operator, $this->body());
        $this->api('PUT', '/system/store/sources/registries', $this->operator, ['registries' => [['host' => 'ghcr.io', 'allowed' => true]]]);
        self::assertSame(200, $this->statusCode());
        $this->api('POST', "/system/store/items/{$item['id']}/publish", $this->operator, []);
        self::assertSame([422, 'image.registry_forbidden'], [$this->statusCode(), $this->problemCode()]);

        // published before the change: installing checks again
        $this->api('PUT', '/system/store/sources/registries', $this->operator, ['registries' => [['host' => 'registry.gitlab.com', 'allowed' => true]]]);
        $this->api('POST', "/system/store/items/{$item['id']}/publish", $this->operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        $this->makeRoom();
        $this->api('PUT', '/system/store/sources/registries', $this->operator, ['registries' => [['host' => 'registry.gitlab.com', 'allowed' => false]]]);
        $this->install();
        self::assertSame([422, 'image.registry_forbidden'], [$this->statusCode(), $this->problemCode()]);
        self::assertSame([], $this->nexusd->callsOf('workload.deploy'));
    }

    // ───────── registries ─────────

    public function testRegistryAllowlistDefaultsAndIsOperatorOnly(): void
    {
        $list = $this->api('GET', '/system/store/sources/registries', $this->operator);
        self::assertSame(200, $this->statusCode(), json_encode($list));
        self::assertSame(['docker.io', 'ghcr.io', 'registry.gitlab.com', 'quay.io'], array_column($list['registries'], 'host'));
        self::assertSame([true, true, true, true], array_column($list['registries'], 'allowed'));

        $this->api('GET', '/system/store/sources/registries', $this->owner);
        self::assertSame(403, $this->statusCode());
        $this->api('PUT', '/system/store/sources/registries', $this->owner, ['registries' => []]);
        self::assertSame(403, $this->statusCode());

        $saved = $this->api('PUT', '/system/store/sources/registries', $this->operator, ['registries' => [['host' => 'GHCR.io', 'allowed' => true], ['host' => 'quay.io', 'allowed' => false]]]);
        self::assertSame([200, [['host' => 'ghcr.io', 'allowed' => true], ['host' => 'quay.io', 'allowed' => false]]], [$this->statusCode(), $saved['registries']]);
        self::assertSame($saved, $this->api('GET', '/system/store/sources/registries', $this->operator));
        $audit = $this->api('GET', '/system/audit?action=store.source.updated', $this->operator);
        self::assertNotEmpty($audit['items']);
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidRegistries(): iterable
    {
        yield 'scheme' => ['https://ghcr.io'];
        yield 'path' => ['ghcr.io/x'];
        yield 'port' => ['ghcr.io:5000'];
        yield 'credentials' => ['user:pw@ghcr.io'];
        yield 'ip address' => ['203.0.113.7'];
        yield 'private ip' => ['10.0.0.1'];
        yield 'internal name' => ['registry.internal'];
        yield 'localhost' => ['localhost'];
        yield 'no dot' => ['registry'];
        yield 'space' => ['ghcr .io'];
    }

    #[DataProvider('invalidRegistries')]
    public function testInvalidRegistryHostIsRefused(string $host): void
    {
        $this->api('PUT', '/system/store/sources/registries', $this->operator, ['registries' => [['host' => $host, 'allowed' => true]]]);
        self::assertSame([422, 'validation.failed'], [$this->statusCode(), $this->problemCode()]);
    }

    public function testRegistryListHasNoCredentialsAndIsBounded(): void
    {
        $this->api('PUT', '/system/store/sources/registries', $this->operator, ['registries' => [['host' => 'ghcr.io', 'allowed' => true, 'credentialRef' => 'x']]]);
        self::assertSame(200, $this->statusCode()); // an unknown field is ignored, never stored
        self::assertSame([['host' => 'ghcr.io', 'allowed' => true]], $this->api('GET', '/system/store/sources/registries', $this->operator)['registries']);
        $this->api('PUT', '/system/store/sources/registries', $this->operator, ['registries' => array_map(static fn (int $i) => ['host' => "r{$i}.example.org", 'allowed' => true], range(1, 51))]);
        self::assertSame(422, $this->statusCode());
        $this->api('PUT', '/system/store/sources/registries', $this->operator, ['registries' => [['host' => 'ghcr.io', 'allowed' => true], ['host' => 'ghcr.io', 'allowed' => false]]]);
        self::assertSame(422, $this->statusCode());
        $this->api('PUT', '/system/store/sources/registries', $this->operator, ['registries' => [], 'extra' => 1]);
        self::assertSame(422, $this->statusCode());
    }

    public function testRegistriesRouteWinsOverTheSourceIdRoute(): void
    {
        self::bootKernel();
        $router = self::getContainer()->get('router');
        foreach (['GET' => 'getStoreRegistries', 'PUT' => 'setStoreRegistries'] as $method => $operation) {
            $router->getContext()->setMethod($method);
            self::assertSame($operation, $router->match('/api/v1/system/store/sources/registries')['_route'], 'a fixed path must not be taken for {storeSourceId}');
        }
        $router->getContext()->setMethod('GET');
        self::assertSame(['getStoreSource', 'abc'], [$router->match('/api/v1/system/store/sources/abc')['_route'], $router->match('/api/v1/system/store/sources/abc')['storeSourceId']]);
        $router->getContext()->setMethod('POST');
        self::assertSame('syncStoreSource', $router->match('/api/v1/system/store/sources/registries/sync')['_route'], 'only the exact path is the allowlist');
    }

    // ───────── resolve ─────────

    public function testResolveIsOperatorOnlyAndShowsMetadataAsData(): void
    {
        $info = $this->api('POST', '/images/resolve', $this->operator, ['name' => 'registry.gitlab.com/crafty-controller/crafty-4', 'tag' => 'latest']);
        self::assertSame(200, $this->statusCode(), json_encode($info));
        self::assertMatchesRegularExpression('/^sha256:[0-9a-f]{64}$/', $info['digest']);
        self::assertSame(['registry.gitlab.com', 'community', ['8443/tcp', '25565/tcp']], [$info['registry'], $info['trust'], $info['exposedPorts']]);
        self::assertSame(['name', 'digest', 'registry', 'os', 'arch', 'entrypoint', 'cmd', 'user', 'exposedPorts', 'volumes', 'sizeBytes', 'layerCount', 'trust'], array_keys($info));
        self::assertSame(['name' => 'registry.gitlab.com/crafty-controller/crafty-4', 'tag' => 'latest'], $this->nexusd->callsOf('image.resolve')[0]);

        $audit = $this->api('GET', '/system/audit?action=image.resolved', $this->operator);
        self::assertSame($info['digest'], $audit['items'][0]['metadata']['digest'] ?? null);
        self::assertStringNotContainsString('entrypoint', json_encode($audit['items'][0]));

        $this->api('POST', '/images/resolve', $this->owner, ['name' => 'ghcr.io/x/y', 'tag' => 'latest']);
        self::assertSame([403, 'image.operator_only'], [$this->statusCode(), $this->problemCode()], 'a customer gets the contract code, not auth.forbidden');
        self::assertCount(1, $this->nexusd->callsOf('image.resolve'));
    }

    public function testHostileImageMetadataIsCutAndStrippedBeforeItReachesThePage(): void
    {
        $this->nexusd->imageInfo = [
            'entrypoint' => ["</script><img src=x onerror=alert(1)>\x1b[31m\x00", ...array_fill(0, 100, 'x')], 'user' => str_repeat('u', 1000), 'trust' => 'definitely-official',
            'exposedPorts' => [['nested' => 'array'], '8443/tcp'], 'sizeBytes' => -5, 'secretNotInTheContract' => 'x', 'env' => ['TOKEN=abc'],
        ];
        $info = $this->api('POST', '/images/resolve', $this->operator, ['name' => 'ghcr.io/x/y', 'digest' => self::DIGEST]);
        self::assertSame(200, $this->statusCode());
        self::assertSame("</script><img src=x onerror=alert(1)>[31m", $info['entrypoint'][0], 'markup stays text (the page escapes it), control characters are gone');
        self::assertCount(32, $info['entrypoint']);
        self::assertSame(128, strlen($info['user']));
        self::assertSame(['community', ['8443/tcp'], 0], [$info['trust'], $info['exposedPorts'], $info['sizeBytes']], 'an unknown trust level is never better than community');
        self::assertArrayNotHasKey('env', $info);
        self::assertArrayNotHasKey('secretNotInTheContract', $info);
    }

    public function testResolveRefusesWhatIsNotAnImageOrNotAllowed(): void
    {
        $this->api('POST', '/images/resolve', $this->operator, ['name' => 'evil.example/x', 'tag' => 'latest']);
        self::assertSame([422, 'image.registry_forbidden'], [$this->statusCode(), $this->problemCode()]);
        $this->api('POST', '/images/resolve', $this->operator, ['name' => 'ghcr.io/x/y']);
        self::assertSame(422, $this->statusCode());
        $this->api('POST', '/images/resolve', $this->operator, ['name' => 'ghcr.io/x/y', 'tag' => 'a', 'digest' => self::DIGEST]);
        self::assertSame(422, $this->statusCode());
        $this->api('POST', '/images/resolve', $this->operator, ['name' => 'ghcr.io/x/y', 'tag' => 'a', 'credentials' => 'x']);
        self::assertSame(422, $this->statusCode());
        $this->api('POST', '/images/resolve', $this->operator, ['name' => 'ghcr.io/x/../y', 'tag' => 'a']);
        self::assertSame(422, $this->statusCode());
        self::assertSame([], $this->nexusd->callsOf('image.resolve'), 'nexusd is not asked');

        $this->nexusd->failures['image.resolve'] = new NexusdException('image.too_large', 400);
        $this->api('POST', '/images/resolve', $this->operator, ['name' => 'ghcr.io/x/y', 'tag' => 'a']);
        self::assertSame([422, 'image.too_large'], [$this->statusCode(), $this->problemCode()]);
        $this->nexusd->failures['image.resolve'] = new NexusdException('image.unsupported_platform', 400);
        $this->api('POST', '/images/resolve', $this->operator, ['name' => 'ghcr.io/x/y', 'tag' => 'a']);
        self::assertSame([422, 'image.unsupported_platform'], [$this->statusCode(), $this->problemCode()]);
    }

    // ───────── services ─────────

    public function testACustomerCannotSubmitAnImageDirectly(): void
    {
        $url = "/environments/{$this->environment->getId()}/services";
        $app = ['port' => 80, 'runtime' => 'image', 'image' => ['image' => ['name' => 'ghcr.io/x/y', 'digest' => self::DIGEST], 'ports' => [], 'volumes' => [], 'limits' => ['cpu' => 1, 'memoryMB' => 128, 'diskGB' => 1]]];
        foreach ([$this->owner, $this->operator] as $who) {
            $this->api('POST', $url, $who, ['name' => 'free', 'kind' => 'app', 'app' => $app]);
            self::assertSame([403, 'image.operator_only'], [$this->statusCode(), $this->problemCode()]);
        }
        $this->api('POST', $url, $this->owner, ['name' => 'free', 'kind' => 'app', 'app' => ['port' => 80, 'runtime' => 'container', 'source' => ['type' => 'git', 'url' => 'https://git.example/x.git'], 'image' => $app['image']]]);
        self::assertSame([422, 'validation.failed'], [$this->statusCode(), $this->problemCode()], 'an image block is not allowed with another runtime');
        self::assertNull($this->em->getRepository(Service::class)->findOneBy(['name' => 'free']));
        self::assertSame([], $this->nexusd->callsOf('workload.deploy'));
    }

    public function testUpdateCannotSwitchAnAppToAnImage(): void
    {
        $job = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'plain', 'kind' => 'app', 'app' => ['port' => 80, 'source' => ['type' => 'git', 'url' => 'https://git.example/x.git']]]);
        $this->api('PATCH', '/services/'.$job['resource']['id'], $this->owner, ['app' => ['port' => 80, 'runtime' => 'image']]);
        self::assertSame([403, 'image.operator_only'], [$this->statusCode(), $this->problemCode()]);
    }

    public function testInstallAnswersAPlanFirstAndCreatesNothingUntilConfirmed(): void
    {
        $this->publish();
        $this->makeRoom();
        $plan = $this->install([], false);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        $keys = array_column($plan['steps'], 'key');
        foreach (['plan.image_install', 'plan.image_community', 'plan.image_limits', 'plan.image_volume', 'plan.image_quota', 'plan.image_public_port', 'plan.image_egress', 'plan.image_panel_route', 'plan.image_tls_internal'] as $key) {
            self::assertContains($key, $keys);
        }
        self::assertSame(2, count(array_filter($keys, static fn ($k) => $k === 'plan.image_volume')));
        $quota = array_values(array_filter($plan['steps'], static fn ($s) => $s['key'] === 'plan.image_quota'))[0]['params'];
        // cell 0.25 CPU / 256 MB / 2 GB + service 0.5 / 256 / 2 + volumes 3 GB
        self::assertEquals([0.75, 1.0, 512, 1024, 7, 10], [$quota['cpu'], $quota['cpuMax'], $quota['memoryMB'], $quota['memoryMax'], $quota['diskGB'], $quota['diskMax']]);
        self::assertNull($this->em->getRepository(Service::class)->findOneBy(['name' => 'crafty']));
        self::assertSame([], $this->nexusd->callsOf('workload.deploy'));
    }

    public function testConfirmedInstallDeploysAPinnedInstanceWithTypedFields(): void
    {
        $this->publish();
        $this->makeRoom();
        $job = $this->install(['TZ' => 'Europe/Paris']);
        self::assertSame([202, 'succeeded'], [$this->statusCode(), $job['status']], json_encode($job));
        self::assertSame([], $this->nexusd->callsOf('store.script.run'), 'no script runs for an image');

        $deploy = $this->nexusd->callsOf('workload.deploy')[0];
        self::assertSame(['app', 'image', 8443, null, null], [$deploy['kind'], $deploy['runtime'], $deploy['port'], $deploy['catalog'], $deploy['source']]);
        self::assertSame(['name' => 'registry.gitlab.com/crafty-controller/crafty-4', 'tag' => 'latest', 'digest' => self::DIGEST], $deploy['image']);
        self::assertSame(['scheme' => 'https'], $deploy['upstream']);
        self::assertTrue($deploy['tlsInsecureInternal']);
        self::assertSame(['TZ' => 'Europe/Paris'], (array) $deploy['env'], 'only what the template maps, nothing from the customer environment');
        self::assertSame(['cpu' => 0.5, 'memoryMB' => 256, 'diskGB' => 2], $deploy['limits']);
        self::assertSame([['name' => 'servers', 'path' => '/crafty/servers', 'sizeGB' => 2], ['name' => 'config', 'path' => '/crafty/app/config', 'sizeGB' => 1]], $deploy['volumes']);
        self::assertEqualsCanonicalizing(['piston-meta.mojang.com:443', 'api.papermc.io:443'], $deploy['egress']);
        self::assertSame(['tcp' => 8443], $deploy['healthCheck']);
        self::assertSame(['panel', 'game'], array_column($deploy['ports'], 'name'));
        self::assertArrayNotHasKey('upstream', $deploy['ports'][0]);
        self::assertTrue($deploy['exclusiveVolume']);
        self::assertSame([], $deploy['policyExceptions'], 'policy exceptions never apply to an image service');
        foreach (['entrypoint', 'cmd', 'command', 'args', 'binary', 'node'] as $never) {
            self::assertArrayNotHasKey($never, $deploy);
        }

        $service = $this->em->getRepository(Service::class)->findOneBy(['name' => 'crafty']);
        self::assertTrue($service->isImageService());
        self::assertFalse($service->isScriptTemplate());
        $view = $this->api('GET', '/services/'.$service->getId(), $this->owner);
        self::assertSame(self::DIGEST, $view['catalog']['image']['image']['digest']);
        self::assertArrayNotHasKey('env', $view['catalog']['image'], 'how inputs map to variables is not shown');
        self::assertSame('container', $view['runtime']['kind']);
        $domains = $this->api('GET', '/services/'.$service->getId().'/domains', $this->owner);
        self::assertSame([], array_filter($domains['items'] ?? [], static fn ($d) => !($d['platform'] ?? false)), 'no public address of its own: the panel is a restricted route');

        // controlled like any workload
        $this->api('POST', '/services/'.$service->getId().'/restart', $this->owner);
        self::assertSame(202, $this->statusCode());
        self::assertSame(1, $this->nexusd->count('workload.restart'));
    }

    public function testPublicPortOfATemplateIsRequestedWithinTheLimitsAfterTheDeploy(): void
    {
        $this->publish();
        $this->makeRoom();
        $this->install();
        $set = $this->nexusd->callsOf('port.set');
        self::assertCount(0, $set, 'the plan of the test subscription has no public ports (maxPublicPorts 0): skipped, never a failure of the install');
        self::assertSame('online', $this->em->getRepository(Service::class)->findOneBy(['name' => 'crafty'])->getStatus());
    }

    public function testQuotaCountsCellServicesAndVolumesAgainstThePlan(): void
    {
        $this->publish();
        // default: the cell holds the whole plan, no room
        $problem = $this->install([], false);
        self::assertSame([409, 'limit.exceeded'], [$this->statusCode(), $this->problemCode()], json_encode($problem));
        self::assertContains($problem['params']['limit'], ['cpu', 'memoryMB', 'diskGB']);
        self::assertSame([], $this->nexusd->callsOf('workload.deploy'));

        $this->makeRoom();
        $this->install();
        self::assertSame(202, $this->statusCode());
        // a second one: 0.25 + 0.5 + 0.5 = 1.25 CPU > 1.0 (the first one is counted)
        $problem = $this->install([], false, 'crafty2');
        self::assertSame([409, 'limit.exceeded'], [$this->statusCode(), $this->problemCode()], json_encode($problem));
        self::assertEquals(['cpu', 1.0], [$problem['params']['limit'], $problem['params']['max']]);
        self::assertNull($this->em->getRepository(Service::class)->findOneBy(['name' => 'crafty2']));
    }

    public function testVolumeSizesCountAgainstTheDisk(): void
    {
        $this->publish(['volumes' => [['name' => 'big', 'path' => '/data', 'sizeGB' => 9]]]);
        $this->makeRoom(); // cell 2 GB + root 2 GB + volume 9 GB > 10 GB
        $problem = $this->install([], false);
        self::assertSame([409, 'limit.exceeded'], [$this->statusCode(), $this->problemCode()], json_encode($problem));
        self::assertSame(['diskGB', 10, 13], [$problem['params']['limit'], $problem['params']['max'], $problem['params']['need']]);
    }

    public function testNoImageServiceInTheVmTier(): void
    {
        $this->publish();
        $this->makeRoom();
        $project = $this->managed($this->environment)->getProject();
        $project->update($project->getName(), $project->getSlug(), Isolation::Hardened, $project->getLimitOverrides());
        $this->em->flush();
        $this->install([], false);
        self::assertSame([409, 'container.runtime_unsupported_tier'], [$this->statusCode(), $this->problemCode()]);
        self::assertSame([], $this->nexusd->callsOf('workload.deploy'));
    }

    public function testInputValuesNexusdWouldRefuseAreRefusedBeforeAnythingIsCreated(): void
    {
        $this->publish();
        $this->makeRoom();
        $this->install(['TZ' => "Europe/Berlin\nEVIL=1"], false);
        self::assertSame(422, $this->statusCode());
        $this->install(['TZ' => str_repeat('a', 4097)], false);
        self::assertSame(422, $this->statusCode());
        self::assertNull($this->em->getRepository(Service::class)->findOneBy(['name' => 'crafty']));
    }

    public function testDeployFailureOfNexusdSurfacesItsCode(): void
    {
        $this->publish();
        $this->makeRoom();
        $this->nexusd->failures['workload.deploy'] = new NexusdException('image.pull_failed', 409);
        $job = $this->install();
        self::assertSame('failed', $job['status'], json_encode($job));
        self::assertSame('image.pull_failed', $job['error']['code'] ?? null);
    }

    // ───────── nexusd actor ─────────

    public function testNexusdSeesASystemActorForResolveAndImageDeployNeverTheHuman(): void
    {
        $this->api('POST', '/images/resolve', $this->operator, ['name' => 'ghcr.io/x/y', 'tag' => 'latest']);
        self::assertSame(200, $this->statusCode());
        $this->publish();
        $this->makeRoom();
        $job = $this->install();
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $actors = $this->nexusd->imageActors;
        self::assertCount(2, $actors);
        foreach ($actors as $actor) {
            self::assertSame('system:control-plane', $actor, 'nexusd fails closed for image ops from user, agent, extension or support actors');
        }
        self::assertNotEmpty($this->api('GET', '/system/audit?action=image.resolved', $this->operator)['items'], 'the human stays in our own audit');
    }

    public function testNexusdRefusalOfAnImageOpIsSurfacedAsOperatorOnly(): void
    {
        $this->nexusd->failures['image.resolve'] = new NexusdException('image.operator_only', 403);
        $this->api('POST', '/images/resolve', $this->operator, ['name' => 'ghcr.io/x/y', 'tag' => 'latest']);
        self::assertSame([403, 'image.operator_only'], [$this->statusCode(), $this->problemCode()]);
    }

    // ───────── logs ─────────

    public function testLogsOfAnImageServiceAreBoundedTextWithoutControlCharacters(): void
    {
        $this->publish();
        $this->makeRoom();
        $id = $this->install()['resource']['id'];
        $this->nexusd->logLines = [['time' => '2026-01-01T00:00:00Z', 'stream' => 'stdout', 'text' => "<b onmouseover=x>hi</b>\x1b[31mred\x00\x07".str_repeat('z', 5000)]];
        $logs = $this->api('GET', "/services/{$id}/logs?lines=50", $this->owner);
        self::assertSame(200, $this->statusCode(), json_encode($logs));
        $text = $logs['items'][0]['text'];
        self::assertStringStartsWith('<b onmouseover=x>hi</b>[31mred', $text, 'markup stays text, the page renders it escaped');
        self::assertStringNotContainsString("\x1b", $text);
        self::assertStringNotContainsString("\x00", $text);
        self::assertLessThanOrEqual(4000, mb_strlen($text));
        $this->api('GET', "/services/{$id}/logs?lines=1001", $this->owner);
        self::assertSame(422, $this->statusCode());
    }

    // ───────── terminal ─────────

    /** @return array<string, mixed> the image service of customer A (online, with a deployment) */
    private function imageService(): array
    {
        $this->publish();
        $this->makeRoom();
        $job = $this->install();
        self::assertSame('succeeded', $job['status'], json_encode($job));

        return $job;
    }

    public function testTerminalSessionAlwaysNamesItsTarget(): void
    {
        $cell = $this->api('POST', "/environments/{$this->environment->getId()}/terminal-sessions", $this->owner, []);
        self::assertSame([201, 'cell', null], [$this->statusCode(), $cell['target'], $cell['serviceId']], json_encode($cell));

        $id = $this->imageService()['resource']['id'];
        $session = $this->api('POST', "/environments/{$this->environment->getId()}/terminal-sessions", $this->owner, ['serviceId' => $id]);
        self::assertSame([201, 'service', $id], [$this->statusCode(), $session['target'], $session['serviceId']], json_encode($session));
        foreach (['id', 'environmentId', 'target', 'wsUrl', 'expiresAt', 'recording'] as $required) {
            self::assertArrayHasKey($required, $session);
        }
        $last = array_values($this->nexusd->callsOf('terminal.open'));
        self::assertSame($this->em->find(Service::class, $id)->getWorkload(), $last[1]['service'] ?? null, 'nexusd gets the service, never a command, user or directory');
        foreach (['command', 'cmd', 'args', 'user', 'cwd', 'env'] as $never) {
            self::assertArrayNotHasKey($never, $last[1]);
        }
    }

    public function testTerminalOfAnOrdinaryServiceStaysInTheCell(): void
    {
        $service = $this->service($this->environment, 'web');
        $session = $this->api('POST', "/environments/{$this->environment->getId()}/terminal-sessions", $this->owner, ['serviceId' => $service->getId()]);
        self::assertSame([201, 'cell'], [$this->statusCode(), $session['target']]);
    }

    public function testTerminalAuditNamesTheTargetAndNeverTheContent(): void
    {
        $id = $this->imageService()['resource']['id'];
        $session = $this->api('POST', "/environments/{$this->environment->getId()}/terminal-sessions", $this->owner, ['serviceId' => $id]);
        $started = $this->api('GET', '/system/audit?action=terminal.session.started', $this->operator)['items'];
        self::assertCount(1, $started);
        self::assertSame(['service', $id, self::DIGEST, 'access_control'], [$started[0]['metadata']['target'], $started[0]['metadata']['service_id'], $started[0]['metadata']['image_digest'], $started[0]['category']]);
        self::assertSame('user', $started[0]['actor']['type']);
        self::assertStringNotContainsString('ticket', json_encode($started[0]), 'never the ticket, inputs or outputs');

        $this->api('DELETE', "/environments/{$this->environment->getId()}/terminal-sessions/{$session['id']}", $this->owner);
        self::assertSame(204, $this->statusCode());
        $ended = $this->api('GET', '/system/audit?action=terminal.session.ended', $this->operator)['items'];
        self::assertSame(['service', 'closed_by_user'], [$ended[0]['metadata']['target'], $ended[0]['metadata']['reason']]);
    }

    public function testOperatorSessionOnAServiceTargetIsAContentAccessWithInstanceAndDigest(): void
    {
        $id = $this->imageService()['resource']['id'];
        $session = $this->api('POST', "/environments/{$this->environment->getId()}/terminal-sessions", $this->operator, ['serviceId' => $id, 'asRoot' => true, 'reason' => 'Crafty startet nicht']);
        self::assertSame([201, 'service'], [$this->statusCode(), $session['target']], json_encode($session));

        $access = array_values(array_filter(
            $this->api('GET', '/system/audit?action=operator.content_access', $this->operator)['items'],
            static fn (array $e) => ($e['metadata']['operation'] ?? '') === 'createTerminalSession' && ($e['metadata']['target'] ?? '') === 'service',
        ));
        self::assertCount(1, $access, 'one detailed content access for the customer (the gate records the request itself)');
        $meta = $access[0]['metadata'];
        self::assertSame(['terminal', 'service', self::DIGEST, 0, true], [$meta['content_type'], $meta['target'], $meta['image_digest'], $meta['uid'], $meta['as_root']]);
        self::assertNotSame('', (string) $meta['instance']);
        self::assertSame('Crafty startet nicht', $meta['access_reason']);
        self::assertSame('support', $access[0]['actor']['type']);
        $customerSees = $this->api('GET', "/subscriptions/{$this->subscription->getId()}/audit?action=operator.content_access", $this->owner)['items'];
        self::assertNotEmpty($customerSees, 'visible in the access log of the customer');

        // a customer's own session is no operator access
        $before = count($this->api('GET', '/system/audit?action=operator.content_access', $this->operator)['items']);
        $this->api('POST', "/environments/{$this->environment->getId()}/terminal-sessions", $this->owner, ['serviceId' => $id]);
        self::assertSame($before, count($this->api('GET', '/system/audit?action=operator.content_access', $this->operator)['items']));
    }

    public function testNoShellAndQuarantineAreNexusdsAnswers(): void
    {
        $id = $this->imageService()['resource']['id'];
        $this->nexusd->failures['terminal.open'] = new NexusdException('terminal.no_shell', 409);
        $this->api('POST', "/environments/{$this->environment->getId()}/terminal-sessions", $this->owner, ['serviceId' => $id]);
        self::assertSame([409, 'terminal.no_shell'], [$this->statusCode(), $this->problemCode()]);
        $this->nexusd->failures['terminal.open'] = new NexusdException('cell.quarantined', 409);
        $this->api('POST', "/environments/{$this->environment->getId()}/terminal-sessions", $this->owner, ['serviceId' => $id]);
        self::assertSame([409, 'cell.quarantined'], [$this->statusCode(), $this->problemCode()]);
        self::assertSame([], $this->api('GET', '/system/audit?action=terminal.session.started', $this->operator)['items'], 'a refused session leaves no "started" record');
    }

    // ───────── Crafty seed ─────────

    /** @return array<string, mixed> */
    private static function craftyBundle(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../../fixtures/store/crafty-controller.opennexus-store.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testCraftySeedNeverCarriesAGuessedDigestAndStaysUnusableUntilOneIsResolved(): void
    {
        $bundle = self::craftyBundle();
        self::assertArrayNotHasKey('digest', $bundle['item']['source']['image'], 'the digest is resolved by the operator, never guessed');
        self::assertStringNotContainsString('sha256:', (string) json_encode($bundle));

        $this->api('POST', '/system/store/items/import', $this->operator, $bundle);
        self::assertSame([422, 'platform.image_unpinned'], [$this->statusCode(), $this->problemCode()]);

        $resolved = $this->api('POST', '/images/resolve', $this->operator, ['name' => 'registry.gitlab.com/crafty-controller/crafty-4', 'tag' => 'latest']);
        $bundle['item']['source']['image']['digest'] = $resolved['digest'];
        $created = $this->api('POST', '/system/store/items/import', $this->operator, $bundle);
        self::assertSame(201, $this->statusCode(), json_encode($created));
        self::assertSame('draft', $created['status'], 'an import never publishes');
        self::assertSame(['mode' => 'operators', 'planIds' => []], $created['visibility']);
        $this->api('POST', '/system/store/items/import', $this->owner, $bundle + ['newId' => 'crafty2']);
        self::assertSame(403, $this->statusCode());
    }

    // ───────── BC-04: the node's own list of approved images ─────────

    private const CRAFTY_KEY = 'registry.gitlab.com/crafty-controller/crafty-4@'.self::DIGEST;

    public function testApprovalStatusShowsEachNodeAndTheCommandToRunThere(): void
    {
        $item = $this->publish();
        $worker = new \App\Entity\Node('worker', ['web'], 'http://10.77.0.2:7701', false, null, null, '10.77.0.2', 'online');
        $this->em->persist($worker);
        $this->em->flush();
        $local = $this->fleet->for(static::getContainer()->get(\App\Node\Nodes::class)->local());
        $remote = $this->fleet->for($worker);
        $local->approved = [self::CRAFTY_KEY];
        $remote->approved = [];
        $url = "/system/store/items/{$item['id']}/image-approval";
        $states = fn (): array => array_column($this->api('GET', $url, $this->operator)['nodes'], 'state', 'name');

        $status = $this->api('GET', $url, $this->operator);
        self::assertSame(200, $this->statusCode(), json_encode($status));
        self::assertSame(self::CRAFTY_KEY, $status['image']['key']);
        self::assertSame("sudo opennexus images approve '".self::CRAFTY_KEY."'", $status['command']);
        self::assertSame(['approved', 'pending'], [$states()['local'], $states()['worker']]);
        self::assertFalse($status['complete']);
        // the list of the worker is unusable (wrong owner or mode): nothing is approved there, and the panel says so
        $remote->approved = [self::CRAFTY_KEY];
        $remote->approvalsState = 'insecure';
        self::assertSame('insecure', $states()['worker']);
        $remote->approvalsState = 'ok';
        $remote->failures['image.approvals.list'] = new NexusdException('backend.error', 500);
        self::assertSame('unreachable', $states()['worker']);
        unset($remote->failures['image.approvals.list']);
        self::assertTrue($this->api('GET', $url, $this->operator)['complete']);
        self::assertNotEmpty($this->api('GET', '/system/audit?action=image.approval.checked', $this->operator)['items']);
        // the tag moved: another digest is not on the list
        $local->approved = ['registry.gitlab.com/crafty-controller/crafty-4@sha256:'.str_repeat('b', 64)];
        self::assertSame('pending', $states()['local']);
    }

    public function testApprovalStatusIsForOperatorsOnly(): void
    {
        $item = $this->publish();
        $this->api('GET', "/system/store/items/{$item['id']}/image-approval", $this->owner);
        self::assertSame(403, $this->statusCode());
    }

    public function testThePanelHasNoWayToApproveAnImage(): void
    {
        // BC-04: no route of the API and no operation towards nexusd approves an image; a compromised control plane cannot add one
        foreach (static::getContainer()->get('router')->getRouteCollection() as $name => $route) {
            if (str_contains($route->getPath(), 'image-approval')) {
                self::assertSame(['GET'], $route->getMethods(), "{$name} must be read-only");
            }
        }
        $src = '';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $file->getExtension() === 'php' && $src .= file_get_contents($file->getPathname());
        }
        preg_match_all("/'image\\.approvals\\.[a-z]+'/", $src, $named);
        self::assertSame(["'image.approvals.list'"], array_values(array_unique($named[0])), 'the only operation towards nexusd that names approvals is the read-only list');
    }

    public function testInstallOnANodeWithoutTheApprovalFailsWithTheNodesCode(): void
    {
        $this->publish();
        $this->makeRoom();
        $this->nexusd->approved = []; // the node's own list is empty, whatever the control plane thinks of the template
        $job = $this->install();
        self::assertSame('failed', $job['status'], json_encode($job));
        self::assertSame('image.not_approved', $job['error']['code'] ?? null);
    }

    public function testInstallOnAnApprovedNodeSucceeds(): void
    {
        $this->publish();
        $this->makeRoom();
        $this->nexusd->approved = [self::CRAFTY_KEY]; // the operator ran the command on the host
        $job = $this->install();
        self::assertSame('succeeded', $job['status'], json_encode($job));
    }

    public function testNexusdRefusalOfAnUnapprovedImageIsAConflictOfTheApi(): void
    {
        self::assertSame(409, \App\Hosting\HostingErrors::map(new NexusdException('image.not_approved', 403))?->status);
    }

    /** BC-39: nexusd refuses image services while the host baseline is red; the API answers 409 and every language has a text. */
    public function testRefusalBecauseOfOpenKernelModulesIsAConflictWithTexts(): void
    {
        self::assertSame(409, \App\Hosting\HostingErrors::map(new NexusdException('host.modules_not_blocked', 409))?->status);
        foreach (['de', 'en', 'fr', 'es'] as $lang) {
            $yaml = (string) file_get_contents(dirname(__DIR__, 2).'/translations/messages.'.$lang.'.yaml');
            self::assertStringContainsString('"host.modules_not_blocked":', $yaml, $lang);
        }
    }
}
