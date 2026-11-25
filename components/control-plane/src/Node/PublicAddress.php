<?php

declare(strict_types=1);

namespace App\Node;

use App\Api\ProblemException;

/** Validation of the public addresses of a server: no private, loopback, link-local, carrier-grade NAT, documentation or other reserved ranges. */
final class PublicAddress
{
    private const HOSTNAME = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/';

    public static function isPublicIPv4(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        $n = ip2long($ip);
        foreach (['100.64.0.0/10', '192.0.0.0/24', '192.0.2.0/24', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24'] as $cidr) {
            [$base, $bits] = explode('/', $cidr);
            $mask = -1 << (32 - (int) $bits);
            if (($n & $mask) === (ip2long($base) & $mask)) {
                return false;
            }
        }

        return true;
    }

    public static function isPublicIPv6(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        $bin = inet_pton($ip);

        // only global unicast 2000::/3, minus documentation 2001:db8::/32
        return $bin !== false && (ord($bin[0]) & 0xE0) === 0x20 && !str_starts_with(bin2hex($bin), '20010db8');
    }

    public static function isHostname(string $h): bool
    {
        return strlen($h) <= 253 && preg_match(self::HOSTNAME, $h) === 1;
    }

    /** @throws ProblemException 422 */
    public static function ipv4(?string $v): ?string
    {
        $v = $v === null ? null : trim($v);

        return $v === null || $v === '' ? null : (self::isPublicIPv4($v) ? $v : throw ProblemException::invalid('publicIPv4', 'public IPv4 address'));
    }

    /** @throws ProblemException 422 */
    public static function ipv6(?string $v): ?string
    {
        $v = $v === null ? null : strtolower(trim($v));

        return $v === null || $v === '' ? null : (self::isPublicIPv6($v) ? $v : throw ProblemException::invalid('publicIPv6', 'public IPv6 address'));
    }

    /** @throws ProblemException 422 */
    public static function hostname(?string $v): ?string
    {
        $v = $v === null ? null : strtolower(rtrim(trim($v), '.'));

        return $v === null || $v === '' ? null : (self::isHostname($v) ? $v : throw ProblemException::invalid('publicHostname', 'hostname'));
    }
}
