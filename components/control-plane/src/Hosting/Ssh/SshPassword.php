<?php

declare(strict_types=1);

namespace App\Hosting\Ssh;

use App\Api\ProblemException;
use App\System\Settings;

/**
 * Passwords of SFTP/SSH logins (FTP programs such as FileZilla). The cleartext exists only in the request that sets it (or, when generated,
 * in the one response that returns it); the control plane keeps and sends nexusd nothing but the hash.
 *
 * The hash is sha512-crypt (`$6$rounds=656000$<16 characters>$…`) made by PHP's `crypt()`: nexusd accepts yescrypt or sha512-crypt
 * (contracts/nexusd-ops.md), and PHP has no yescrypt (`crypt()` knows blowfish, sha256/512, md5, DES, not `$y$`). 656000 rounds is the
 * glibc default for sha512-crypt; the salt is 16 random characters of the crypt alphabet.
 */
final readonly class SshPassword
{
    public const MAX_LENGTH = 128;
    /** No look-alikes (0 O 1 l I), so a generated password can be read out and typed in */
    private const ALPHABET = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    private const SALT_ALPHABET = './0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
    private const GENERATED_LENGTH = 24;

    public function __construct(private Settings $settings)
    {
    }

    /**
     * Password logins on the SSH/SFTP gateway are not offered any more (operator decision 2026-12-06, hardening HP-06: keys only).
     * The setting `ssh.allowPasswordAuth` is no longer read; nexusd refuses a `passwordHash` as well (contracts/nexusd-ops.md).
     */
    public function allowed(): bool
    {
        return false;
    }

    /** @throws ProblemException 403 ssh.password_auth_disabled */
    public function assertAllowed(): void
    {
        $this->allowed() || throw new ProblemException(403, 'ssh.password_auth_disabled');
    }

    public function minLength(): int
    {
        return max(12, min(64, (int) ($this->settings->get('ssh.passwordMinLength', '16') ?? 16)));
    }

    /** @throws ProblemException 422 validation.failed */
    public function assertValid(string $password): void
    {
        $length = mb_strlen($password);
        $length >= $this->minLength() || throw ProblemException::invalid('password', 'min length '.$this->minLength());
        $length <= self::MAX_LENGTH || throw ProblemException::invalid('password', 'max length '.self::MAX_LENGTH);
    }

    /** A strong random password (24 characters, readable alphabet) */
    public function generate(): string
    {
        $out = '';
        for ($i = 0; $i < self::GENERATED_LENGTH; ++$i) {
            $out .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $out;
    }

    /** @return string `$6$rounds=656000$<salt>$<hash>` */
    public function hash(string $password): string
    {
        $salt = '';
        for ($i = 0; $i < 16; ++$i) {
            $salt .= self::SALT_ALPHABET[random_int(0, 63)];
        }
        $prefix = '$6$rounds=656000$'.$salt.'$';
        $hash = crypt($password, $prefix);
        str_starts_with($hash, $prefix) || throw new \RuntimeException('sha512-crypt is not available');

        return $hash;
    }
}
