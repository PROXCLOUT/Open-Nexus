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

    protected function setUp(): void
    {
        parent::setUp();
        exec('command -v node', $unused, $found);
        $found === 0 || self::markTestSkipped('node is needed to run the feed generator');
        $vendorKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519]); // the vendor key, only the public half is known to the host
        openssl_pkey_export($vendorKey, $pem);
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

    /** @param list<string> $command */
    private function generate(array $command): void
    {
        exec(implode(' ', array_map('escapeshellarg', $command)).' 2>&1', $output, $code);
        self::assertSame(0, $code, implode("\n", $output));
    }
}
