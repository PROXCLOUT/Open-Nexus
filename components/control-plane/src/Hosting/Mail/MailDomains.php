<?php

declare(strict_types=1);

namespace App\Hosting\Mail;

use App\Entity\Job;
use App\Job\JobFailure;
use App\Entity\MailDomain;
use App\Entity\MailServer;
use App\Entity\Mailbox;
use App\Entity\Node;
use App\Event\Events;
use App\Hosting\Dns\Lookup;
use App\Hosting\HostingDiagnosis;
use App\Hosting\Platform;
use App\Security\Secrets;
use App\System\Settings;
use Doctrine\ORM\EntityManagerInterface;

/** The work behind mail domains and mailboxes: everything that talks to `p-mail` (`mail.*`) and writes DNS for the domain. */
final readonly class MailDomains
{
    public function __construct(
        private EntityManagerInterface $em,
        private Platform $platform,
        private MailDns $dns,
        private Secrets $secrets,
        private Events $events,
        private Settings $settings,
        private Lookup $lookup,
        private MailPlatformSettings $platformSettings,
        private MailWebmailHosts $webmailHosts,
    ) {
    }

    public function node(MailServer $server): Node
    {
        return $this->platform->node($server->getNodeId());
    }

    /** Idempotent: nexusd call, DKIM, DNS, status. @return array{dnsRecords: list<array<string, mixed>>} */
    public function enable(MailDomain $domain, Job $job): array
    {
        $server = $domain->getServer();
        if (!$server->isExternal()) {
            $result = $this->platform->call($this->node($server), 'mail.domain.set', $this->domainArgs($domain, true), $job->step('domain.set'));
            $dkim = $result['dkim'] ?? [];
            $domain->setDkim(['selector' => (string) ($dkim['selector'] ?? 'nx1'), 'publicKey' => (string) ($dkim['publicKey'] ?? ''), 'dnsName' => (string) ($dkim['dnsName'] ?? ''), 'dnsValue' => (string) ($dkim['dnsValue'] ?? '')]);
        }
        $managed = $this->dns->publish($domain, $job->step('dns'), $job->getId());
        $domain->setDkim(['status' => $managed || $domain->getDkim()['publicKey'] === '' ? 'active' : 'pending_dns']);
        $domain->setStatus('active');
        $this->em->flush();
        $this->refreshWebmail($server);
        $this->events->publish('mail.domain_enabled', ['domain' => $domain->getDomain()], $this->ids($domain), 'mail.domain_enabled:'.$domain->getId());

        return ['dnsRecords' => $this->dns->required($domain)];
    }

    /** @param array<string, mixed> $args @param array<string, mixed> $approval */
    public function purgeCall(MailDomain $domain, array $args, string $requestId, array $approval, bool $now = false): void
    {
        // `now` = "Endgültig löschen" without the grace period: its own operation and challenge (`mail.purge_now`)
        $this->platform->call($this->node($domain->getServer()), $now ? 'mail.purge_now' : 'mail.purge', $args, $requestId, $approval);
    }

    public function dnsManageable(MailDomain $domain): bool
    {
        return $this->dns->manageable($domain);
    }

    /** @return list<array{type: string, name: string, value: string, action: string}> what `publishDns` would do */
    public function dnsPlan(MailDomain $domain): array
    {
        return $this->dns->plan($domain);
    }

    /**
     * The job `mail.dns_publish`: MX, SPF (merged with an existing one, relay aware), DMARC and DKIM into the zone (a Cloudflare zone of the account is taken over first).
     *
     * @return array{dnsRecords: list<array<string, mixed>>}
     */
    public function publishDns(MailDomain $domain, Job $job): array
    {
        $this->dns->publish($domain, $job->step('dns'), $job->getId()) || throw new JobFailure('mail.dns_not_manageable');
        $domain->getDkim()['status'] === 'pending_dns' && $domain->setDkim(['status' => 'active']);
        $this->em->flush();
        $this->finishRotation($domain, $job->step('domain.set'));

        return ['dnsRecords' => $this->dns->required($domain)];
    }

    /** The DMARC policy changed: write the records again (our DNS only) */
    public function republishDns(MailDomain $domain): void
    {
        $this->dns->publish($domain);
    }

    /** `mail.domain.set` with the current settings of the domain (DKIM stays) */
    public function push(MailDomain $domain, ?string $requestId = null): void
    {
        $domain->getServer()->isExternal() || $this->platform->call($this->node($domain->getServer()), 'mail.domain.set', $this->domainArgs($domain, false), $requestId);
    }

    /** @return array<string, mixed> */
    private function domainArgs(MailDomain $d, bool $generate): array
    {
        $server = $d->getServer();
        $relay = $server->getRelay();
        $relayArgs = ['mode' => $relay['mode']];
        if ($relay['mode'] === 'smarthost') {
            $relayArgs += ['host' => $relay['host'], 'port' => $relay['port'], 'username' => $relay['username']];
            ($relay['password'] ?? null) === null || $relayArgs['password'] = $this->secrets->decrypt($relay['password']);
        }

        $global = $this->platformSettings->get();
        $spam = $d->getSpam();
        // the virus scan is mandatory while the operator locks it, otherwise the choice of the domain counts
        $virusScan = $global['antivirus']['enabled'] && ($global['antivirus']['lockedForCustomers'] || ($spam['virusScan'] ?? true));
        $spamArgs = ['level' => $spam['level'], 'action' => $spam['action'], 'allowList' => $spam['allowList'], 'blockList' => $spam['blockList'], 'virusScan' => $virusScan];
        $spam['level'] === 'custom' && $spamArgs['score'] = (float) ($spam['score'] ?? 15);

        return [
            'domain' => $d->getDomain(), 'dkim' => ['selector' => $d->getDkim()['selector'], 'generate' => $generate], 'catchAll' => $d->getCatchAll(), 'maxMessageMB' => $global['maxMessageSizeMB'], 'relay' => $relayArgs,
            'spam' => $spamArgs, 'sendLimitPerHour' => $d->getSendLimitPerHour() ?? $server->getSendLimit(), 'dmarcReports' => true,
            'greylisting' => $global['greylisting'], 'antivirus' => ['enabled' => $global['antivirus']['enabled'], 'action' => $global['antivirus']['action']], 'quarantineRetentionDays' => $global['spam']['quarantineRetentionDays'],
        ];
    }

    /** Stops mail, removes our DNS records, marks the mailboxes; the data stays until `purge` */
    public function disable(MailDomain $domain, Job $job): void
    {
        $server = $domain->getServer();
        $purgeAfter = new \DateTimeImmutable('+'.(int) ($this->settings->get('legal.pendingDeletionGraceDays') ?? 30).' days');
        if (!$server->isExternal()) {
            $result = $this->platform->call($this->node($server), 'mail.domain.delete', ['domain' => $domain->getDomain()], $job->step('domain.delete'));
            isset($result['purgeAfter']) && $purgeAfter = new \DateTimeImmutable((string) $result['purgeAfter']);
        }
        $this->dns->unpublish($domain, $job->step('dns'));
        $domain->markDeleted($purgeAfter);
        foreach ($this->em->getRepository(Mailbox::class)->findBy(['domain' => $domain]) as $mailbox) {
            $mailbox->markDeleted($purgeAfter);
        }
        $this->em->flush();
        $this->refreshWebmail($server);
    }

    /** A pattern address (`webmail.<DOMAIN>`) follows the domains; best effort, the domain work itself must not fail because of webmail routes */
    private function refreshWebmail(MailServer $server): void
    {
        try {
            $this->webmailHosts->refresh($server);
        } catch (\Throwable) {
            // the next change of the webmail settings pushes the routes again
        }
    }

    /** New DKIM key with the next selector. With our DNS it is published and switched to at once, otherwise it waits for the record (`finishRotation`). */
    public function rotate(MailDomain $domain, Job $job): void
    {
        $old = $domain->getDkim();
        $new = 'nx'.((int) preg_replace('/\D+/', '', $old['selector']) + 1);
        $result = $this->platform->call($this->node($domain->getServer()), 'mail.dkim.rotate', ['domain' => $domain->getDomain(), 'selector' => $new], $job->step('dkim.rotate'));
        $domain->setDkim(['selector' => (string) ($result['selector'] ?? $new), 'publicKey' => (string) $result['publicKey'], 'dnsName' => (string) $result['dnsName'], 'dnsValue' => (string) $result['dnsValue'], 'status' => 'rotating', 'previousSelector' => $old['selector'], 'previousValidUntil' => gmdate('Y-m-d\TH:i:s\Z', time() + 7 * 86400), 'rotatedAt' => gmdate('Y-m-d\TH:i:s\Z')]);
        $managed = $this->dns->publish($domain, $job->step('dns'), $job->getId());
        $this->em->flush();
        $managed && $this->finishRotation($domain, $job->step('domain.set'));
    }

    /** The new selector is published: tell `p-mail` to sign with it (`mail.domain.set`). */
    public function finishRotation(MailDomain $domain, ?string $requestId = null): void
    {
        if ($domain->getDkim()['status'] !== 'rotating') {
            return;
        }
        $this->push($domain, $requestId);
        $domain->setDkim(['status' => 'active']);
        $this->em->flush();
        $this->events->publish('mail.dkim_rotated', ['domain' => $domain->getDomain(), 'selector' => (string) $domain->getDkim()['selector']], $this->ids($domain), 'mail.dkim_rotated:'.$domain->getId().':'.$domain->getDkim()['selector']);
    }

    /**
     * Checks SPF, DKIM, DMARC and MX in public DNS; PTR, blacklists and TLS stay `unknown` (DNSBL and PTR lookups are not part of this stage).
     *
     * @return array<string, mixed> `MailDeliverability`
     */
    public function check(MailDomain $domain): array
    {
        $name = $domain->getDomain();
        $txt = fn (string $host): array => $this->lookup->records($host, 'TXT');
        $find = static fn (array $values, string $prefix): ?string => array_values(array_filter($values, static fn (string $v) => str_starts_with($v, $prefix)))[0] ?? null;
        $dkim = $domain->getDkim();
        $dkimName = MailDns::dkimName($domain);
        $dkimFound = $find($txt($dkimName), 'v=DKIM1');
        if ($dkimFound !== null && $domain->getDkim()['status'] === 'rotating') {
            $this->finishRotation($domain);
        }
        $spf = $find($txt($name), 'v=spf1');
        $relay = $this->dns->relay($domain);
        $spfOk = MailSpf::allows($spf, true, null) || ($relay['include'] !== null && MailSpf::allows($spf, false, $relay['include'])); // our server, or the relay it sends through
        $manageable = $this->dns->manageable($domain);
        $context = $manageable ? ['mailDomainId' => $domain->getId()] : []; // no id, no call: nothing is offered that cannot work
        $reachable = $this->dns->reachable($domain);
        $dmarc = $find($txt('_dmarc.'.$name), 'v=DMARC1');
        $mx = array_values(array_filter($this->lookup->records($name, 'MX'), fn (string $r) => str_ends_with($r, ' '.$domain->getServer()->getHostname())));
        $ptr = $domain->getServer()->toArray(0)['ptr'];

        $checks = [
            ['id' => 'spf', 'status' => $spfOk ? 'green' : 'red', 'expected' => $this->dns->spf($domain), 'found' => $spf, 'evidence' => null, 'diagnosis' => $spfOk ? null : HostingDiagnosis::of('mail.spf_invalid', ['found' => (string) $spf], $context)],
            ['id' => 'dkim', 'status' => $dkimFound !== null ? 'green' : 'red', 'expected' => $dkim['dnsValue'] === '' ? null : $dkimName, 'found' => $dkimFound, 'evidence' => null, 'diagnosis' => $dkimFound === null ? HostingDiagnosis::of('mail.dkim_missing', ['selector' => (string) $dkim['selector']], $context) : null],
            ['id' => 'dmarc', 'status' => $dmarc !== null ? 'green' : 'yellow', 'expected' => 'v=DMARC1; p='.$domain->getDmarcPolicy(), 'found' => $dmarc, 'evidence' => null, 'diagnosis' => $dmarc === null ? HostingDiagnosis::of('mail.dmarc_missing', [], $context) : null],
            ['id' => 'mx', 'status' => $mx !== [] ? 'green' : ($reachable ? 'red' : 'yellow'), 'expected' => $domain->getServer()->getHostname(), 'found' => $mx[0] ?? null, 'evidence' => null, 'diagnosis' => $mx === [] && !$reachable ? HostingDiagnosis::of('mail.incoming_unreachable', ['host' => $domain->getServer()->getHostname()]) : null],
            ['id' => 'ptr', 'status' => match ($ptr['status']) { 'ok' => 'green', 'unknown' => 'unknown', default => 'red' }, 'expected' => $ptr['expected'], 'found' => $ptr['found'], 'evidence' => null, 'diagnosis' => null],
            ['id' => 'blacklist', 'status' => 'unknown', 'expected' => null, 'found' => null, 'evidence' => null, 'diagnosis' => null],
            ['id' => 'tls', 'status' => 'unknown', 'expected' => null, 'found' => null, 'evidence' => null, 'diagnosis' => null],
        ];
        $core = array_column(array_slice($checks, 0, 4), 'status');
        $status = in_array('red', $core, true) ? 'red' : (in_array('yellow', $core, true) ? 'yellow' : 'green');
        $before = $domain->getDeliverability()['status'];
        $domain->setDeliverability($status, $checks);
        $this->em->flush();
        if ($status !== 'green' && $before !== $status) {
            foreach ($checks as $c) {
                if (in_array($c['status'], ['yellow', 'red'], true)) {
                    $this->events->publish('mail.deliverability_degraded', ['domain' => $name, 'check' => $c['id'], 'status' => $c['status']], $this->ids($domain), 'mail.deliverability_degraded:'.$domain->getId().':'.$c['id'].':'.date('Ymd'));
                }
            }
        }

        return $this->deliverability($domain);
    }

    /** @return array<string, mixed> */
    public function deliverability(MailDomain $domain): array
    {
        $d = $domain->getDeliverability();

        return ['mailDomainId' => $domain->getId(), 'domain' => $domain->getDomain(), 'status' => $d['status'], 'checks' => $d['checks'], 'checkedAt' => $d['checkedAt'] ?? gmdate('Y-m-d\TH:i:s\Z')];
    }

    /** `mail.mailbox.set` with the whole state of the mailbox (hash only when given) @return array<string, mixed> */
    public function pushMailbox(Mailbox $mailbox, ?string $requestId = null): array
    {
        $domain = $mailbox->getDomain();
        if ($domain->getServer()->isExternal()) {
            return [];
        }
        $args = ['domain' => $domain->getDomain(), 'localPart' => $mailbox->getLocalPart(), 'quotaMB' => $mailbox->getQuotaMB(), 'enabled' => $mailbox->isEnabled(), 'sendLimitPerHour' => $mailbox->getSendLimitPerHour(), 'displayName' => $mailbox->getDisplayName() ?? ''];
        $mailbox->getPasswordHash() === null || $args['passwordHash'] = $mailbox->getPasswordHash();
        $forward = $mailbox->getForward();
        if ($forward['enabled']) {
            $args['forward'] = $forward['destinations'];
            $args['forwardKeepCopy'] = $forward['keepCopy'];
        }
        $auto = $mailbox->getAutoresponder();
        $auto['enabled'] && $args['autoresponder'] = array_filter(['enabled' => true, 'subject' => $auto['subject'], 'body' => $auto['body'], 'from' => $auto['from'], 'until' => $auto['until']], static fn ($v) => $v !== null);
        $result = $this->platform->call($this->node($domain->getServer()), 'mail.mailbox.set', $args, $requestId);
        isset($result['usedMB']) && $mailbox->setUsedMB((int) $result['usedMB']);

        return $result;
    }

    /** @return array<string, string> */
    public function ids(MailDomain $domain): array
    {
        return ['customerId' => $domain->customerId(), 'subscriptionId' => (string) $domain->subscriptionId()];
    }
}
