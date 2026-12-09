<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Node\KeySets;
use PHPUnit\Framework\TestCase;

/** ADR-0029 MN-40: key sets {Ed25519, ML-DSA-65} as nexusd accepts them. */
final class KeySetsTest extends TestCase
{
    private static function pem(string $name): string
    {
        return (string) file_get_contents(__DIR__.'/../fixtures/'.$name);
    }

    public function testHybridSetIsValid(): void
    {
        $ed = self::pem('ed25519-public-key.txt');
        $ml = self::pem('mldsa65-public-key.txt');
        self::assertTrue(KeySets::isEd25519Pem($ed));
        self::assertTrue(KeySets::isMlDsa65Pem($ml));
        self::assertFalse(KeySets::isMlDsa65Pem($ed));
        self::assertFalse(KeySets::isEd25519Pem($ml));
        self::assertTrue(KeySets::validSet([$ed]));
        self::assertTrue(KeySets::validSet([$ed, $ml]));
        self::assertSame(64, strlen(KeySets::fingerprint([$ed, $ml])));
        self::assertSame(KeySets::fingerprint([$ed, $ml]), KeySets::fingerprint([$ml, $ed]), 'the set fingerprint is order independent');
        self::assertNotSame(KeySets::fingerprint([$ed]), KeySets::fingerprint([$ed, $ml]));
    }

    public function testInvalidSetsAreRefused(): void
    {
        $ed = self::pem('ed25519-public-key.txt');
        $ml = self::pem('mldsa65-public-key.txt');
        self::assertFalse(KeySets::validSet([]));
        self::assertFalse(KeySets::validSet([$ml]), 'an ML-DSA-65 key alone has no TLS key');
        self::assertFalse(KeySets::validSet([$ed, $ed]), 'no key twice');
        self::assertFalse(KeySets::validSet([$ed, 'nope']));
        self::assertFalse(KeySets::validSet([$ed, 42]));
        self::assertFalse(KeySets::validSet(array_fill(0, 9, $ed)));
        self::assertFalse(KeySets::validSet([$ed, $ml.$ml]), 'two blocks in one entry');
    }
}
