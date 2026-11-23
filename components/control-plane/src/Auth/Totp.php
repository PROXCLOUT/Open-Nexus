<?php

declare(strict_types=1);

namespace App\Auth;

/** TOTP (RFC 6238, HMAC-SHA1, 30 s, 6 digits) and the Base32 of RFC 4648; compares in constant time. */
final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    public const PERIOD = 30;
    public const DIGITS = 6;

    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    public static function base32Encode(string $raw): string
    {
        $bits = '';
        foreach (str_split($raw) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }

    public static function base32Decode(string $text): string
    {
        $bits = '';
        foreach (str_split(strtoupper(rtrim($text, '='))) as $c) {
            ($i = strpos(self::ALPHABET, $c)) === false && throw new \InvalidArgumentException('not base32');
            $bits .= str_pad(decbin($i), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            strlen($byte) === 8 && $out .= chr((int) bindec($byte));
        }

        return $out;
    }

    /** The code of a time step (RFC 4226 dynamic truncation) */
    public static function code(string $base32Secret, int $step): string
    {
        $hash = hash_hmac('sha1', pack('J', $step), self::base32Decode($base32Secret), true);
        $offset = ord($hash[19]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);

        return str_pad((string) ($value % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    public static function step(int $time): int
    {
        return intdiv($time, self::PERIOD);
    }

    /**
     * @param int|null $afterStep a step at or before this one is refused (the code was used already)
     *
     * @return int|null the time step the code belongs to, null when it is wrong (checked in constant time over the whole window)
     */
    public static function verify(string $base32Secret, string $code, int $time, int $window = 1, ?int $afterStep = null): ?int
    {
        $matched = null;
        $current = self::step($time);
        for ($i = -$window; $i <= $window; ++$i) {
            $step = $current + $i;
            if (hash_equals(self::code($base32Secret, $step), $code) && ($afterStep === null || $step > $afterStep) && $matched === null) {
                $matched = $step;
            }
        }

        return $matched;
    }

    public static function uri(string $secret, string $account, string $issuer = 'OpenNexus'): string
    {
        return 'otpauth://totp/'.rawurlencode($issuer.':'.$account).'?secret='.$secret.'&issuer='.rawurlencode($issuer).'&algorithm=SHA1&digits='.self::DIGITS.'&period='.self::PERIOD;
    }
}
