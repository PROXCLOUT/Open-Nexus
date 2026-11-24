<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\AppSecretGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** B-08: the public default `APP_SECRET` of the repository (and weak values) never run in `prod`; `dev` and `test` keep working. */
final class AppSecretGuardTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function unfit(): iterable
    {
        yield 'repository default' => ['dev-only-secret-change-me'];
        yield 'repository default, other case' => ['DEV-ONLY-SECRET-CHANGE-ME'];
        yield 'test value' => ['$ecretf0rt3st'];
        yield 'empty' => [''];
        yield 'short' => ['a8Zk3pQ9xW'];
        yield '31 characters' => [str_repeat('aB3dE', 6).'f'];
        yield 'placeholder, long enough' => ['please-change-me-0123456789abcdefghijkl'];
        yield 'one repeated character' => [str_repeat('a', 64)];
        yield 'two characters' => [str_repeat('ab', 40)];
    }

    #[DataProvider('unfit')]
    public function testProdRefusesWeakSecrets(string $secret): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('APP_SECRET');
        AppSecretGuard::assertUsable('prod', $secret);
    }

    public function testProdAcceptsARandomSecret(): void
    {
        AppSecretGuard::assertUsable('prod', base64_encode(random_bytes(48)));
        AppSecretGuard::assertUsable('prod', bin2hex(random_bytes(16)));
        $this->addToAssertionCount(1);
    }

    public function testDevAndTestKeepWorking(): void
    {
        AppSecretGuard::assertUsable('dev', 'dev-only-secret-change-me');
        AppSecretGuard::assertUsable('test', '$ecretf0rt3st');
        $this->addToAssertionCount(1);
    }

    /** The real boot: `bin/console` in `prod` with the shipped `.env` value does not start, with an own value it does */
    public function testTheProdKernelDoesNotBootWithTheDefault(): void
    {
        $console = dirname(__DIR__, 2).'/bin/console';
        $run = static function (string $secret) use ($console): array {
            $cmd = sprintf('APP_ENV=prod APP_DEBUG=0 APP_SECRET=%s %s %s about --no-interaction 2>&1', escapeshellarg($secret), escapeshellarg(PHP_BINARY), escapeshellarg($console));
            exec($cmd, $out, $code);

            return [$code, implode("\n", $out)];
        };

        [$code, $out] = $run('dev-only-secret-change-me');
        self::assertNotSame(0, $code);
        self::assertStringContainsString('APP_SECRET is not fit for production', $out);

        [$code, $out] = $run(base64_encode(random_bytes(48)));
        self::assertStringNotContainsString('APP_SECRET is not fit for production', $out, $out);
    }
}
