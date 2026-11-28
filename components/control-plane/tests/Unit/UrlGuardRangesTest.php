<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Notification\Delivery\UnsafeWebhookUrl;
use App\Notification\Delivery\UrlGuard;
use PHPUnit\Framework\TestCase;

/**
 * Security checkpoint 2 (ST-09, securitytesting.md 2.3): the one address check behind webhooks, automations, monitors, integrations and AI providers.
 * Everything that is not a public unicast address is refused: nexusd on loopback, the metadata service, the cell network, and the address
 * forms that only wrap such a target (IPv4-mapped, NAT64, 6to4).
 */
final class UrlGuardRangesTest extends TestCase
{
    public function testAddressesThatAreNoPublicServerAreRefused(): void
    {
        $refused = [
            '127.0.0.1', '0.0.0.0', '10.77.0.1', '10.77.0.7', '172.16.0.1', '192.168.1.1', '169.254.169.254', '100.64.0.1', '100.100.100.200',
            '192.0.0.1', '198.18.0.1', '198.19.255.255', '192.88.99.1', '224.0.0.1', '239.255.255.250', '240.0.0.1', '255.255.255.255',
            '::', '::1', '::127.0.0.1', '::ffff:127.0.0.1', '::ffff:169.254.169.254', '0:0:0:0:0:ffff:a9fe:a9fe', 'fe80::1', 'fc00::1', 'fd00::1', 'ff02::1',
            '64:ff9b::7f00:1', '64:ff9b::a9fe:a9fe', '64:ff9b::a4d:1', '2002:7f00:1::', '2002:a9fe:a9fe::1', '2001:0:7f00:1::',
        ];
        foreach ($refused as $ip) {
            self::assertFalse(UrlGuard::isPublic($ip), $ip);
        }
        foreach (['8.8.8.8', '93.184.216.34', '2606:4700::1111', '::ffff:8.8.8.8', '64:ff9b::808:808', '2002:808:808::1'] as $ip) {
            self::assertTrue(UrlGuard::isPublic($ip), $ip);
        }
    }

    public function testUrlsThatPointAtTheHostItselfAreRefused(): void
    {
        $guard = new UrlGuard(false, static fn (string $host): array => match ($host) {
            'rebind.example' => ['93.184.216.34', '127.0.0.1'], // one private answer is enough
            'metadata.example' => ['169.254.169.254'],
            default => ['93.184.216.34'],
        });
        $refused = [
            'https://127.0.0.1:7710/v1/health' => 'private', 'https://[::1]:7710/' => 'private', 'https://[::ffff:7f00:1]/' => 'private',
            'https://169.254.169.254/latest/meta-data/' => 'private', 'https://10.77.0.1/' => 'private', 'https://[64:ff9b::7f00:1]/' => 'private',
            'https://rebind.example/' => 'private', 'https://metadata.example/' => 'private',
            'http://example.org/' => 'scheme', 'gopher://example.org/' => 'scheme', 'file:///etc/passwd' => 'host',
            'https://user:pw@example.org/' => 'host',
        ];
        foreach ($refused as $url => $reason) {
            try {
                $guard->check($url);
                self::fail("{$url} was accepted");
            } catch (UnsafeWebhookUrl $e) {
                self::assertSame($reason, $e->reason, $url);
            }
        }
        self::assertSame(['host' => 'example.org', 'ips' => ['93.184.216.34']], $guard->check('https://example.org/hook'));
    }
}
