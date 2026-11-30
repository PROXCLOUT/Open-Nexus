<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\AuditEvent;
use App\Entity\PasswordLink;
use App\Entity\User;
use App\Security\Role;
use App\Tests\ApiTestCase;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;

/** Links to set a password: invitation, reset, forgot password; lifecycle, expiry, reuse, enumeration, rights, audit. */
final class PasswordLinkTest extends ApiTestCase
{
    private const PW = 'a-long-password-9';

    public function testInviteWithCopyableLinkNeedsNoMailAndLogsTheUserIn(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $customer = $this->customer('Demo', $this->user('owner@example.test'));
        $mailer = $this->mails();

        $user = $this->api('POST', "/customers/{$customer->getId()}/users", $operator, ['email' => 'Neu@Example.test', 'name' => 'Neu', 'role' => 'admin', 'sendEmail' => false, 'returnLink' => true]);
        self::assertSame(201, $this->statusCode());
        self::assertSame([], $mailer->mails, 'no mail was asked for');
        self::assertSame('invite', $user['passwordLink']['purpose']);
        self::assertFalse($user['passwordLink']['emailSent']);
        self::assertMatchesRegularExpression('~^https?://[^/]+/set-password#token=[a-f0-9]{64}$~', $user['passwordLink']['url']);
        $token = $this->token($user['passwordLink']['url']);

        $info = $this->rawApi('POST', '/auth/set-password/check', ['token' => $token]);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['invite', 'neu@example.test', false], [$info['purpose'], $info['email'], $info['hasPassword']]);

        $login = $this->rawApi('POST', '/auth/set-password', ['token' => $token, 'password' => self::PW]);
        self::assertSame(200, $this->statusCode());
        $me = $this->rawApi('GET', '/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$login['token']]);
        self::assertSame('neu@example.test', $me['email']);
        $users = $this->items("/customers/{$customer->getId()}/users", $operator);
        self::assertContains('active', array_column($users, 'status'));
        self::assertNotContains('invited', array_column($users, 'status'));

        // single use
        $this->rawApi('POST', '/auth/set-password', ['token' => $token, 'password' => 'another-long-pass-1']);
        $this->assertProblem(404, 'password_link.invalid');
        $this->rawApi('POST', '/auth/set-password/check', ['token' => $token]);
        $this->assertProblem(404, 'password_link.invalid');
        $this->rawApi('POST', '/auth/login', ['email' => 'neu@example.test', 'password' => self::PW]);
        self::assertSame(200, $this->statusCode());
    }

    public function testOnlyTheHashIsStoredAndTheTokenIsNeverInTheAudit(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $customer = $this->customer('Demo', $this->user('owner@example.test'));
        $this->mails();
        $user = $this->api('POST', "/customers/{$customer->getId()}/users", $operator, ['email' => 'neu@example.test', 'role' => 'admin', 'returnLink' => true]);
        $token = $this->token($user['passwordLink']['url']);

        $row = $this->em->getRepository(PasswordLink::class)->findOneBy([]);
        self::assertSame(hash('sha256', $token), $row->getTokenHash());
        foreach ($this->em->getRepository(AuditEvent::class)->findAll() as $event) {
            self::assertStringNotContainsString($token, $event->getBody());
        }
        self::assertStringNotContainsString($token, (string) json_encode($this->items("/customers/{$customer->getId()}/users", $operator)));
    }

    public function testExpiredAndOutOfRangeLifetimes(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $customer = $this->customer('Demo', $this->user('owner@example.test'));
        $this->mails();
        $path = "/customers/{$customer->getId()}/users";

        foreach ([0, 337] as $hours) {
            $this->api('POST', $path, $operator, ['email' => 'x@example.test', 'role' => 'admin', 'returnLink' => true, 'expiresInHours' => $hours]);
            self::assertSame(422, $this->statusCode());
        }
        self::assertNull($this->em->getRepository(User::class)->findOneBy(['email' => 'x@example.test']), 'a refused request creates no account');
        $this->api('POST', $path, $operator, ['email' => 'x@example.test', 'role' => 'admin', 'sendEmail' => false]);
        self::assertSame(422, $this->statusCode(), 'neither mail nor link asked for');

        $short = $this->api('POST', $path, $operator, ['email' => 'x@example.test', 'role' => 'admin', 'returnLink' => true, 'expiresInHours' => 1]);
        self::assertEqualsWithDelta(time() + 3600, strtotime($short['passwordLink']['expiresAt']), 5);
        $default = $this->api('POST', $path, $operator, ['email' => 'y@example.test', 'role' => 'admin', 'returnLink' => true]);
        self::assertEqualsWithDelta(time() + 72 * 3600, strtotime($default['passwordLink']['expiresAt']), 5);
        $long = $this->api('POST', $path, $operator, ['email' => 'z@example.test', 'role' => 'admin', 'returnLink' => true, 'expiresInHours' => 336]);
        self::assertEqualsWithDelta(time() + 336 * 3600, strtotime($long['passwordLink']['expiresAt']), 5);

        $token = $this->token($short['passwordLink']['url']);
        $this->em->createQuery('UPDATE '.PasswordLink::class.' l SET l.expiresAt = :t')->setParameter('t', new \DateTimeImmutable('-1 minute'))->execute();
        $this->em->clear();
        $this->rawApi('POST', '/auth/set-password', ['token' => $token, 'password' => self::PW]);
        $this->assertProblem(404, 'password_link.invalid');
    }

    public function testResetLinkReplacesOlderOnesAndEndsExistingSessions(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $owner = $this->user('owner@example.test');
        $customer = $this->customer('Demo', $this->user('boss@example.test'));
        $this->em->persist(new \App\Entity\Membership($this->managed($owner), Role::Admin, $this->managed($customer)));
        $this->em->flush();
        $mailer = $this->mails();
        $session = $this->login($owner);
        $path = "/customers/{$customer->getId()}/users/{$owner->getId()}/password-link";

        $first = $this->api('POST', $path, $operator, ['returnLink' => true]);
        self::assertSame(201, $this->statusCode());
        self::assertSame('reset', $first['purpose']);
        self::assertTrue($first['emailSent']);
        self::assertCount(1, $mailer->mails);
        self::assertStringContainsString($first['url'], $mailer->mails[0]->getTextBody());
        $second = $this->api('POST', $path, $operator, ['returnLink' => true, 'sendEmail' => false]);
        self::assertNotSame($first['url'], $second['url']);

        $this->rawApi('POST', '/auth/set-password', ['token' => $this->token($first['url']), 'password' => self::PW]);
        $this->assertProblem(404, 'password_link.invalid'); // replaced by the newer one

        $this->rawApi('GET', '/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$session]);
        self::assertSame(200, $this->statusCode());
        $login = $this->rawApi('POST', '/auth/set-password', ['token' => $this->token($second['url']), 'password' => self::PW]);
        self::assertSame(200, $this->statusCode());
        self::assertArrayHasKey('token', $login);
        $this->rawApi('GET', '/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$session]);
        self::assertSame(401, $this->statusCode(), 'the old session ended with the old password');
        $this->rawApi('POST', '/auth/login', ['email' => 'owner@example.test', 'password' => 'pw']);
        self::assertSame(401, $this->statusCode());
    }

    public function testAUserWithASecondFactorStillGetsTheMfaStep(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $owner = $this->user('owner@example.test');
        $customer = $this->customer('Demo', $owner);
        $this->authenticator($owner);
        $this->mails();

        $link = $this->api('POST', "/customers/{$customer->getId()}/users/{$owner->getId()}/password-link", $operator, ['returnLink' => true, 'sendEmail' => false]);
        $result = $this->rawApi('POST', '/auth/set-password', ['token' => $this->token($link['url']), 'password' => self::PW]);
        self::assertSame(200, $this->statusCode());
        self::assertTrue($result['mfaRequired']);
        self::assertArrayNotHasKey('token', $result, 'a link is not a way around the second factor');
    }

    public function testMailFailureHandsTheLinkOver(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $customer = $this->customer('Demo', $this->user('owner@example.test'));
        static::getContainer()->set(MailerInterface::class, new class implements MailerInterface {
            public function send(RawMessage $message, ?\Symfony\Component\Mailer\Envelope $envelope = null): void
            {
                throw new \RuntimeException('smtp down');
            }
        });

        $user = $this->api('POST', "/customers/{$customer->getId()}/users", $operator, ['email' => 'neu@example.test', 'role' => 'admin']);
        self::assertSame(201, $this->statusCode());
        self::assertFalse($user['passwordLink']['emailSent']);
        self::assertStringContainsString('/set-password#token=', $user['passwordLink']['url']);
        self::assertContains('invite.link.send_failed', $this->actions());
    }

    public function testForgotPasswordIsTheSameForKnownAndUnknownAddresses(): void
    {
        $this->user('known@example.test');
        $mailer = $this->mails();

        $known = $this->rawApi('POST', '/auth/password-reset', ['email' => 'Known@Example.test']);
        $knownStatus = $this->statusCode();
        $unknown = $this->rawApi('POST', '/auth/password-reset', ['email' => 'nobody@example.test']);
        self::assertSame([202, true], [$knownStatus, $known['accepted']]);
        self::assertSame($known, $unknown);
        self::assertSame(202, $this->statusCode());
        self::assertCount(1, $mailer->mails);
        self::assertSame('known@example.test', $mailer->mails[0]->getTo()[0]->getAddress());

        $this->rawApi('POST', '/auth/password-reset', ['email' => 'known@example.test']);
        self::assertCount(1, $mailer->mails, 'no second mail within the cool-down');

        preg_match('~/set-password#token=([a-f0-9]+)~', $mailer->mails[0]->getTextBody(), $m);
        $this->rawApi('POST', '/auth/set-password', ['token' => $m[1], 'password' => self::PW]);
        self::assertSame(200, $this->statusCode());
        self::assertContains('password.reset.requested', $this->actions());
        self::assertContains('password.reset.used', $this->actions());
    }

    public function testForgotPasswordIsRateLimitedPerAddress(): void
    {
        $this->mails();
        for ($i = 0; $i < 5; ++$i) {
            $this->rawApi('POST', '/auth/password-reset', ['email' => 'nobody@example.test']);
            self::assertSame(202, $this->statusCode());
        }
        $this->rawApi('POST', '/auth/password-reset', ['email' => 'nobody@example.test']);
        self::assertSame(429, $this->statusCode());
    }

    public function testSelfServiceDoesNotReplaceALinkAnOperatorJustMade(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $owner = $this->user('owner@example.test');
        $customer = $this->customer('Demo', $owner);
        $this->mails();
        $link = $this->api('POST', "/customers/{$customer->getId()}/users/{$owner->getId()}/password-link", $operator, ['returnLink' => true, 'sendEmail' => false]);

        $this->rawApi('POST', '/auth/password-reset', ['email' => 'owner@example.test']);
        $this->rawApi('POST', '/auth/set-password', ['token' => $this->token($link['url']), 'password' => self::PW]);
        self::assertSame(200, $this->statusCode(), 'a stranger typing the address cannot kill the copied link');
    }

    public function testRightsOfOperatorsOwnersAndStrangers(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $owner = $this->user('owner@example.test');
        $admin = $this->user('admin@example.test');
        $customer = $this->customer('Demo', $owner);
        $this->em->persist(new \App\Entity\Membership($this->managed($admin), Role::Admin, $this->managed($customer)));
        $stranger = $this->user('stranger@example.test');
        $other = $this->customer('Other', $stranger);
        $shared = $this->user('shared@example.test');
        $this->em->persist(new \App\Entity\Membership($this->managed($shared), Role::Admin, $this->managed($customer)));
        $this->em->persist(new \App\Entity\Membership($this->managed($shared), Role::Admin, $this->managed($other)));
        $this->em->flush();
        $this->mails();
        $path = static fn (string $customerId, User $u) => "/customers/{$customerId}/users/{$u->getId()}/password-link";

        // another customer's owner: the customer does not exist for them, the user does not exist for the other customer
        $this->api('POST', $path($customer->getId(), $admin), $stranger, ['returnLink' => true]);
        self::assertSame(404, $this->statusCode());
        $this->api('POST', $path($other->getId(), $admin), $stranger, ['returnLink' => true]);
        self::assertSame(404, $this->statusCode());

        // an admin may link a colleague, but not an owner, and an account that also belongs to another customer only by mail
        $this->api('POST', $path($customer->getId(), $shared), $admin, ['returnLink' => true, 'sendEmail' => false]);
        $this->assertProblem(403, 'password_link.shared_user');
        $this->api('POST', $path($customer->getId(), $shared), $admin, ['sendEmail' => true]);
        self::assertSame(201, $this->statusCode());
        $this->api('POST', $path($customer->getId(), $owner), $admin, ['returnLink' => true]);
        $this->assertProblem(403, 'password_link.owner_only');
        $this->api('POST', $path($customer->getId(), $admin), $owner, ['returnLink' => true]);
        self::assertSame(201, $this->statusCode());

        // the same rules when inviting an existing account into another customer
        $this->api('POST', "/customers/{$customer->getId()}/users", $admin, ['email' => 'stranger@example.test', 'role' => 'admin', 'returnLink' => true]);
        $this->assertProblem(403, 'password_link.shared_user');

        // never an operator through a customer
        $this->api('POST', $path($customer->getId(), $operator), $owner, ['returnLink' => true]);
        self::assertSame(404, $this->statusCode());

        // a developer manages nobody
        $dev = $this->user('dev@example.test');
        $subscription = $this->subscription($customer, 'demo');
        $this->member($dev, $subscription, Role::Developer);
        $this->api('POST', $path($customer->getId(), $admin), $dev, ['returnLink' => true]);
        self::assertSame(403, $this->statusCode());
    }

    public function testSubscriptionTeamMembersGetLinksToo(): void
    {
        $owner = $this->user('owner@example.test');
        $dev = $this->user('dev@example.test');
        $customer = $this->customer('Demo', $owner);
        $subscription = $this->subscription($customer, 'demo');
        $this->member($dev, $subscription, Role::Developer);
        $other = $this->subscription($this->customer('Other', $this->user('stranger@example.test')), 'other');
        $this->mails();

        $result = $this->api('POST', "/subscriptions/{$subscription->getId()}/members/{$dev->getId()}/password-link", $owner, ['returnLink' => true]);
        self::assertSame(201, $this->statusCode());
        self::assertSame('reset', $result['purpose']);
        $this->api('POST', "/subscriptions/{$other->getId()}/members/{$dev->getId()}/password-link", $owner, ['returnLink' => true]);
        self::assertSame(404, $this->statusCode());

        $added = $this->api('POST', "/subscriptions/{$subscription->getId()}/members", $owner, ['email' => 'new@example.test', 'role' => 'editor', 'returnLink' => true]);
        self::assertSame(201, $this->statusCode());
        self::assertSame('invite', $added['passwordLink']['purpose']);
    }

    public function testOperatorLinksAreForAdministratorsOnly(): void
    {
        $admin = $this->user('admin@example.test', operator: true);
        $support = $this->user('support@example.test', operator: true, operatorRole: 'support');
        $owner = $this->user('owner@example.test');
        $this->customer('Demo', $owner);
        $this->mails();

        $result = $this->api('POST', "/system/operators/{$support->getId()}/password-link", $admin, ['returnLink' => true, 'expiresInHours' => 24]);
        self::assertSame(201, $this->statusCode());
        self::assertSame('reset', $result['purpose']);
        self::assertStringContainsString('/set-password#token=', $result['url']);
        $this->api('POST', "/system/operators/{$admin->getId()}/password-link", $support, ['returnLink' => true]);
        self::assertSame(403, $this->statusCode());
        $this->api('POST', "/system/operators/{$owner->getId()}/password-link", $admin, ['returnLink' => true]);
        $this->assertProblem(404, 'operator.not_found');
        $this->api('POST', "/system/operators/{$admin->getId()}/password-link", $owner, ['returnLink' => true]);
        self::assertSame(403, $this->statusCode());
    }

    public function testTheCustomerSeesWhatAnOperatorDidForTheirUsers(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $owner = $this->user('owner@example.test');
        $customer = $this->customer('Demo', $owner);
        $subscription = $this->subscription($customer, 'demo');
        $this->mails();

        $user = $this->api('POST', "/customers/{$customer->getId()}/users", $operator, ['email' => 'neu@example.test', 'role' => 'admin', 'returnLink' => true]);
        $token = $this->token($user['passwordLink']['url']);
        $this->rawApi('POST', '/auth/set-password', ['token' => $token, 'password' => self::PW]);

        $seen = array_column($this->items("/subscriptions/{$subscription->getId()}/audit", $owner), null, 'action');
        foreach (['invite.link.created', 'invite.link.sent', 'invite.link.used'] as $action) {
            self::assertArrayHasKey($action, $seen, $action);
        }
        self::assertSame('email+link', $seen['invite.link.created']['metadata']['delivery']);
        self::assertSame($customer->getId(), $seen['invite.link.created']['customer_id']);
        self::assertStringNotContainsString($token, (string) json_encode($seen));
    }

    /** @return list<string> */
    private function actions(): array
    {
        return array_map(static fn (AuditEvent $e) => $e->toArray()['action'], $this->em->getRepository(AuditEvent::class)->findAll());
    }

    private function token(string $url): string
    {
        self::assertSame(1, preg_match('~/set-password#token=([a-f0-9]+)$~', $url, $m));

        return $m[1];
    }

    private function mails(): object
    {
        $mailer = new class implements MailerInterface {
            /** @var list<\Symfony\Component\Mime\Email> */
            public array $mails = [];

            public function send(RawMessage $message, ?\Symfony\Component\Mailer\Envelope $envelope = null): void
            {
                $this->mails[] = $message;
            }
        };
        static::getContainer()->set(MailerInterface::class, $mailer);

        return $mailer;
    }
}
