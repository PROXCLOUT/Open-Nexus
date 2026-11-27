<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Entity\MailDomain;
use App\Entity\Mailbox;

/** "Endgültig löschen" of a mail domain or mailbox: capability, plan, typed name, the second signature over `mail.purge_now`, same removal as the normal purge. */
final class MailPurgeNowTest extends HostingTestCase
{
    /** @return array<string, mixed> */
    private function domain(): array
    {
        $server = $this->api('POST', '/mail/servers', $this->operator, ['name' => 'Mail 1', 'type' => 'local-cell', 'hostname' => 'mail.nexus-host.example', 'isDefault' => true]);
        self::assertSame('succeeded', $server['status'], json_encode($server));
        $job = $this->api('POST', '/mail/domains', $this->owner, ['domain' => 'alpha.example', 'subscriptionId' => $this->subscription->getId()]);
        self::assertSame('succeeded', $job['status'], json_encode($job));

        return $this->api('GET', '/mail/domains/'.$job['resource']['id'], $this->owner);
    }

    /** @return array<string, mixed> */
    private function mailbox(array $domain, string $local): array
    {
        $job = $this->api('POST', "/mail/domains/{$domain['id']}/mailboxes", $this->owner, ['localPart' => $local, 'password' => 'a-very-long-secret-password']);
        self::assertSame('succeeded', $job['status'], json_encode($job));

        return $this->api('GET', "/mail/domains/{$domain['id']}/mailboxes/{$job['resource']['id']}", $this->owner);
    }

    public function testMailboxPurgeNowNeedsTheCapabilityTheTypedAddressAndItsOwnSignature(): void
    {
        $domain = $this->domain();
        $box = $this->mailbox($domain, 'info');
        $path = "/mail/domains/{$domain['id']}/mailboxes/{$box['id']}/purge-now";

        foreach ([$this->owner, $this->user('support@example.test', true, operatorRole: 'support'), $this->user('tech@example.test', true, operatorRole: 'technician')] as $denied) {
            $this->api('POST', $path, $denied, ['reason' => 'test reason']);
            self::assertSame(403, $this->statusCode());
        }
        $plan = $this->api('POST', $path, $this->operator, ['reason' => 'Kunde verlangt Löschung']);
        self::assertSame(['mail.mailbox.purge_now', true], [$plan['action'], $plan['destructive']]);
        self::assertSame(['plan.purge_now_mailbox', 'plan.purge_now_reason', 'plan.purge_now_irreversible', 'plan.purge_now_second_signature'], array_column($plan['steps'], 'key'));

        $this->api('POST', $path, $this->operator, ['reason' => 'Kunde verlangt Löschung', 'confirm' => true, 'confirmName' => 'x@alpha.example']);
        $this->assertProblem(422, 'validation.failed');
        $body = ['reason' => 'Kunde verlangt Löschung', 'confirm' => true, 'confirmName' => 'info@alpha.example'];
        $this->api('POST', $path, $this->operator, $body);
        $this->assertProblem(403, 'approval.required');
        $this->api('POST', $path, $this->operator, $body + $this->approval($this->operator, 'mail.purge', ['type' => 'mailbox', 'id' => $box['id']]));
        $this->assertProblem(403, 'approval.invalid'); // the signature of the normal purge does not skip the grace period
        self::assertNotNull($this->em->find(Mailbox::class, $box['id']));

        $job = $this->api('POST', $path, $this->operator, $body + $this->approval($this->operator, 'mail.purge_now', ['type' => 'mailbox', 'id' => $box['id']]));
        self::assertSame([202, 'succeeded'], [$this->statusCode(), $job['status']], json_encode($job));
        $this->em->clear();
        self::assertNull($this->em->find(Mailbox::class, $box['id']));
        self::assertNotNull($this->em->find(MailDomain::class, $domain['id']), 'only the mailbox goes');
        self::assertContains('mail.purge_now', $this->nexusd->log);
    }

    public function testDomainPurgeNowRemovesTheDomainWithItsMailboxesAndIsAuditedForTheCustomer(): void
    {
        $domain = $this->domain();
        $this->mailbox($domain, 'info');
        $this->mailbox($domain, 'sales');
        $path = "/mail/domains/{$domain['id']}/purge-now";
        $plan = $this->api('POST', $path, $this->operator, ['reason' => 'Domain abgegeben']);
        self::assertSame('plan.purge_now_mail_domain', $plan['steps'][0]['key']);
        self::assertSame(2, $plan['steps'][0]['params']['mailboxes']);

        $this->api('POST', $path, $this->operator, ['reason' => 'Domain abgegeben', 'confirm' => true, 'confirmName' => 'alpha.example']);
        $this->assertProblem(403, 'approval.required');
        $job = $this->api('POST', $path, $this->operator, ['reason' => 'Domain abgegeben', 'confirm' => true, 'confirmName' => 'alpha.example'] + $this->approval($this->operator, 'mail.purge_now', ['type' => 'mailDomain', 'id' => $domain['id']]));
        self::assertSame([202, 'succeeded'], [$this->statusCode(), $job['status']], json_encode($job));
        $this->em->clear();
        self::assertNull($this->em->find(MailDomain::class, $domain['id']));
        self::assertSame(0, $this->em->getRepository(Mailbox::class)->count([]));

        $seen = array_values(array_filter($this->items("/subscriptions/{$this->subscription->getId()}/audit?action=mail.domain.purged", $this->owner), static fn (array $e) => $e['action'] === 'mail.domain.purged'));
        self::assertCount(1, $seen);
        self::assertSame('Domain abgegeben', $seen[0]['metadata']['purge_reason']);
    }
}
