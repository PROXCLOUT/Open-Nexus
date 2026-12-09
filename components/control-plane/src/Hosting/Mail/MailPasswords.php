<?php

declare(strict_types=1);

namespace App\Hosting\Mail;

/** Mailbox passwords: only argon2id hashes in Dovecot format (`{ARGON2ID}$argon2id$…`) are kept or sent to nexusd; plaintext exists in memory only. */
final class MailPasswords
{
    /** 64 MiB, 4 passes, 1 lane: Dovecot reads the parameters from the hash, a library change cannot lower them */
    private const ARGON2 = ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 1];

    public static function hash(string $plain): string
    {
        return '{ARGON2ID}'.password_hash($plain, PASSWORD_ARGON2ID, self::ARGON2); // HP-19: fixed parameters
    }

    public static function verify(string $plain, string $hash): bool
    {
        return str_starts_with($hash, '{ARGON2ID}') && password_verify($plain, substr($hash, 10));
    }

    /** A random password for `oneTimePassword` (20 characters without look-alikes) */
    public static function generate(): string
    {
        return self::random('abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789', 20);
    }

    /** `xxxx-xxxx-xxxx-xxxx` for an app password */
    public static function generateApp(): string
    {
        return implode('-', str_split(self::random('abcdefghjkmnpqrstuvwxyz23456789', 16), 4));
    }

    private static function random(string $alphabet, int $length): string
    {
        $out = '';
        for ($i = 0; $i < $length; ++$i) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $out;
    }
}
