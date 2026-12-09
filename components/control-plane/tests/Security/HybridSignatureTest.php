<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\HybridSignature;
use PHPUnit\Framework\TestCase;

/** HP-08: update and vulnerability feeds with Ed25519 + ML-DSA-65; with an ML-DSA-65 key in the key set both must hold. */
final class HybridSignatureTest extends TestCase
{
    private \OpenSSLAsymmetricKey $ed;
    private \OpenSSLAsymmetricKey $ml;
    private \OpenSSLAsymmetricKey $ml2;

    protected function setUp(): void
    {
        $this->ed = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519]);
        $this->ml = self::mlKey() ?? self::markTestSkipped('openssl without ML-DSA-65');
        $this->ml2 = self::mlKey();
    }

    private static function mlKey(): ?\OpenSSLAsymmetricKey
    {
        $f = tempnam(sys_get_temp_dir(), 'ml');
        exec('openssl genpkey -provparam ml-dsa.output_formats=seed-only -algorithm ML-DSA-65 -out '.escapeshellarg($f).' 2>/dev/null', $o, $rc);
        $k = $rc === 0 ? openssl_pkey_get_private((string) file_get_contents($f)) : false;
        @unlink($f);

        return $k ?: null;
    }

    private static function pub(\OpenSSLAsymmetricKey $k): string
    {
        return openssl_pkey_get_details($k)['key'];
    }

    private static function sig(\OpenSSLAsymmetricKey $k, string $m): string
    {
        openssl_sign($m, $s, $k, 0);

        return base64_encode($s);
    }

    public function testClassicalKeySet(): void
    {
        $set = self::pub($this->ed);
        self::assertFalse(HybridSignature::requiresPq($set));
        self::assertTrue(HybridSignature::verify($set, 'feed', self::sig($this->ed, 'feed'), null));
        self::assertFalse(HybridSignature::verify($set, 'feed2', self::sig($this->ed, 'feed'), null));
    }

    public function testHybridKeySetNeedsBoth(): void
    {
        $set = self::pub($this->ed).self::pub($this->ml);
        self::assertTrue(HybridSignature::requiresPq($set));
        $ed = self::sig($this->ed, 'feed');
        self::assertTrue(HybridSignature::verify($set, 'feed', $ed, self::sig($this->ml, 'feed')));
        self::assertFalse(HybridSignature::verify($set, 'feed', $ed, null), 'ML-DSA signature stripped');
        self::assertFalse(HybridSignature::verify($set, 'feed', $ed, self::sig($this->ml2, 'feed')), 'foreign ML-DSA key');
        self::assertFalse(HybridSignature::verify($set, 'feed', $ed, self::sig($this->ml, 'other')));
        self::assertFalse(HybridSignature::verify($set, 'feed', 'AAAA', self::sig($this->ml, 'feed')), 'Ed25519 missing');
    }

    public function testKeySetIsStrict(): void
    {
        $ed = self::pub($this->ed);
        $ml = self::pub($this->ml);
        foreach ([
            'two ML-DSA keys' => $ed.$ml.self::pub($this->ml2),
            'ML-DSA only' => $ml,
            'text after' => $ed."junk\n",
            'RSA key' => self::pub(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048])),
            'empty' => '',
        ] as $name => $set) {
            self::assertNull(HybridSignature::parseKeySet($set), $name);
        }
    }
}
