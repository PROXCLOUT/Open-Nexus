<?php

declare(strict_types=1);

namespace App\SecurityOps;

/** IPv4/IPv6 addresses and ranges (CIDR) without any dependency: normalizing, containment, masking for display. */
final class Cidr
{
    /** @return array{string, int, int}|null packed network address, prefix length, address bits */
    public static function parse(string $value): ?array
    {
        $value = trim($value);
        $prefix = null;
        if (str_contains($value, '/')) {
            [$value, $rawPrefix] = explode('/', $value, 2);
            if (preg_match('/^\d{1,3}$/', $rawPrefix) !== 1) {
                return null;
            }
            $prefix = (int) $rawPrefix;
        }
        if (filter_var($value, FILTER_VALIDATE_IP) === false || ($packed = inet_pton($value)) === false) {
            return null;
        }
        $bits = strlen($packed) * 8;
        $prefix ??= $bits;
        if ($prefix > $bits) {
            return null;
        }

        return [self::mask($packed, $prefix), $prefix, $bits];
    }

    /** Canonical text: a single address without `/32` or `/128`, a range as `network/prefix`; null when invalid */
    public static function normalize(string $value): ?string
    {
        $parsed = self::parse($value);
        if ($parsed === null) {
            return null;
        }
        [$packed, $prefix, $bits] = $parsed;

        return inet_ntop($packed).($prefix === $bits ? '' : '/'.$prefix);
    }

    public static function prefix(string $value): ?int
    {
        return self::parse($value)[1] ?? null;
    }

    public static function isV6(string $value): bool
    {
        return str_contains($value, ':');
    }

    /** `$inner` (address or range) lies completely within `$outer` */
    public static function contains(string $outer, string $inner): bool
    {
        $o = self::parse($outer);
        $i = self::parse($inner);
        if ($o === null || $i === null || $o[2] !== $i[2] || $o[1] > $i[1]) {
            return false;
        }

        return self::mask($i[0], $o[1]) === $o[0];
    }

    public static function overlaps(string $a, string $b): bool
    {
        return self::contains($a, $b) || self::contains($b, $a);
    }

    /** Shown to customers: IPv4 as /24, IPv6 as /48 */
    public static function masked(string $ip): string
    {
        $parsed = self::parse($ip);
        if ($parsed === null) {
            return '';
        }
        $prefix = $parsed[2] === 32 ? 24 : 48;

        return inet_ntop(self::mask($parsed[0], min($prefix, $parsed[1]))).'/'.$prefix;
    }

    private static function mask(string $packed, int $prefix): string
    {
        $out = '';
        for ($i = 0, $n = strlen($packed); $i < $n; ++$i) {
            $keep = max(0, min(8, $prefix - $i * 8));
            $out .= chr(ord($packed[$i]) & (0xFF << (8 - $keep) & 0xFF));
        }

        return $out;
    }
}
