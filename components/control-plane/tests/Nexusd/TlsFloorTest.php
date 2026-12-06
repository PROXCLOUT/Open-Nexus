<?php

declare(strict_types=1);

namespace App\Tests\Nexusd;

use App\Nexusd\TlsFloor;
use PHPUnit\Framework\TestCase;

final class TlsFloorTest extends TestCase
{
    public function testOwnHttpsEndpointsRequireTls13(): void
    {
        self::assertSame(['crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT], TlsFloor::ownEndpoint('https://10.78.0.2:7701'));
        self::assertSame(['crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT], TlsFloor::ownEndpoint('HTTPS://relay.example.com'));
    }

    public function testPlainLoopbackAndSocketEndpointsGetNoTlsOption(): void
    {
        self::assertSame([], TlsFloor::ownEndpoint('http://127.0.0.1:7720'));
        self::assertSame([], TlsFloor::ownEndpoint('unix:///run/nexusd/nexusd.sock'));
    }

    public function testExternalPeersStayAtTls12(): void
    {
        self::assertSame(['crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT], TlsFloor::external());
    }

    public function testFrameworkDefaultIsTls12ForEverythingElse(): void
    {
        $yaml = (string) file_get_contents(__DIR__.'/../../config/packages/framework.yaml');
        self::assertStringContainsString('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT', $yaml);
    }
}
