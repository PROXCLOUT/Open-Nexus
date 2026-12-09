<?php

declare(strict_types=1);

namespace App\Tests\Nexusd;

use App\Nexusd\Actor;
use App\Nexusd\NexusdClient;
use App\Nexusd\NexusdException;
use App\Nexusd\Signer;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;

/** HP-08/P7: the second request signature ML-DSA-65 next to Ed25519 (contracts/nexusd-ops.md `X-Nexus-Signature-PQ`). */
final class SignerPqTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/nexus-signer-pq-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $ed = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519]);
        openssl_pkey_export($ed, $pem);
        file_put_contents($this->dir.'/ed.pem', $pem);
        // the same command the key generation uses (scripts/install-panel.sh keygen): seed-only PKCS#8, readable by Go and PHP
        exec('openssl genpkey -provparam ml-dsa.output_formats=seed-only -algorithm ML-DSA-65 -out '.escapeshellarg($this->dir.'/ml.pem').' 2>/dev/null', $out, $rc);
        if ($rc !== 0) {
            self::markTestSkipped('openssl without ML-DSA-65 (OpenSSL >= 3.5 needed)');
        }
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        @rmdir($this->dir);
    }

    public function testClassicalSignerSendsOneSignature(): void
    {
        $signer = new Signer($this->dir.'/ed.pem', $this->dir);
        self::assertNull($signer->signPq('m'));
        self::assertNull($signer->pqPublicKey());
        self::assertSame(['X-Nexus-Signature'], array_keys($signer->headers('m')));
    }

    public function testHybridSignerSignsTheSameBytesWithBothKeys(): void
    {
        $signer = new Signer($this->dir.'/ed.pem', $this->dir, $this->dir.'/ml.pem');
        $h = $signer->headers('ts\nactor\nbody');
        self::assertSame(['X-Nexus-Signature', 'X-Nexus-Signature-PQ'], array_keys($h));
        $pq = base64_decode($h['X-Nexus-Signature-PQ'], true);
        self::assertSame(3309, strlen((string) $pq));
        $pub = (string) $signer->pqPublicKey();
        self::assertSame(1, openssl_verify('ts\nactor\nbody', (string) $pq, $pub, 0));
        self::assertSame(0, openssl_verify('other', (string) $pq, $pub, 0));
    }

    public function testConfiguredButBrokenOrForeignPqKeyFailsClosed(): void
    {
        foreach (['missing.pem', 'ed.pem'] as $file) { // absent, or an Ed25519 key where ML-DSA-65 is expected
            $signer = new Signer($this->dir.'/ed.pem', $this->dir, $this->dir.'/'.$file);
            try {
                $signer->headers('m');
                self::fail($file.': no error');
            } catch (NexusdException $e) {
                self::assertSame('nexusd.pq_key_missing', $e->errorCode);
            }
        }
    }

    public function testClientSendsBothHeaders(): void
    {
        $seen = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$seen) {
            $headers = [];
            foreach ($options['headers'] as $line) {
                [$name, $value] = explode(': ', $line, 2);
                $headers[strtolower($name)] = $value;
            }
            $seen[] = $headers;

            return new MockResponse(json_encode(['ok' => true, 'result' => ['nodeId' => 'node_a']]), ['http_code' => 200]);
        }, 'http://localhost');
        $client = new NexusdClient($http, new Signer($this->dir.'/ed.pem', $this->dir, $this->dir.'/ml.pem'), new Actor($this->createStub(Security::class), new RequestStack()));
        $client->call('node.info');
        self::assertArrayHasKey('x-nexus-signature', $seen[0]);
        self::assertArrayHasKey('x-nexus-signature-pq', $seen[0]);
    }
}
