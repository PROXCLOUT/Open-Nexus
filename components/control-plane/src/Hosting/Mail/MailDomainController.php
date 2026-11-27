<?php

declare(strict_types=1);

namespace App\Hosting\Mail;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Filters;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Entity\MailDomain;
use App\Entity\MailServer;
use App\Entity\Mailbox;
use App\Entity\Subscription;
use App\Entity\User;
use App\Hosting\HostingErrors;
use App\Job\JobQueue;
use App\Auth\Approvals;
use App\Security\Access;
use App\Security\PurgeNow;
use App\Security\Visibility;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class MailDomainController extends ApiController
{
    private const HOSTNAME = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/';
    private const SPAM_ENTRY = '/^[a-z0-9._+*@-]{1,254}$/i';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly MailDomains $domains,
        private readonly JobQueue $jobs,
        private readonly MailPlatformSettings $platformSettings,
        private readonly MailWebmailHosts $webmailHosts,
        private readonly Approvals $approvals,
        #[Autowire('%env(NEXUS_BASE_DOMAIN)%')]
        private readonly string $baseDomain,
    ) {
    }

    #[Op('GET', '/mail/domains', 'listMailDomains', 'mail.read')]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $qb = Visibility::subscriptions($this->em->createQueryBuilder()->select('d')->from(MailDomain::class, 'd')->join('d.subscription', 's'), 's', $user);
        $filters = ['subscriptionId' => 's.id', 'customerId' => 'IDENTITY(s.customer)', 'status' => 'd.status'];
        $user->grants()->operator && $filters['serverId'] = 'IDENTITY(d.server)';
        Filters::apply($qb, $request, $filters);

        $page = Page::from($request)->query($qb, 'd', ['d.domain'], ['domain' => 'd.domain', 'createdAt' => 'd.createdAt'], 'domain', fn (MailDomain $d) => $this->view($d));
        if (is_string($want = $request->query->get('deliverability'))) {
            $page['items'] = array_values(array_filter($page['items'], static fn (array $d) => $d['deliverability'] === $want));
        }

        return $this->json($page);
    }

    #[Op('POST', '/mail/domains', 'createMailDomain', 'mail.manage')]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $b = Body::from($request);
        $subscription = $this->access->load(Subscription::class, $b->string('subscriptionId', 1, 26), 'mail.manage');
        $name = strtolower(rtrim($b->string('domain', 3, 253), '.'));
        preg_match(self::HOSTNAME, $name) === 1 && $name !== $this->baseDomain && !str_ends_with($name, '.'.$this->baseDomain) || throw ProblemException::invalid('domain', 'hostname');
        $this->em->getRepository(MailDomain::class)->findOneBy(['domain' => $name]) === null || throw ProblemException::conflict('mail.domain_exists');
        $server = $this->server($user->grants()->operator ? $b->optionalString('serverId', 1, 26) : null);
        $catchAll = $this->catchAll($b, $name);

        $domain = new MailDomain($subscription, $name, $server);
        $domain->change(['catchAll' => $catchAll, 'defaultQuotaMB' => $b->optionalInt('defaultQuotaMB', 50, 1048576) ?? 1024]);
        $this->em->persist($domain);
        $this->em->flush();

        return $this->accepted($this->jobs->enqueue('mail.domain_enable', $user, $name, ['domainId' => $domain->getId()], $domain, ['type' => 'maildomain', 'id' => $domain->getId()]));
    }

    #[Op('GET', '/mail/domains/{mailDomainId}', 'getMailDomain', 'mail.read')]
    public function show(string $mailDomainId): JsonResponse
    {
        return $this->json($this->view($this->access->load(MailDomain::class, $mailDomainId)));
    }

    #[Op('PATCH', '/mail/domains/{mailDomainId}', 'updateMailDomain', 'mail.manage')]
    public function update(string $mailDomainId, Request $request): JsonResponse
    {
        $domain = $this->active($this->access->load(MailDomain::class, $mailDomainId));
        $b = Body::from($request);
        $c = [];
        $b->has('catchAll') && $c['catchAll'] = $this->catchAll($b, $domain->getDomain());
        $b->has('maxMailboxes') && $c['maxMailboxes'] = $b->optionalInt('maxMailboxes', 0);
        $b->has('defaultQuotaMB') && $c['defaultQuotaMB'] = $b->int('defaultQuotaMB', 50, 1048576);
        $b->has('sendLimitPerHour') && $c['sendLimitPerHour'] = $b->optionalInt('sendLimitPerHour', 1);
        if ($b->has('dmarcPolicy')) {
            $policy = $b->string('dmarcPolicy');
            in_array($policy, ['none', 'quarantine', 'reject'], true) || throw ProblemException::invalid('dmarcPolicy', 'none, quarantine or reject');
            $c['dmarcPolicy'] = $policy;
        }
        $b->has('allowExternalForwarding') && $c['allowExternalForwarding'] = $b->optionalBool('allowExternalForwarding') ?? false;
        $domain->change($c);
        HostingErrors::guard(fn () => $this->domains->push($domain));
        isset($c['dmarcPolicy']) && $this->domains->republishDns($domain);
        $this->em->flush();

        return $this->json($this->view($domain));
    }

    #[Op('DELETE', '/mail/domains/{mailDomainId}', 'deleteMailDomain', 'mail.manage')]
    public function delete(string $mailDomainId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $domain = $this->access->load(MailDomain::class, $mailDomainId);
        $domain->getStatus() === 'pending_deletion' && throw ProblemException::conflict('mail.domain_pending_deletion');
        $steps = [['plan.mail_domain_delete', ['domain' => $domain->getDomain(), 'mailboxes' => $this->mailboxCount($domain)]]];
        $domain->isDnsManaged() && $steps[] = ['plan.mail_dns_removed', ['domain' => $domain->getDomain()]];

        return $this->planOrJob($request, new Plan('mail.domain.delete', $steps, true), fn () => $this->jobs->enqueue('mail.domain_delete', $user, $domain->getDomain(), ['domainId' => $domain->getId()], $domain, ['type' => 'maildomain', 'id' => $domain->getId()]));
    }

    /** "Endgültig löschen" (operator, `system.purge`): mail domain with all its mailboxes and their mail, without the retention period. On the mail cell nexusd wants the second signature over `mail.purge_now`. */
    #[Op('POST', '/mail/domains/{mailDomainId}/purge-now', 'purgeMailDomainNow', PurgeNow::CAPABILITY)]
    public function purgeNow(string $mailDomainId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $domain = $this->access->load(MailDomain::class, $mailDomainId);
        in_array($domain->getStatus(), ['provisioning'], true) && throw ProblemException::conflict('mail.domain_not_ready');
        $body = Body::from($request);
        $reason = PurgeNow::reason($body);
        PurgeNow::assertName($body, $domain->getDomain());
        $external = $domain->getServer()->isExternal();
        $steps = [['plan.purge_now_mail_domain', ['domain' => $domain->getDomain(), 'mailboxes' => $this->mailboxCount($domain)]], ['plan.purge_now_reason', ['reason' => $reason]]];
        $domain->isDnsManaged() && $domain->getStatus() !== 'pending_deletion' && $steps[] = ['plan.mail_dns_removed', ['domain' => $domain->getDomain()]];
        array_push($steps, 'plan.purge_now_irreversible', $external ? 'plan.purge_now_no_cell' : 'plan.purge_now_second_signature');

        return $this->planOrJob(
            $request,
            new Plan('mail.domain.purge_now', $steps, true),
            fn () => $this->jobs->enqueue('mail.domain_purge_now', $user, $domain->getDomain(), ['domainId' => $domain->getId(), 'reason' => $reason, 'approval' => $external ? [] : $this->approvals->envelope($body, $user, 'mail.purge_now', 'p-mail/'.$domain->getDomain())], $domain, ['type' => 'maildomain', 'id' => $domain->getId()]),
        );
    }

    #[Op('POST', '/mail/domains/{mailDomainId}/dkim/rotate', 'rotateMailDkim', 'mail.manage')]
    public function rotate(string $mailDomainId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $domain = $this->active($this->access->load(MailDomain::class, $mailDomainId));
        $domain->getServer()->isExternal() && throw ProblemException::conflict('mail.dkim_unsupported');
        $domain->getDkim()['status'] === 'rotating' && throw ProblemException::conflict('mail.dkim_rotating');

        return $this->planOrJob(
            $request,
            new Plan('mail.dkim.rotate', [['plan.mail_dkim_rotate', ['domain' => $domain->getDomain()]], $domain->isDnsManaged() ? 'plan.mail_dkim_dns_automatic' : 'plan.mail_dkim_dns_manual', 'plan.mail_dkim_old_valid']),
            fn () => $this->jobs->enqueue('mail.dkim_rotate', $user, $domain->getDomain(), ['domainId' => $domain->getId()], $domain, ['type' => 'maildomain', 'id' => $domain->getId()]),
        );
    }

    /** DNS records of the mail domain set automatically where the zone is ours (plan, then job `mail.dns_publish`); otherwise `409 mail.dns_not_manageable` and the records are copied by hand */
    #[Op('POST', '/mail/domains/{mailDomainId}/dns', 'publishMailDomainDns', 'mail.manage')]
    public function publishDns(string $mailDomainId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $domain = $this->active($this->access->load(MailDomain::class, $mailDomainId));
        $this->domains->dnsManageable($domain) || throw ProblemException::conflict('mail.dns_not_manageable');
        $steps = array_map(static fn (array $r) => ['plan.mail_dns_record', ['type' => $r['type'], 'name' => $r['name'], 'action' => $r['action']]], $this->domains->dnsPlan($domain));

        return $this->planOrJob($request, new Plan('mail.dns.publish', $steps), fn () => $this->jobs->enqueue('mail.dns_publish', $user, $domain->getDomain(), ['domainId' => $domain->getId()], $domain, ['type' => 'maildomain', 'id' => $domain->getId()]));
    }

    #[Op('GET', '/mail/domains/{mailDomainId}/client-setup', 'getMailClientSetup', 'mail.read')]
    public function clientSetup(string $mailDomainId): JsonResponse
    {
        $domain = $this->access->load(MailDomain::class, $mailDomainId);
        $host = $domain->getServer()->getHostname();
        $name = $domain->getDomain();

        $global = $this->platformSettings->get();
        $autoconfig = $global['autoconfigEnabled'] ? 'https://autoconfig.'.$name.'/mail/config-v1.1.xml' : null;

        return $this->json([
            'username' => '<name>@'.$name, 'imap' => ['host' => $host, 'port' => 993, 'security' => 'tls'], 'smtp' => ['host' => $host, 'port' => 587, 'security' => 'starttls'],
            'webmailUrl' => $this->webmailUrl($domain), 'autoconfigUrl' => $autoconfig, 'qrPayload' => $autoconfig,
        ]);
    }

    #[Op('GET', '/mail/domains/{mailDomainId}/spam', 'getMailSpamSettings', 'mail.read')]
    public function spam(string $mailDomainId): JsonResponse
    {
        return $this->json($this->spamView($this->access->load(MailDomain::class, $mailDomainId)));
    }

    #[Op('PUT', '/mail/domains/{mailDomainId}/spam', 'setMailSpamSettings', 'mail.manage')]
    public function setSpam(string $mailDomainId, Request $request): JsonResponse
    {
        $domain = $this->active($this->access->load(MailDomain::class, $mailDomainId));
        $b = Body::from($request);
        $level = $b->string('level');
        $action = $b->string('action');
        in_array($level, ['relaxed', 'balanced', 'strict', 'custom'], true) || throw ProblemException::invalid('level', 'relaxed, balanced, strict or custom');
        in_array($action, ['mark', 'junk_folder', 'reject'], true) || throw ProblemException::invalid('action', 'mark, junk_folder or reject');
        $score = null;
        if ($level === 'custom') {
            $raw = $b->all()['score'] ?? null;
            is_int($raw) || is_float($raw) ? $score = (float) $raw : throw ProblemException::invalid('score', 'number 3-30 for level custom');
            $score >= 3 && $score <= 30 || throw ProblemException::invalid('score', 'number 3-30 for level custom');
        }
        $locked = $this->platformSettings->antivirusLocked();
        $virusScan = $b->has('virusScan') ? ($b->optionalBool('virusScan') ?? true) : ($domain->getSpam()['virusScan'] ?? true);
        $locked && $virusScan === false && throw new ProblemException(422, 'mail.virus_scan_locked');
        $list = fn (string $key): array => array_values(array_unique(array_map(static fn ($e) => is_string($e) && preg_match(self::SPAM_ENTRY, $e) === 1 ? strtolower($e) : throw ProblemException::invalid($key, 'addresses or domains'), $b->optionalList($key, 0, 200) ?? [])));
        $domain->setSpam(['level' => $level, 'score' => $score, 'action' => $action, 'allowList' => $list('allowList'), 'blockList' => $list('blockList'), 'virusScan' => $virusScan]);
        HostingErrors::guard(fn () => $this->domains->push($domain));
        $this->em->flush();

        return $this->json($this->spamView($domain));
    }

    /** @return array<string, mixed> `MailSpamSettings` */
    private function spamView(MailDomain $domain): array
    {
        $spam = $domain->getSpam() + ['score' => null, 'virusScan' => true];
        $locked = $this->platformSettings->antivirusLocked();

        return ['virusScan' => $locked ? true : (bool) $spam['virusScan'], 'virusScanLocked' => $locked] + $spam;
    }

    #[Op('GET', '/mail/deliverability', 'listMailDeliverability', 'mail.read')]
    public function deliverability(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $qb = Visibility::subscriptions($this->em->createQueryBuilder()->select('d')->from(MailDomain::class, 'd')->join('d.subscription', 's'), 's', $user);
        Filters::apply($qb, $request, ['subscriptionId' => 's.id']);
        $page = Page::from($request)->query($qb, 'd', ['d.domain'], ['domain' => 'd.domain', 'checkedAt' => 'd.lastCheckAt'], 'domain', fn (MailDomain $d) => $this->domains->deliverability($d));
        if (is_string($status = $request->query->get('status'))) {
            $page['items'] = array_values(array_filter($page['items'], static fn (array $d) => $d['status'] === $status));
        }

        return $this->json($page);
    }

    #[Op('POST', '/mail/domains/{mailDomainId}/deliverability/check', 'checkMailDeliverability', 'mail.manage')]
    public function check(string $mailDomainId): JsonResponse
    {
        $domain = $this->access->load(MailDomain::class, $mailDomainId);
        $last = $domain->getLastCheckAt();
        $last !== null && $last > new \DateTimeImmutable('-5 minutes') && throw new ProblemException(429, 'mail.check_rate_limited', ['retryAfter' => max(1, $last->getTimestamp() + 300 - time())]);

        return $this->json(HostingErrors::guard(fn () => $this->domains->check($domain)));
    }

    private function active(MailDomain $domain): MailDomain
    {
        in_array($domain->getStatus(), ['active', 'degraded'], true) || throw ProblemException::conflict('mail.domain_not_active');

        return $domain;
    }

    private function server(?string $id): MailServer
    {
        if ($id !== null) {
            return $this->em->find(MailServer::class, $id) ?? throw new ProblemException(422, 'mail.server_unavailable');
        }
        // no server at all: say so (the operator sets one up), instead of a vague "not available"
        $this->em->getRepository(MailServer::class)->count([]) > 0 || throw ProblemException::conflict('mail.no_server');
        $server = $this->em->getRepository(MailServer::class)->findOneBy(['isDefault' => true]) ?? $this->em->getRepository(MailServer::class)->findOneBy(['status' => 'online']);

        return $server !== null && $server->getStatus() === 'online' ? $server : throw new ProblemException(422, 'mail.server_unavailable');
    }

    private function catchAll(Body $b, string $domain): ?string
    {
        $address = $b->has('catchAll') ? $b->optionalString('catchAll', 3, 254) : null;
        $address === null || filter_var($address, FILTER_VALIDATE_EMAIL) !== false || throw ProblemException::invalid('catchAll', 'e-mail address');

        return $address === null ? null : strtolower($address);
    }

    private function mailboxCount(MailDomain $domain): int
    {
        return $this->em->getRepository(Mailbox::class)->count(['domain' => $domain]);
    }

    /** @return array<string, mixed> */
    private function view(MailDomain $domain): array
    {
        $used = (int) $this->em->createQuery('SELECT COALESCE(SUM(m.usedMB), 0) FROM '.Mailbox::class.' m WHERE m.domain = :d')->setParameter('d', $domain)->getSingleScalarResult();

        return ['webmailUrl' => $this->webmailUrl($domain)] + $domain->toArray($this->mailboxCount($domain), $used, $this->access->permissions($domain, ['mail.']));
    }

    /** Address of the webmail from the global settings, null when it is not offered */
    private function webmailUrl(MailDomain $domain): ?string
    {
        $w = $this->platformSettings->get()['webmail'];
        $host = $w['enabled'] ? $this->webmailHosts->hostFor($w['url'], $domain) : null; // a pattern (`webmail.<DOMAIN>`) resolves per domain

        return $host === null ? null : 'https://'.$host.'/';
    }
}
