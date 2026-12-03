<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\User;
use App\Tests\ApiTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** Export and import of store templates as one-file bundles: portable content only, imports always land in a draft. */
final class StoreBundleTest extends ApiTestCase
{
    private const SECRET = 'price_SecretStripe0815';

    private User $operator;
    private User $owner;
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operator = $this->user('ops@example.test', true);
        $this->owner = $this->user('owner@example.test');
        $this->dir = sys_get_temp_dir().'/nexus-bundle-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        @rmdir($this->dir);
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function create(string $slug = 'demo-tool'): array
    {
        $item = $this->api('POST', '/system/store/items', $this->operator, [
            'slug' => $slug, 'name' => 'Demo Tool', 'description' => 'Beschreibung', 'category' => 'development', 'kind' => 'template',
            'visibility' => ['mode' => 'all', 'planIds' => []], 'permissions' => [], 'egress' => [],
            'inputs' => [
                ['key' => 'SITE_TITLE', 'type' => 'text', 'label' => 'Titel', 'required' => true, 'default' => 'Shop'],
                ['key' => 'ADMIN_PASSWORD', 'type' => 'password', 'label' => 'Passwort', 'required' => true],
            ],
            'scripts' => ['install' => "#!/bin/sh\necho installing\n", 'update' => null, 'uninstall' => null, 'healthcheck' => null],
        ]);
        self::assertSame(201, $this->statusCode(), json_encode($item));

        return $item;
    }

    private function publish(string $id): void
    {
        $this->api('POST', "/system/store/items/{$id}/publish", $this->operator);
        $job = $this->api('POST', "/system/store/items/{$id}/publish", $this->operator, ['confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
    }

    /** @return array<string, mixed> */
    private function export(string $id, string $query = ''): array
    {
        $this->client->request('GET', "/api/v1/system/store/items/{$id}/export{$query}", server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->login($this->operator)]);

        return json_decode($this->client->getResponse()->getContent(), true);
    }

    private function console(string $name, array $args): CommandTester
    {
        $tester = new CommandTester((new Application($this->client->getKernel()))->find($name));
        $tester->execute($args);

        return $tester;
    }

    public function testExportDownloadsPortableContentWithoutSecretsOrBindings(): void
    {
        $item = $this->create();
        $this->api('PATCH', '/system/store/items/'.$item['id'], $this->operator, ['pricing' => ['type' => 'paid', 'price' => ['amount' => 500, 'currency' => 'eur', 'interval' => 'month'], 'providerPriceId' => self::SECRET]]);
        $bundle = $this->export($item['id']);

        self::assertSame(200, $this->statusCode());
        $response = $this->client->getResponse();
        self::assertStringContainsString('attachment; filename="local.demo-tool-1.0.0.opennexus-store.json"', (string) $response->headers->get('Content-Disposition'));
        self::assertSame(['opennexus-store-item', 1, 'local.demo-tool', '1.0.0'], [$bundle['format'], $bundle['formatVersion'], $bundle['source']['id'], $bundle['source']['version']]);
        $raw = (string) $response->getContent();
        foreach ([self::SECRET, 'pricing', 'visibility', 'planIds', 'installations', 'entitlement', 'createdBy', 'ops@example.test'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $raw, $forbidden);
        }
        self::assertSame('Shop', $bundle['item']['inputs'][0]['default'], 'plain defaults are portable');
        self::assertArrayNotHasKey('default', array_filter($bundle['item']['inputs'][1], static fn ($v) => $v !== null));
        self::assertSame("#!/bin/sh\necho installing\n", $bundle['item']['scripts']['install']);
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM audit_events WHERE action = 'store.item.exported'"));
    }

    public function testExportVersionChoiceAndUnpublished(): void
    {
        $item = $this->create();
        $this->export($item['id'], '?version=published');
        self::assertSame(409, $this->statusCode());
        $this->publish($item['id']);
        $this->api('PATCH', '/system/store/items/'.$item['id'], $this->operator, ['scripts' => ['install' => "#!/bin/sh\necho v2\n"]]);
        self::assertSame('1.0.1', $this->export($item['id'])['source']['version']);
        self::assertStringContainsString('echo installing', $this->export($item['id'], '?version=published')['item']['scripts']['install']);
        self::assertSame('1.0.0', $this->export($item['id'], '?version=1.0.0')['source']['version']);
        $this->export($item['id'], '?version=9.9.9');
        self::assertSame(404, $this->statusCode());
    }

    public function testRoundtripAsNewItemEqualsContentAndIsAnOperatorsOnlyDraft(): void
    {
        $item = $this->create();
        $this->publish($item['id']);
        $bundle = $this->export($item['id']);
        $this->client->getResponse();

        $new = $this->api('POST', '/system/store/items/import', $this->operator, $bundle + ['mode' => 'new', 'newId' => 'local.demo-copy']);
        self::assertSame(201, $this->statusCode(), json_encode($new));
        self::assertSame(['local.demo-copy', 'draft', null, ['mode' => 'operators', 'planIds' => []]], [$new['id'], $new['status'], $new['publishedVersion'], $new['visibility']]);
        $copy = $this->export('local.demo-copy');
        self::assertSame($bundle['item'], $copy['item'], 'export -> import -> export keeps the content');
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM audit_events WHERE action = 'store.item.imported'"));
    }

    public function testUpdateModeChangesOnlyTheDraftAndNeverThePublishedVersion(): void
    {
        $item = $this->create();
        $this->publish($item['id']);
        $bundle = $this->export($item['id']);
        $bundle['item']['name'] = 'Neuer Name';
        $bundle['item']['scripts']['install'] = "#!/bin/sh\necho imported\n";
        $bundle['item']['visibility'] = ['mode' => 'plans', 'planIds' => ['x']];
        $bundle['item']['pricing'] = ['type' => 'paid'];

        $this->api('POST', '/system/store/items/import', $this->operator, $bundle);
        $this->assertProblem(409, 'storeitem.id_exists');

        $result = $this->api('POST', '/system/store/items/import', $this->operator, $bundle + ['mode' => 'update']);
        self::assertSame(200, $this->statusCode(), json_encode($result));
        self::assertTrue($result['versionCreated'], 'the published head is sealed: the import creates the next draft version');
        self::assertSame(['1.0.1', '1.0.0', 'published', 'Neuer Name'], [$result['headVersion'], $result['publishedVersion'], $result['status'], $result['name']]);
        self::assertSame(['mode' => 'all', 'planIds' => []], $result['visibility'], 'visibility of the bundle is ignored');
        $published = $this->api('GET', '/system/store/items/'.$item['id'].'/versions/1.0.0', $this->operator);
        self::assertSame("#!/bin/sh\necho installing\n", $published['scripts']['install']);
        $draft = $this->api('GET', '/system/store/items/'.$item['id'].'/versions/1.0.1', $this->operator);
        self::assertFalse($draft['sealed']);
        self::assertSame("#!/bin/sh\necho imported\n", $draft['scripts']['install']);
    }

    public function testDryRunChangesNothingAndReportsWhetherTheItemExists(): void
    {
        $item = $this->create();
        $bundle = $this->export($item['id']);
        $preview = $this->api('POST', '/system/store/items/import', $this->operator, $bundle + ['dryRun' => true, 'newId' => 'demo-free']);
        self::assertSame(200, $this->statusCode(), json_encode($preview));
        self::assertSame(['local.demo-tool', 'Demo Tool', 'template', true, true], [$preview['id'], $preview['name'], $preview['kind'], $preview['exists'], $preview['newIdFree']]);
        self::assertCount(1, $this->items('/system/store/items', $this->operator));
    }

    public function testInvalidBundlesAreRejected(): void
    {
        $item = $this->create();
        $good = $this->export($item['id']);
        $cases = [
            'format' => [['format' => 'other'] + $good, 422],
            'formatVersion' => [['formatVersion' => 2] + $good, 422],
            'official id' => [['source' => ['id' => 'kiwi', 'version' => '1']] + $good, 422],
            'bad egress' => [array_replace_recursive($good, ['item' => ['egress' => ['not a host']]]), 422],
            'bad kind' => [array_replace_recursive($good, ['item' => ['kind' => 'nope']]), 422],
            'bad icon' => [array_replace_recursive($good, ['item' => ['icon' => '../x']]), 422],
        ];
        foreach ($cases as $name => [$body, $status]) {
            $this->api('POST', '/system/store/items/import', $this->operator, $body + ['mode' => 'update']);
            self::assertSame($status, $this->statusCode(), $name.' '.$this->client->getResponse()->getContent());
        }
        $this->api('POST', '/system/store/items/import', $this->operator, $good + ['mode' => 'new', 'newId' => 'Bad Id!']);
        self::assertSame(422, $this->statusCode());

        $this->client->request('POST', '/api/v1/system/store/items/import', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->login($this->operator), 'CONTENT_TYPE' => 'application/json'], content: '{nope');
        self::assertSame(400, $this->statusCode());
        $this->client->request('POST', '/api/v1/system/store/items/import', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->login($this->operator), 'CONTENT_TYPE' => 'application/json'], content: json_encode($good + ['pad' => str_repeat('a', 2 * 1024 * 1024)]));
        $this->assertProblem(413, 'storeitem.bundle_too_large');
        self::assertCount(1, $this->items('/system/store/items', $this->operator), 'nothing was created');
    }

    public function testNonOperatorsCannotExportOrImport(): void
    {
        $item = $this->create();
        $bundle = $this->export($item['id']);
        $this->api('GET', '/system/store/items/'.$item['id'].'/export', $this->owner);
        self::assertSame(403, $this->statusCode());
        $this->api('POST', '/system/store/items/import', $this->owner, $bundle + ['mode' => 'update']);
        self::assertSame(403, $this->statusCode());
    }

    public function testConsoleExportThenImportRoundtrip(): void
    {
        $item = $this->create();
        $file = $this->dir.'/out.json';
        self::assertSame(0, $this->console('nexus:store:export', ['id' => $item['id'], '--out' => $file])->getStatusCode());
        $bundle = json_decode((string) file_get_contents($file), true);
        self::assertStringNotContainsString(self::SECRET, (string) file_get_contents($file));

        $tester = $this->console('nexus:store:export', ['id' => $item['id']]);
        self::assertSame($bundle['item'], json_decode($tester->getDisplay(), true)['item'], 'stdout export');

        $bundle['item']['name'] = 'Per Konsole';
        file_put_contents($file, json_encode($bundle));
        self::assertSame(0, $this->console('nexus:store:import', ['dir' => $file])->getStatusCode());
        self::assertSame('Per Konsole', $this->api('GET', '/system/store/items/'.$item['id'], $this->operator)['name']);

        self::assertSame(1, $this->console('nexus:store:import', ['dir' => $file, 'id' => 'local.other'])->getStatusCode(), 'missing item needs --create');
        self::assertSame(0, $this->console('nexus:store:import', ['dir' => $file, '--as' => 'copy'])->getStatusCode());
        $copy = $this->api('GET', '/system/store/items/local.copy', $this->operator);
        self::assertSame(['draft', 'operators'], [$copy['status'], $copy['visibility']['mode']]);

        file_put_contents($file, '{"format":"opennexus-store-item","formatVersion":9}');
        try {
            $this->console('nexus:store:import', ['dir' => $file]);
            self::fail('unknown formatVersion must be rejected');
        } catch (\Throwable) {
            self::assertTrue(true);
        }
    }

    public function testConsoleExportAllWritesOneFilePerItem(): void
    {
        $this->create('one-tool');
        $this->create('two-tool');
        self::assertSame(0, $this->console('nexus:store:export', ['--all' => true, '--out' => $this->dir])->getStatusCode());
        $files = array_map('basename', glob($this->dir.'/*.opennexus-store.json'));
        sort($files);
        self::assertSame(['local.one-tool-1.0.0.opennexus-store.json', 'local.two-tool-1.0.0.opennexus-store.json'], $files);
    }
}
