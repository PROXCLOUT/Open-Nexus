<?php

declare(strict_types=1);

namespace App\Security;

/**
 * `APP_SECRET` derives the AES key of the stored secrets (environment variables, database passwords) and the HMAC key of the re-authentication
 * tokens. The repository ships a public default for development; in `prod` the control plane must not start with it, nor with a weak or short
 * value (B-08). `dev` keeps working, `test` has its own value.
 */
final class AppSecretGuard
{
    public const MIN_LENGTH = 32;
    /** Values that are in the repository or in documentation, compared case-insensitively */
    private const KNOWN = ['dev-only-secret-change-me', '$ecretf0rt3st', 'changeme', 'change-me', 'secret', 'your-secret-here', 'ThisTokenIsNotSoSecretChangeIt'];

    /** @throws \RuntimeException in `prod` when the secret is not fit for use */
    public static function assertUsable(string $environment, string $secret): void
    {
        if ($environment !== 'prod') {
            return;
        }
        if (($why = self::weakness($secret)) !== null) {
            throw new \RuntimeException('APP_SECRET is not fit for production ('.$why.'). Set a random value of at least '.self::MIN_LENGTH.' characters as a real environment variable, e.g. `openssl rand -base64 48` (see README, "APP_SECRET").');
        }
    }

    /** The reason a secret is unfit, or null */
    public static function weakness(string $secret): ?string
    {
        $lower = strtolower($secret);
        foreach (self::KNOWN as $known) {
            if ($lower === strtolower($known)) {
                return 'it is the default value from the repository';
            }
        }
        if (str_contains($lower, 'change-me') || str_contains($lower, 'changeme') || str_contains($lower, 'dev-only')) {
            return 'it looks like a placeholder';
        }
        if (strlen($secret) < self::MIN_LENGTH) {
            return 'shorter than '.self::MIN_LENGTH.' characters';
        }
        if (count(array_unique(str_split($secret))) < 10) {
            return 'too few different characters';
        }

        return null;
    }
}
