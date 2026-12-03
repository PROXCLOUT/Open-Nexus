<?php

declare(strict_types=1);

namespace App\Tests\Update;

use App\Tests\ApiTestCase;
use App\Update\UpdateChecker;
use App\Vulnerability\FeedSync;

/**
 * The feeds the vendor publishes (scripts/build-update-feeds.mjs, .github/workflows/feeds.yml) pass the verifier of the control plane:
 * generated with a throwaway key, read through FeedSource and checked by UpdateChecker and FeedSync like on a real host.
 */
final class VendorFeedsTest extends ApiTestCase
{
    private const FIXTURES = __DIR__.'/../../../../scripts/tests/fixtures/feeds';

    private \OpenSSLAsymmetricKey $vendorKey;

    protected function setUp(): void
    {
        parent::setUp();
        exec('command -v node', $unused, $found);
        $found === 0 || self::markTestSkipped('node is needed to run the feed generator');
        $vendorKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519]); // the vendor key, only the public half is known to the host
        openssl_pkey_export($vendorKey, $pem);
        $this->vendorKey = $vendorKey;
        $pub = openssl_pkey_get_details($vendorKey)['key'];
        $_ENV['NEXUS_UPDATE_PUBKEY'] = $_SERVER['NEXUS_UPDATE_PUBKEY'] = $pub;
        putenv('NEXUS_UPDATE_PUBKEY='.$pub);
        $key = $this->feedDir.'/vendor-feed-key.pem';
        file_put_contents($key, $pem);
        $script = dirname(__DIR__, 4).'/scripts/build-update-feeds.mjs';
        $this->generate(['node', $script, 'stable', '--releases', self::FIXTURES.'/releases.json', '--key', $key, '--out', $this->feedDir]);
        $this->generate(['node', $script, 'vulnerabilities', '--key', $key, '--out', $this->feedDir, '--osv-dir', self::FIXTURES.'/osv', '--kev', self::FIXTURES.'/kev.json', '--epss', self::FIXTURES.'/epss.csv']);
        unlink($key);
    }

    public function testGeneratedStableFeedIsAccepted(): void
    {
        $checker = static::getContainer()->get(UpdateChecker::class);
        $checker->check();

        $status = $checker->status();
        self::assertTrue($status['feedValid']);
        self::assertSame('0.2.0', $status['available']['version']);
        self::assertTrue($status['available']['security']);
        self::assertSame('Security update for the edge.', $status['available']['notes']['en']);
    }

    public function testGeneratedVulnerabilityFeedIsAccepted(): void
    {
        $result = static::getContainer()->get(FeedSync::class)->sync();

        self::assertSame(['entries' => 3, 'changed' => 3, 'ok' => true, 'code' => null], $result);
    }

    public function testTamperedGeneratedFeedIsRejected(): void
    {
        file_put_contents($this->feedDir.'/vulnerabilities.json', file_get_contents($this->feedDir.'/vulnerabilities.json').' ');

        self::assertSame('vulnerability.feed_signature', static::getContainer()->get(FeedSync::class)->sync()['code']);
    }

    /** Two records that resolve to the same CVE must not collide on one primary key in one flush; the newer one wins. */
    public function testRecordsOfOneCveAreMergedBeforeTheFlush(): void
    {
        $record = static fn (string $id, array $aliases, string $modified): array => [
            'id' => $id, 'aliases' => $aliases, 'summary' => $id, 'details' => '', 'published' => '2026-01-01T00:00:00Z', 'modified' => $modified,
            'severity' => [], 'affected' => [], 'references' => [],
        ];
        $feed = json_encode([
            'schema' => 'opennexus-vulnerability-feed/1', 'generatedAt' => gmdate('Y-m-d\TH:i:s\Z'),
            'vulnerabilities' => [
                $record('DSA-1-1', ['CVE-2026-0001'], '2026-02-01T00:00:00Z'),
                $record('CVE-2026-0001', [], '2026-03-01T00:00:00Z'),
                $record('GHSA-xxxx-yyyy', ['not-a-cve', 'CVE-2026-0001', 'CVE-2026-0002'], '2026-01-15T00:00:00Z'),
            ],
            'kev' => [], 'epss' => [],
        ]);
        openssl_sign($feed, $signature, $this->vendorKey, 0);
        file_put_contents($this->feedDir.'/vulnerabilities.json', $feed);
        file_put_contents($this->feedDir.'/vulnerabilities.json.sig', base64_encode($signature));

        $result = static::getContainer()->get(FeedSync::class)->sync();

        self::assertSame(['entries' => 1, 'changed' => 1, 'ok' => true, 'code' => null], $result);
        self::assertSame('CVE-2026-0001', FeedSync::primaryId('GHSA-xxxx-yyyy', ['x', 'CVE-2026-0001', 'CVE-2026-0002']));
        self::assertSame('CVE-2026-0003', FeedSync::primaryId('CVE-2026-0003', ['CVE-2026-0001']));
        self::assertSame('GHSA-aaaa', FeedSync::primaryId('GHSA-aaaa', ['CVE-2026-1 ; drop', 'cve-2026-1']));
    }

    /** @param list<string> $command */
    private function generate(array $command): void
    {
        exec(implode(' ', array_map('escapeshellarg', $command)).' 2>&1', $output, $code);
        self::assertSame(0, $code, implode("\n", $output));
    }
}
