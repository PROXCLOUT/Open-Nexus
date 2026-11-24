<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Ai\Assistant\LogScrubber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What must never reach a KI model: secrets always, e-mail addresses always, IP addresses for customers. */
final class LogScrubberTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function secrets(): iterable
    {
        yield 'password' => ['login failed password=hunter2 user=a', 'hunter2'];
        yield 'json password' => ['{"password": "s3cr3t-value", "ok": true}', 's3cr3t-value'];
        yield 'bearer' => ['Authorization: Bearer abcdefghijklmnop12345', 'abcdefghijklmnop12345'];
        yield 'api key' => ['using api_key=sk_live_abcdef123456 now', 'sk_live_abcdef123456'];
        yield 'platform key' => ['key nxai_AbCdEfGhIjKlMnOp was used', 'nxai_AbCdEfGhIjKlMnOp'];
        yield 'jwt' => ['t=eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.abc123def456', 'eyJhbGciOiJIUzI1NiJ9'];
        yield 'url credentials' => ['connect postgres://shop:geheim99@db.internal/shop', 'geheim99'];
        yield 'hex secret' => ['hash '.'0123456789abcdef0123456789abcdef0123456789abcdef', '0123456789abcdef0123456789abcdef'];
        yield 'private key' => ["-----BEGIN PRIVATE KEY-----\nMIIEvQIBADANBgkq\n-----END PRIVATE KEY-----", 'MIIEvQIBADANBgkq'];
        yield 'email' => ['mail to max.mustermann@example.com failed', 'max.mustermann@example.com'];
    }

    #[DataProvider('secrets')]
    public function testSecretsNeverSurvive(string $line, string $secret): void
    {
        self::assertStringNotContainsString($secret, LogScrubber::scrub($line, false));
        self::assertStringNotContainsString($secret, LogScrubber::scrub($line, true));
    }

    public function testIpAddressesAreMaskedOnlyForCustomers(): void
    {
        $line = 'GET /x from 203.0.113.7 and 2001:db8::1 -> 500';
        self::assertSame('GET /x from [ip] and [ip] -> 500', LogScrubber::scrub($line, true));
        self::assertSame($line, LogScrubber::scrub($line, false));
        self::assertSame('at 12:30:45 ok [ip]', LogScrubber::scrub('at 12:30:45 ok ::1', true), 'clock times are not addresses');
    }

    public function testUsefulTextStaysAndLongLinesAreCut(): void
    {
        self::assertSame('FATAL: Out of memory (killed php-fpm worker 42)', LogScrubber::scrub('FATAL: Out of memory (killed php-fpm worker 42)', true));
        self::assertLessThanOrEqual(601, mb_strlen(LogScrubber::scrub(str_repeat('ab ', 1000), true)));
    }
}
