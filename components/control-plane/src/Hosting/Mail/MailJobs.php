<?php

declare(strict_types=1);

namespace App\Hosting\Mail;

use App\Entity\Job;
use App\Entity\MailDomain;
use App\Entity\MailServer;
use App\Entity\Mailbox;
use App\Audit\Audit;
use App\Hosting\Platform;
use App\Hosting\PortForwards;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\Security\PurgeNow;
use App\Security\Secrets;
use App\System\Settings;
use Doctrine\ORM\EntityManagerInterface;

final readonly class MailJobs implements JobAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private MailDomains $domains,
        private Platform $platform,
        private PortForwards $ports,
        private Secrets $secrets,
        private Settings $settings,
        private MailHostDns $hostDns,
        private MailPurge $purge,
        private Audit $audit,
    ) {
    }

    public static function types(): array
    {
        return ['mail.server_create', 'mail.server_delete', 'mail.replication_set', 'mail.domain_enable', 'mail.domain_delete', 'mail.dkim_rotate', 'mail.dns_publish', 'mail.mailbox_create', 'mail.mailbox_password', 'mail.mailbox_delete', 'mail.domain_purge_now', 'mail.mailbox_purge_now'];
    }

    public function run(Job $job): ?array
    {
        $p = $job->getPayload();

        return match ($job->getType()) {
            'mail.server_create' => $this->serverCreate($this->em->find(MailServer::class, $p['serverId']) ?? throw new JobFailure('mailserver.not_found'), $job),
            'mail.server_delete' => $this->serverDelete($this->em->find(MailServer::class, $p['serverId']), $job),
            'mail.replication_set' => $this->replication($this->em->find(MailServer::class, $p['serverId']) ?? throw new JobFailure('mailserver.not_found'), $p['standbyServerId'], $job),
            'mail.domain_enable' => $this->domains->enable($this->domain($p['domainId']), $job),
            'mail.domain_delete' => $this->none($this->domains->disable($this->domain($p['domainId']), $job)),
            'mail.domain_purge_now' => $this->none($this->purgeDomainNow($this->domain($p['domainId']), $p, $job)),
            'mail.dkim_rotate' => $this->none($this->domains->rotate($this->domain($p['domainId']), $job)),
            'mail.dns_publish' => $this->domains->publishDns($this->domain($p['domainId']), $job),
            default => $this->mailbox($job, $p),
        };
    }

    public function failed(Job $job): void
    {
        $p = $job->getPayload();
        $setStatus = function (?object $entity, string $status): void {
            $entity?->setStatus($status);
            $this->em->flush();
        };
        match ($job->getType()) {
            'mail.server_create' => $setStatus($this->em->find(MailServer::class, $p['serverId']), 'error'),
            'mail.domain_enable' => $setStatus($this->em->find(MailDomain::class, $p['domainId']), 'error'),
            default => null,
        };
    }

    private function none(mixed $ignored): ?array
    {
        return null;
    }

    private function domain(string $id): MailDomain
    {
        $domain = $this->em->find(MailDomain::class, $id) ?? throw new JobFailure('maildomain.not_found');

        return $domain;
    }

    /** @return array<string, mixed>|null */
    private function serverCreate(MailServer $server, Job $job): ?array
    {
        if (!$server->isExternal()) {
            $node = $this->domains->node($server);
            $this->platform->ensure($node, 'mail', $job->step('cell'));
            $this->em->flush();
            // names the mail host in the cell and gives it a certificate (self-signed until the edge certificate is copied)
            $this->platform->call($node, 'mail.cert.sync', ['hostname' => $server->getHostname()], $job->step('cert'));
            $this->ports->apply($node, null, $job->step('ports'));
            $this->hostDns->publish($server, $job->step('dns')); // A/AAAA of the mail host, DNS only
        }
        $server->setStatus('online');
        $this->em->flush();

        return null;
    }

    private function serverDelete(?MailServer $server, Job $job): ?array
    {
        if ($server === null) {
            return null;
        }
        $this->em->remove($server);
        $this->em->flush();
        $server->isExternal() || $this->ports->apply($this->domains->node($server), null, $job->step('ports')); // the cell itself goes only after a backup (operator task)

        return null;
    }

    /** Primary → standby (`dsync`; transport between nodes: ADR-0029 phase 3); `null` switches it off */
    private function replication(MailServer $primary, ?string $standbyId, Job $job): ?array
    {
        $domains = $this->em->getRepository(MailDomain::class)->findBy(['server' => $primary]);
        $names = array_map(static fn (MailDomain $d) => $d->getDomain(), $domains);
        $standby = $standbyId === null ? $this->em->find(MailServer::class, $primary->getReplication()['peerServerId'] ?? '') : ($this->em->find(MailServer::class, $standbyId) ?? throw new JobFailure('mailserver.not_found'));
        if ($standby === null && $standbyId !== null) {
            throw new JobFailure('mailserver.not_found');
        }
        $primaryNode = $this->domains->node($primary);
        if ($standbyId === null) {
            $this->platform->call($primaryNode, 'mail.replication.set', ['role' => 'none', 'peer' => null, 'domains' => []], $job->step('primary'));
            $standby === null || $this->platform->call($this->domains->node($standby), 'mail.replication.set', ['role' => 'none', 'peer' => null, 'domains' => []], $job->step('standby'));
            $primary->setReplication(['role' => 'none', 'peerServerId' => null, 'status' => 'off', 'lagSeconds' => null]);
            $standby?->setReplication(['role' => 'none', 'peerServerId' => null, 'status' => 'off', 'lagSeconds' => null]);
            foreach ($domains as $d) {
                $d->setStandbyServer(null);
            }
        } else {
            $standbyNode = $this->domains->node($standby);
            $primaryNode->getId() === $standbyNode->getId() && throw new JobFailure('mail.replication_same_node');
            $peerOf = static fn (\App\Entity\Node $n): array => ['address' => (string) $n->address(), 'nodeKey' => (string) $n->getPublicKey()];
            $this->platform->call($primaryNode, 'mail.replication.set', ['role' => 'primary', 'peer' => $peerOf($standbyNode), 'domains' => $names], $job->step('primary'));
            $this->platform->call($standbyNode, 'mail.replication.set', ['role' => 'standby', 'peer' => $peerOf($primaryNode), 'domains' => $names], $job->step('standby'));
            $primary->setReplication(['role' => 'primary', 'peerServerId' => $standby->getId(), 'status' => 'syncing']);
            $standby->setReplication(['role' => 'standby', 'peerServerId' => $primary->getId(), 'status' => 'syncing']);
            foreach ($domains as $d) {
                $d->setStandbyServer($standby);
            }
        }
        $this->em->flush();

        return null;
    }

    private function markMailbox(Mailbox $mailbox, Job $job): void
    {
        $domain = $mailbox->getDomain();
        if (!$domain->getServer()->isExternal()) {
            $result = $this->platform->call($this->domains->node($domain->getServer()), 'mail.mailbox.delete', ['domain' => $domain->getDomain(), 'localPart' => $mailbox->getLocalPart()], $job->step('delete'));
            $mailbox->markDeleted(isset($result['purgeAfter']) ? new \DateTimeImmutable((string) $result['purgeAfter']) : new \DateTimeImmutable('+'.(int) ($this->settings->get('legal.pendingDeletionGraceDays') ?? 30).' days'));
        } else {
            $mailbox->markDeleted(new \DateTimeImmutable('+30 days'));
        }
        $this->em->flush();
    }

    /** "Endgültig löschen" of a domain: marked first when needed (mail stops, DNS records go), then the same purge as the scheduled one without the grace period. @param array<string, mixed> $p */
    private function purgeDomainNow(MailDomain $domain, array $p, Job $job): void
    {
        $name = $domain->getDomain();
        $domain->getStatus() === 'pending_deletion' || $this->domains->disable($domain, $job);
        $this->purge->purge($domain, $p['approval'] ?? [], $job->step('purge'), true);
        PurgeNow::audit($this->audit, $job->getActor(), 'mail.domain.purged', $name, $name, (string) $p['reason'], $job->getCustomerId(), $job->getSubscriptionId());
    }

    /** @param array<string, mixed> $p */
    private function purgeMailboxNow(Mailbox $mailbox, array $p, Job $job): void
    {
        $address = $mailbox->address();
        $mailbox->isPendingDeletion() || $this->markMailbox($mailbox, $job);
        $this->purge->purge($mailbox, $p['approval'] ?? [], $job->step('purge'), true);
        PurgeNow::audit($this->audit, $job->getActor(), 'mail.mailbox.purged', $address, $address, (string) $p['reason'], $job->getCustomerId(), $job->getSubscriptionId());
    }

    /** @param array<string, mixed> $p @return array<string, mixed>|null */
    private function mailbox(Job $job, array $p): ?array
    {
        $mailbox = $this->em->find(Mailbox::class, $p['mailboxId']);
        if ($mailbox === null) {
            if ($job->getType() === 'mail.mailbox_delete') {
                return null;
            }
            throw new JobFailure('mailbox.not_found');
        }
        $domain = $mailbox->getDomain();
        if ($job->getType() === 'mail.mailbox_delete') {
            $this->markMailbox($mailbox, $job);

            return null;
        }
        if ($job->getType() === 'mail.mailbox_purge_now') {
            $this->purgeMailboxNow($mailbox, $p, $job);

            return null;
        }
        if (($p['generate'] ?? false) === true) {
            // a one-time password: made here, only its hash is kept; the plaintext leaves once through the job's secrets
            $plain = MailPasswords::generate();
            $mailbox->setPasswordHash(MailPasswords::hash($plain), true);
            $job->setSecrets($this->secrets->encrypt(json_encode(['password' => $plain], JSON_THROW_ON_ERROR)));
            $this->em->flush();
        }
        $this->domains->pushMailbox($mailbox, $job->step('mailbox'));
        $this->em->flush();

        return ['address' => $mailbox->address()];
    }
}
