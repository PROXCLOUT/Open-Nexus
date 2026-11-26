<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Security\Role;

/**
 * Mailbox, alias, forward, autoresponder, app password, spam and quarantine operations of a mail domain: the owner succeeds, a foreign
 * customer gets 404, a read-only member (`mail.read`, no `mail.manage`) gets 403 on every change, customers never reach the mail server queue.
 */
final class MailAuthzTest extends HostingTestCase
{
    /** @return array{server: array<string, mixed>, domain: string, box: string} server, mail domain id, mailbox id */
    private function mailbox(): array
    {
        $job = $this->api('POST', '/mail/servers', $this->operator, ['name' => 'Mail 1', 'type' => 'local-cell', 'hostname' => 'mail.nexus-host.example', 'isDefault' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $server = $this->api('GET', '/mail/servers/'.$job['resource']['id'], $this->operator);
        $job = $this->api('POST', '/mail/domains', $this->owner, ['domain' => 'alpha.example', 'subscriptionId' => $this->subscription->getId()]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $domain = $this->api('GET', '/mail/domains/'.$job['resource']['id'], $this->owner);
        $job = $this->api('POST', '/mail/domains/'.$domain['id'].'/mailboxes', $this->owner, ['localPart' => 'info', 'password' => 'a-very-long-secret-password']);
        self::assertSame('succeeded', $job['status'], json_encode($job));

        return ['server' => $server, 'domain' => $domain['id'], 'box' => $job['resource']['id']];
    }

    public function testMailboxOperations(): void
    {
        $ids = $this->mailbox();
        $domain = '/mail/domains/'.$ids['domain'];
        $box = '/mail/domains/'.$ids['domain'].'/mailboxes/'.$ids['box'];
        $reader = $this->user('reader@example.test');
        $this->member($reader, $this->subscription, Role::Readonly);

        $this->api('GET', $box.'/autoresponder', $this->owner);
        self::assertSame(200, $this->statusCode());
        $this->api('PUT', $box.'/autoresponder', $this->owner, ['enabled' => true, 'subject' => 'Away', 'body' => 'Back soon']);
        self::assertSame(200, $this->statusCode());
        $this->api('GET', $box.'/forward', $this->owner);
        self::assertSame(200, $this->statusCode());
        $this->api('PUT', $box.'/forward', $this->owner, ['enabled' => false]);
        self::assertSame(200, $this->statusCode());
        $this->api('GET', $box.'/groupware', $this->owner);
        self::assertSame(200, $this->statusCode());
        $app = $this->api('POST', $box.'/app-passwords', $this->owner, ['name' => 'Phone']);
        self::assertSame(201, $this->statusCode(), json_encode($app));
        $list = $this->api('GET', $box.'/app-passwords', $this->owner);
        self::assertCount(1, $list['items']);
        self::assertStringNotContainsString($app['password'], json_encode($list), 'the secret is shown once');
        $updated = $this->api('PATCH', $box, $this->owner, ['displayName' => 'Info Team']);
        self::assertSame(200, $this->statusCode(), json_encode($updated));

        // read-only members read, but change nothing
        foreach (['/autoresponder', '/forward', '/groupware', '/app-passwords'] as $suffix) {
            $this->api('GET', $box.$suffix, $reader);
            self::assertSame(200, $this->statusCode(), 'reader GET '.$suffix);
        }
        $writes = [['PATCH', $box, ['displayName' => 'x']], ['DELETE', $box, ['confirm' => true]], ['PUT', $box.'/autoresponder', ['enabled' => false]], ['PUT', $box.'/forward', ['enabled' => false]], ['POST', $box.'/app-passwords', ['name' => 'x']], ['DELETE', $box.'/app-passwords/'.$app['id'], []]];
        foreach ($writes as [$method, $path, $body]) {
            $this->api($method, $path, $reader, $body);
            self::assertSame(403, $this->statusCode(), 'reader '.$method.' '.$path);
        }
        // another customer cannot even tell that the mailbox exists
        foreach (array_merge([['GET', $box.'/autoresponder', []], ['GET', $box.'/forward', []], ['GET', $box.'/groupware', []], ['GET', $box.'/app-passwords', []]], $writes) as [$method, $path, $body]) {
            $this->api($method, $path, $this->other, $body);
            self::assertSame(404, $this->statusCode(), 'other '.$method.' '.$path);
        }

        $this->api('DELETE', $box.'/app-passwords/'.$app['id'], $this->owner);
        self::assertSame(204, $this->statusCode());
        $plan = $this->api('DELETE', $box, $this->owner);
        self::assertSame(200, $this->statusCode(), 'without confirm the owner only gets the plan');
        self::assertTrue($plan['destructive']);
        $this->api('DELETE', $box, $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame('pending_deletion', $this->api('GET', $domain.'/mailboxes', $this->owner)['items'][0]['status'], 'mailboxes are only marked');
    }

    public function testAliasSpamAndQuarantineOperations(): void
    {
        $ids = $this->mailbox();
        $domain = '/mail/domains/'.$ids['domain'];
        $reader = $this->user('reader@example.test');
        $this->member($reader, $this->subscription, Role::Readonly);

        $alias = $this->api('POST', $domain.'/aliases', $this->owner, ['source' => 'sales', 'destinations' => ['info@alpha.example']]);
        self::assertSame(201, $this->statusCode(), json_encode($alias));
        self::assertSame(1, $this->api('GET', $domain.'/aliases', $this->owner)['total']);
        $this->api('PATCH', $domain.'/aliases/'.$alias['id'], $this->owner, ['destinations' => ['a@alpha.example']]);
        self::assertSame(200, $this->statusCode());
        $this->api('GET', $domain.'/spam', $this->owner);
        self::assertSame(200, $this->statusCode());
        $this->api('POST', $domain.'/quarantine/q1/release', $this->owner);
        self::assertSame(404, $this->statusCode(), 'an unknown quarantine entry');
        $this->api('GET', $domain.'/spam/stats?days=7', $this->owner);
        self::assertSame(200, $this->statusCode());
        $this->api('GET', $domain.'/quarantine', $this->owner);
        self::assertSame(200, $this->statusCode());

        foreach (['/aliases', '/spam', '/spam/stats', '/quarantine'] as $suffix) {
            $this->api('GET', $domain.$suffix, $reader);
            self::assertSame(200, $this->statusCode(), 'reader GET '.$suffix);
            $this->api('GET', $domain.$suffix, $this->other);
            self::assertSame(404, $this->statusCode(), 'other GET '.$suffix);
        }
        $writes = [['PATCH', $domain.'/aliases/'.$alias['id'], ['destinations' => ['x@alpha.example']]], ['DELETE', $domain.'/aliases/'.$alias['id'], ['confirm' => true]], ['POST', $domain.'/quarantine/q1/release', []], ['DELETE', $domain.'/quarantine/q1', []]];
        foreach ($writes as [$method, $path, $body]) {
            $this->api($method, $path, $reader, $body);
            self::assertSame(403, $this->statusCode(), 'reader '.$method.' '.$path);
            $this->api($method, $path, $this->other, $body);
            self::assertSame(404, $this->statusCode(), 'other '.$method.' '.$path);
        }
        self::assertSame(1, $this->api('GET', $domain.'/aliases', $this->owner)['total'], 'the alias survived');

        $this->api('DELETE', $domain.'/aliases/'.$alias['id'], $this->owner, ['confirm' => true]);
        self::assertContains($this->statusCode(), [200, 202, 204]);
    }

    public function testMailServerQueueIsOperatorsOnly(): void
    {
        $ids = $this->mailbox();
        $queue = '/mail/servers/'.$ids['server']['id'].'/queue';
        foreach ([['GET', $queue.'/messages'], ['POST', $queue.'/actions']] as [$method, $path]) {
            $this->api($method, $path, $this->owner, ['action' => 'flush']);
            self::assertSame(403, $this->statusCode(), 'customer '.$method);
            $this->api($method, $path, $this->other, ['action' => 'flush']);
            self::assertSame(403, $this->statusCode(), 'other customer '.$method);
        }
        $messages = $this->api('GET', $queue.'/messages', $this->operator);
        self::assertSame(200, $this->statusCode(), json_encode($messages));
        $this->api('POST', $queue.'/actions', $this->operator, ['action' => 'flush']);
        self::assertContains($this->statusCode(), [200, 202]);
        $ro = $this->user('ro-op@example.test', operator: true, operatorRole: 'readonly');
        $this->api('GET', $queue.'/messages', $ro);
        self::assertSame(200, $this->statusCode());
        $this->api('POST', $queue.'/actions', $ro, ['action' => 'flush']);
        self::assertSame(403, $this->statusCode(), 'a read-only operator may not act on the queue');
    }
}
