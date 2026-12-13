<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\GitUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** ADR-0031: no credentials in Git URLs; private repositories are normalised to the ssh form of github.com. */
final class GitUrlTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function credentialUrls(): iterable
    {
        yield 'token as user' => ['https://ghp_abc@github.com/o/r.git'];
        yield 'user and token' => ['https://user:ghp_abc@github.com/o/r.git'];
        yield 'ssh with password' => ['ssh://git:secret@github.com/o/r.git'];
        yield 'ssh other user' => ['ssh://deploy@github.com/o/r.git'];
        yield 'empty password' => ['https://user:@example.org/r.git'];
    }

    #[DataProvider('credentialUrls')]
    public function testCredentialsAreRejectedPublicAndPrivate(string $url): void
    {
        foreach ([false, true] as $private) {
            try {
                GitUrl::normalize($url, $private);
                self::fail('accepted '.$url);
            } catch (\InvalidArgumentException $e) {
                self::assertSame(GitUrl::CREDENTIALS, $e->getMessage());
            }
        }
        self::assertTrue(GitUrl::hasCredentials($url));
    }

    public function testPublicUrlsStayAsTyped(): void
    {
        self::assertSame('https://github.com/o/r', GitUrl::normalize('https://github.com/o/r', false));
        self::assertSame('ssh://git@example.org/r.git', GitUrl::normalize('ssh://git@example.org/r.git', false));
        self::assertFalse(GitUrl::hasCredentials('ssh://git@github.com/o/r.git'));
        self::assertFalse(GitUrl::hasCredentials('https://github.com/o/r'));
    }

    public function testPrivateUrlsAreNormalisedToTheCanonicalSshForm(): void
    {
        $want = 'ssh://git@github.com/owner/repo.git';
        foreach (['git@github.com:owner/repo.git', 'git@github.com:owner/repo', 'https://github.com/owner/repo', 'https://github.com/owner/repo.git/', 'ssh://git@github.com/owner/repo.git'] as $in) {
            self::assertSame($want, GitUrl::normalize($in, true), $in);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function badUrls(): iterable
    {
        yield 'other host (private)' => ['https://gitlab.com/o/r.git', GitUrl::PRIVATE_HOST];
        yield 'port (private)' => ['ssh://git@github.com:2222/o/r.git', GitUrl::PRIVATE_HOST];
        yield 'deep path (private)' => ['https://github.com/o/r/tree/main', GitUrl::PRIVATE_HOST];
        yield 'dot dot' => ['git@github.com:../r.git', GitUrl::INVALID];
        yield 'leading dash' => ['-oProxyCommand=x', GitUrl::INVALID];
        yield 'local path' => ['file:///etc', GitUrl::INVALID];
        yield 'space' => ["https://github.com/o/r x", GitUrl::INVALID];
    }

    #[DataProvider('badUrls')]
    public function testBadUrlsAreRejected(string $url, string $why): void
    {
        try {
            GitUrl::normalize($url, true);
            self::fail('accepted '.$url);
        } catch (\InvalidArgumentException $e) {
            self::assertSame($why, $e->getMessage());
        }
    }

    public function testScrubHidesCredentialsButKeepsTheGitUser(): void
    {
        self::assertSame('https://***@github.com/o/r.git', GitUrl::scrub('https://user:ghp_abc@github.com/o/r.git'));
        self::assertSame('fatal: https://***@github.com/x failed', GitUrl::scrub('fatal: https://tok@github.com/x failed'));
        self::assertSame('ssh://git@github.com/o/r.git', GitUrl::scrub('ssh://git@github.com/o/r.git'));
    }
}
