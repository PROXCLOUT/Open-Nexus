<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Entity\Service;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * App runtime `binary` (a prebuilt release program that nexusd downloads into the cell, verifies by SHA-256 and runs as a unit of the
 * unprivileged user) and the store template source `binary`: validation, what nexusd receives, and that the service is a real workload.
 */
final class BinaryRuntimeTest extends HostingTestCase
{
    private const SUM = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    /** @return array<string, mixed> */
    private static function binary(array $override = []): array
    {
        return $override + ['url' => 'https://downloads.example/lodestone-1.0', 'sha256' => self::SUM, 'archive' => 'none', 'entrypoint' => 'lodestone', 'args' => ['--listen', '0.0.0.0'], 'tls' => true];
    }

    /** @return array<string, mixed> */
    private function create(array $app, string $name = 'lodestone'): array
    {
        return $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => $name, 'kind' => 'app', 'app' => $app]);
    }

    public function testBinaryAppDeploysWithTheTypedBinaryBlock(): void
    {
        $job = $this->create(['runtime' => 'binary', 'binary' => self::binary(), 'port' => 16662, 'healthCheck' => ['path' => '/health']]);
        self::assertSame([202, 'succeeded'], [$this->statusCode(), $job['status']], json_encode($job));

        $deploy = $this->nexusd->callsOf('workload.deploy')[0];
        self::assertSame(['app', 'binary', 16662, null, null], [$deploy['kind'], $deploy['runtime'], $deploy['port'], $deploy['source'], $deploy['image']]);
        self::assertSame(self::binary(), $deploy['binary']);
        self::assertSame('/health', $deploy['healthCheck']['path']);
        self::assertArrayNotHasKey('node', $deploy);
        self::assertSame([], $this->nexusd->callsOf('build.run'), 'a prebuilt program is not built');
        self::assertSame([], $this->nexusd->callsOf('runtime.install'));
    }

    public function testDefaultsAreFilled(): void
    {
        $this->create(['runtime' => 'binary', 'binary' => ['url' => 'https://d.example/app', 'sha256' => self::SUM], 'port' => 8080], 'plain');
        self::assertSame(202, $this->statusCode());
        $binary = $this->nexusd->callsOf('workload.deploy')[0]['binary'];
        self::assertSame(['none', 'app', [], false], [$binary['archive'], $binary['entrypoint'], $binary['args'], $binary['tls']]);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidBinaries(): iterable
    {
        yield 'http url' => [['url' => 'http://d.example/app']];
        yield 'file url' => [['url' => 'file:///etc/passwd']];
        yield 'credentials in url' => [['url' => 'https://user:pw@d.example/app']];
        yield 'leading dash' => [['url' => '-o/etc/x']];
        yield 'space in url' => [['url' => 'https://d.example/a b']];
        yield 'missing sha256' => [['sha256' => null]];
        yield 'short sha256' => [['sha256' => 'abc']];
        yield 'upper-case sha256' => [['sha256' => 'ABCDEF0123456789ABCDEF0123456789ABCDEF0123456789ABCDEF0123456789']];
        yield 'unknown archive' => [['archive' => 'rar']];
        yield 'archive without entrypoint' => [['archive' => 'zip', 'entrypoint' => null]];
        yield 'entrypoint escapes' => [['archive' => 'tar.gz', 'entrypoint' => '../bin/x']];
        yield 'absolute entrypoint' => [['archive' => 'tar.gz', 'entrypoint' => '/bin/sh']];
        yield 'path without archive' => [['entrypoint' => 'bin/x']];
        yield 'NUL in args' => [['args' => ["a\0b"]]];
        yield 'newline in args' => [['args' => ["a\nb"]]];
        yield 'escape in args' => [['args' => ["a\x1bb"]]];
        yield 'DEL in args' => [['args' => ["a\x7fb"]]];
        yield 'args not a list of texts' => [['args' => [['x']]]];
        yield 'too many args' => [['args' => array_fill(0, 65, 'a')]];
        yield 'long arg' => [['args' => [str_repeat('a', 513)]]];
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('invalidBinaries')]
    public function testInvalidBinaryIsRefusedBeforeAnythingIsCreated(array $override): void
    {
        $binary = array_filter($override + self::binary(), static fn ($v) => $v !== null);
        $this->create(['runtime' => 'binary', 'binary' => $binary, 'port' => 1234]);
        self::assertSame(422, $this->statusCode());
        self::assertSame('validation.failed', $this->problemCode());
        self::assertSame([], $this->em->getRepository(Service::class)->findAll());
    }

    public function testBinaryNeedsItsBlockAndExcludesTheOthers(): void
    {
        $this->create(['runtime' => 'binary', 'port' => 1234]);
        self::assertSame(422, $this->statusCode(), 'binary is required');
        $this->create(['runtime' => 'binary', 'binary' => self::binary(), 'port' => 1234, 'source' => ['type' => 'git', 'url' => 'https://git.example/a.git']], 'b2');
        self::assertSame(422, $this->statusCode(), 'no source with binary');
        $this->create(['runtime' => 'container', 'binary' => self::binary(), 'source' => ['type' => 'image', 'image' => 'x/y'], 'port' => 1234], 'b3');
        self::assertSame(422, $this->statusCode(), 'binary only with runtime binary');
        $this->create(['runtime' => 'binary', 'binary' => self::binary(), 'port' => 1234, 'node' => ['startCommand' => 'node a.js']], 'b4');
        self::assertSame(422, $this->statusCode(), 'no node settings');
    }

    public function testBinaryAppIsControlledLikeAnyWorkload(): void
    {
        $job = $this->create(['runtime' => 'binary', 'binary' => self::binary(), 'port' => 16662]);
        $id = $job['resource']['id'];
        $this->api('POST', "/services/{$id}/restart", $this->owner);
        self::assertSame(202, $this->statusCode());
        self::assertSame(1, $this->nexusd->count('workload.restart'));
    }

    /** @return array<string, mixed> the published store template of source binary */
    private function storeItem(array $extra = []): array
    {
        $item = $this->api('POST', '/system/store/items', $this->operator, [
            'slug' => 'lodestone', 'name' => 'Lodestone Host', 'kind' => 'template', 'category' => 'other', 'visibility' => ['mode' => 'all', 'planIds' => []],
            'permissions' => [], 'egress' => ['github.com:443'], 'timeoutSeconds' => 300,
            'source' => ['type' => 'binary', 'url' => 'https://github.com/Lodestone-Team/lodestone/releases/download/v0.5.1/lodestone_core', 'sha256' => self::SUM, 'entrypoint' => 'lodestone', 'args' => [], 'port' => 16662, 'healthPath' => '/', 'tls' => true],
            'inputs' => [['key' => 'LODESTONE_TOKEN', 'type' => 'password', 'label' => 'Token', 'required' => true], ['key' => 'MODE', 'type' => 'text', 'label' => 'Modus', 'required' => false, 'default' => 'prod']],
            'scripts' => [],
        ] + $extra);
        self::assertSame(201, $this->statusCode(), json_encode($item));
        $this->api('POST', "/system/store/items/{$item['id']}/publish", $this->operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());

        return $item;
    }

    public function testStoreTemplateOfSourceBinaryInstallsAsABinaryWorkload(): void
    {
        $this->storeItem();
        $job = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, [
            'name' => 'lodestone', 'kind' => 'catalog', 'confirm' => true, 'catalog' => ['catalogId' => 'local.lodestone', 'inputs' => ['LODESTONE_TOKEN' => 'tok-SECRET-1']],
        ]);
        self::assertSame([202, 'succeeded'], [$this->statusCode(), $job['status']], json_encode($job));
        self::assertSame([], $this->nexusd->callsOf('store.script.run'), 'no script runs for a binary entry');

        $deploy = $this->nexusd->callsOf('workload.deploy')[0];
        self::assertSame(['app', 'binary', 16662, null, null], [$deploy['kind'], $deploy['runtime'], $deploy['port'], $deploy['catalog'], $deploy['source']]);
        self::assertSame(['https://github.com/Lodestone-Team/lodestone/releases/download/v0.5.1/lodestone_core', self::SUM, true], [$deploy['binary']['url'], $deploy['binary']['sha256'], $deploy['binary']['tls']]);
        self::assertSame(['LODESTONE_TOKEN' => 'tok-SECRET-1', 'MODE' => 'prod'], (array) $deploy['env'], 'inputs become the environment under their own names');
        self::assertTrue($deploy['exclusiveVolume'], 'a program with its own ports and data does not run twice');
        self::assertSame('/', $deploy['healthCheck']['path']);

        // it is a workload: the controls reach nexusd (script templates answer service.no_workload)
        $this->api('POST', '/services/'.$job['resource']['id'].'/restart', $this->owner);
        self::assertSame(202, $this->statusCode());
        self::assertSame(1, $this->nexusd->count('workload.restart'));
    }

    public function testTemplateNeedingMoreMemoryThanTheCellHasIsRefusedBeforeAnythingIsCreated(): void
    {
        $this->storeItem(['resources' => ['memoryMB' => 4096, 'diskGB' => 0, 'cpu' => 0]]); // Lodestone declares 4096 MB, the cell of the test plan has 1024
        $problem = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, [
            'name' => 'lodestone', 'kind' => 'catalog', 'confirm' => true, 'catalog' => ['catalogId' => 'local.lodestone', 'inputs' => ['LODESTONE_TOKEN' => 'tok-SECRET-1']],
        ]);
        self::assertSame(409, $this->statusCode(), json_encode($problem));
        self::assertSame('service.resources_insufficient', $problem['code'] ?? $problem['type'] ?? null);
        self::assertSame(['memoryMB', 4096, 1024], [$problem['params']['resource'] ?? null, $problem['params']['need'] ?? null, $problem['params']['have'] ?? null]);
        self::assertSame([], $this->nexusd->callsOf('workload.deploy'), 'nothing is created');
        self::assertNull($this->em->getRepository(Service::class)->findOneBy(['name' => 'lodestone']));
    }

    public function testStoreEntryOfSourceBinaryIsValidatedWhenSaved(): void
    {
        foreach ([['url' => 'http://x.example/a'], ['sha256' => 'nope'], ['port' => 0], ['port' => 'x'], ['archive' => 'zip', 'entrypoint' => '../x'], ['healthPath' => 'no-slash']] as $i => $bad) {
            $this->api('POST', '/system/store/items', $this->operator, [
                'slug' => 'bad'.$i, 'name' => 'Bad', 'kind' => 'template', 'category' => 'other', 'visibility' => ['mode' => 'all', 'planIds' => []],
                'source' => $bad + ['type' => 'binary', 'url' => 'https://x.example/a', 'sha256' => self::SUM, 'port' => 80], 'scripts' => [],
            ]);
            self::assertSame(422, $this->statusCode(), json_encode($bad));
        }
    }
}
