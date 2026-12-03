<?php

declare(strict_types=1);

namespace App\Tests\Console;

use App\Tests\ApiTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Real VPS 2026-12-03: the first install stopped after the operator was created, before the one-time password was shown.
 * `nexus:user:reset-link` recovers from the console with the normal reset flow.
 */
final class UserResetLinkCommandTest extends ApiTestCase
{
    public function testTheConsolePrintsAOneTimeLinkThatSetsANewPassword(): void
    {
        $this->user('ops@example.test', operator: true);
        $tester = new CommandTester((new Application($this->client->getKernel()))->find('nexus:user:reset-link'));

        self::assertSame(1, $tester->execute(['email' => 'nobody@example.test']));
        self::assertSame(0, $tester->execute(['email' => 'OPS@example.test']));
        self::assertMatchesRegularExpression('~https?://[^/\s]+/set-password#token=([a-f0-9]{64})~', $tester->getDisplay());
        preg_match('~#token=([a-f0-9]{64})~', $tester->getDisplay(), $m);

        $this->rawApi('POST', '/auth/set-password', ['token' => $m[1], 'password' => 'a-long-password-9']);
        self::assertSame(200, $this->statusCode());
        $this->rawApi('POST', '/auth/set-password', ['token' => $m[1], 'password' => 'another-long-pass-1']);
        self::assertNotSame(200, $this->statusCode(), 'the link works once');
        $login = $this->rawApi('POST', '/auth/login', ['email' => 'ops@example.test', 'password' => 'a-long-password-9']);
        self::assertSame(200, $this->statusCode(), json_encode($login));
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM audit_events WHERE action = 'password.reset.created'"));
    }
}
