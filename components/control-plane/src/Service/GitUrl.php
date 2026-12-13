<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Git source URLs of services (ADR-0031). Credentials in a URL (`https://user:token@host/...`, a password, any user name but `git@` of an ssh URL)
 * are FORBIDDEN: they end up in logs, process lists and error texts. Private repositories use the deploy key of the service instead and are
 * always `ssh://git@github.com/<owner>/<repo>.git`; the scp form `git@github.com:owner/repo.git` and the https form of github.com are normalised to it.
 */
final class GitUrl
{
    public const CREDENTIALS = 'credentials';
    public const INVALID = 'invalid';
    public const PRIVATE_HOST = 'private_host';

    private const SCP = '#^git@github\.com:([A-Za-z0-9._-]+)/([A-Za-z0-9._-]+?)(?:\.git)?/?$#';
    private const GITHUB_PATH = '#^/([A-Za-z0-9._-]+)/([A-Za-z0-9._-]+?)(?:\.git)?/?$#';

    /**
     * @return string the URL to store (normalised for github.com ssh, otherwise as typed)
     *
     * @throws \InvalidArgumentException with the message CREDENTIALS, INVALID or PRIVATE_HOST
     */
    public static function normalize(string $url, bool $private): string
    {
        if (preg_match(self::SCP, $url, $m) === 1) {
            return self::canonical($m[1], $m[2]);
        }
        $parts = parse_url($url);
        if ($parts === false || str_starts_with($url, '-') || preg_match('/[\s\x00-\x1f]/', $url) === 1) {
            throw new \InvalidArgumentException(self::INVALID);
        }
        $scheme = $parts['scheme'] ?? '';
        if (!in_array($scheme, ['https', 'ssh'], true) || ($parts['host'] ?? '') === '') {
            throw new \InvalidArgumentException(self::INVALID);
        }
        if (self::userinfoForbidden($parts)) {
            throw new \InvalidArgumentException(self::CREDENTIALS);
        }
        if (!$private) {
            return $url;
        }
        if (strtolower($parts['host']) !== 'github.com' || isset($parts['port']) || isset($parts['query']) || isset($parts['fragment'])
            || preg_match(self::GITHUB_PATH, $parts['path'] ?? '', $m) !== 1 || in_array($m[1], ['.', '..'], true) || in_array($m[2], ['.', '..'], true)) {
            throw new \InvalidArgumentException(self::PRIVATE_HOST);
        }

        return self::canonical($m[1], $m[2]);
    }

    /** Does a stored or typed URL carry credentials? (Also true for what does not parse but has an `@` before the first `/` after `://`.) */
    public static function hasCredentials(string $url): bool
    {
        $parts = parse_url($url);
        if ($parts === false) {
            return preg_match('#^[a-z][a-z0-9+.-]*://[^/]*@#i', $url) === 1 && preg_match('#^ssh://git@#i', $url) !== 1;
        }

        return self::userinfoForbidden($parts);
    }

    /** The URL as an output may show it: userinfo other than `git@` of an ssh URL replaced by `***@`. */
    public static function scrub(string $text): string
    {
        return (string) preg_replace_callback('#\b([a-z][a-z0-9+.-]*)://([^/@\s]+)@#i', static fn (array $m) => strtolower($m[1]) === 'ssh' && $m[2] === 'git' ? $m[0] : $m[1].'://***@', $text);
    }

    /** @param array<string, mixed> $parts */
    private static function userinfoForbidden(array $parts): bool
    {
        if (!array_key_exists('user', $parts) && !array_key_exists('pass', $parts)) {
            return false;
        }

        return !(($parts['scheme'] ?? '') === 'ssh' && ($parts['user'] ?? null) === 'git' && !array_key_exists('pass', $parts));
    }

    private static function canonical(string $owner, string $repo): string
    {
        if (in_array($owner, ['.', '..'], true) || in_array($repo, ['.', '..'], true)) {
            throw new \InvalidArgumentException(self::INVALID);
        }

        return 'ssh://git@github.com/'.$owner.'/'.$repo.'.git';
    }
}
