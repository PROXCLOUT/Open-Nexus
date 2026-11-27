<?php

declare(strict_types=1);

namespace App\Hosting\Mail;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Entity\MailAlias;
use App\Entity\MailAppPassword;
use App\Entity\MailDomain;
use App\Entity\Mailbox;
use App\Entity\User;
use App\Hosting\HostingErrors;
use App\Job\JobQueue;
use App\Auth\Approvals;
use App\Security\Access;
use App\Security\PurgeNow;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Mailboxes, their passwords (hash only), app passwords and the autoresponder. Plaintext passwords are never stored, logged or audited. */
final class MailboxController extends ApiController
{
    private const LOCAL = '/^[a-z0-9]([a-z0-9._+-]{0,62}[a-z0-9])?$/';
    private const MAX_APP_PASSWORDS = 10;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly MailDomains $domains,
        private readonly JobQueue $jobs,
        private readonly Approvals $approvals,
    ) {
    }

    #[Op('GET', '/mail/domains/{mailDomainId}/mailboxes', 'listMailboxes', 'mail.read')]
    public function list(string $mailDomainId, Request $request): JsonResponse
    {
        $domain = $this->access->load(MailDomain::class, $mailDomainId);
        $qb = $this->em->createQueryBuilder()->select('m')->from(Mailbox::class, 'm')->where('m.domain = :d')->setParameter('d', $domain);
        if (is_string($status = $request->query->get('status'))) {
            $qb->andWhere('m.status = :st')->setParameter('st', $status);
        }

        return $this->json(Page::from($request)->query($qb, 'm', ['m.localPart', 'm.displayName'], ['address' => 'm.localPart', 'usedMB' => 'm.usedMB', 'createdAt' => 'm.createdAt'], 'address', static fn (Mailbox $m) => $m->toArray()));
    }

    #[Op('POST', '/mail/domains/{mailDomainId}/mailboxes', 'createMailbox', 'mail.manage')]
    public function create(string $mailDomainId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $domain = $this->managed($this->access->load(MailDomain::class, $mailDomainId));
        $b = Body::from($request);
        $local = $b->string('localPart', 1, 64);
        preg_match(self::LOCAL, $local) === 1 || throw ProblemException::invalid('localPart', self::LOCAL);
        $this->em->getRepository(Mailbox::class)->findOneBy(['domain' => $domain, 'localPart' => $local]) === null || throw ProblemException::conflict('mail.mailbox_exists');
        $this->em->getRepository(MailAlias::class)->findOneBy(['domain' => $domain, 'source' => $local]) === null || throw ProblemException::conflict('mail.alias_conflict');
        $max = $domain->getMaxMailboxes();
        $max !== null && $this->em->getRepository(Mailbox::class)->count(['domain' => $domain]) >= $max && throw ProblemException::conflict('limit.exceeded', ['limit' => 'maxMailboxes', 'max' => $max]);
        [$hash, $generate] = $this->password($b);

        $mailbox = new Mailbox($domain, $local, $b->optionalString('displayName', 1, 80), $b->optionalInt('quotaMB', 10) ?? $domain->getDefaultQuotaMB(), $b->optionalInt('sendLimitPerHour', 1));
        $hash === null || $mailbox->setPasswordHash($hash, false);
        $this->em->persist($mailbox);
        $this->em->flush();

        return $this->accepted($this->jobs->enqueue('mail.mailbox_create', $user, $mailbox->address(), ['mailboxId' => $mailbox->getId(), 'generate' => $generate], $domain, ['type' => 'mailbox', 'id' => $mailbox->getId()]));
    }

    #[Op('GET', '/mail/domains/{mailDomainId}/mailboxes/{mailboxId}', 'getMailbox', 'mail.read')]
    public function show(string $mailDomainId, string $mailboxId): JsonResponse
    {
        return $this->json($this->find($mailDomainId, $mailboxId)->toArray());
    }

    #[Op('PATCH', '/mail/domains/{mailDomainId}/mailboxes/{mailboxId}', 'updateMailbox', 'mail.manage')]
    public function update(string $mailDomainId, string $mailboxId, Request $request): JsonResponse
    {
        $mailbox = $this->editable($this->find($mailDomainId, $mailboxId));
        $b = Body::from($request);
        $c = [];
        $b->has('displayName') && $c['displayName'] = $b->optionalString('displayName', 1, 80);
        if ($b->has('quotaMB')) {
            $c['quotaMB'] = $b->int('quotaMB', 10);
            $c['quotaMB'] < $mailbox->getUsedMB() && throw ProblemException::conflict('mail.quota_below_usage');
        }
        $b->has('enabled') && $c['enabled'] = $b->optionalBool('enabled') ?? true;
        $b->has('sendLimitPerHour') && $c['sendLimitPerHour'] = $b->optionalInt('sendLimitPerHour', 1);
        $mailbox->change($c);
        HostingErrors::guard(fn () => $this->domains->pushMailbox($mailbox));
        $this->em->flush();

        return $this->json($mailbox->toArray());
    }

    #[Op('DELETE', '/mail/domains/{mailDomainId}/mailboxes/{mailboxId}', 'deleteMailbox', 'mail.manage')]
    public function delete(string $mailDomainId, string $mailboxId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $mailbox = $this->find($mailDomainId, $mailboxId);
        $mailbox->isPendingDeletion() && throw ProblemException::conflict('mail.mailbox_pending_deletion');

        return $this->planOrJob(
            $request,
            new Plan('mail.mailbox.delete', [['plan.mail_mailbox_delete', ['address' => $mailbox->address(), 'usedMB' => $mailbox->getUsedMB()]], 'plan.mail_mailbox_grace'], true),
            fn () => $this->jobs->enqueue('mail.mailbox_delete', $user, $mailbox->address(), ['mailboxId' => $mailbox->getId()], $mailbox->getDomain(), ['type' => 'mailbox', 'id' => $mailbox->getId()]),
        );
    }

    /** "Endgültig löschen" (operator, `system.purge`): the mailbox and its mail at once, without the retention period; second signature over `mail.purge_now` unless the mail server is external. */
    #[Op('POST', '/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/purge-now', 'purgeMailboxNow', PurgeNow::CAPABILITY)]
    public function purgeNow(string $mailDomainId, string $mailboxId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $mailbox = $this->find($mailDomainId, $mailboxId);
        $body = Body::from($request);
        $reason = PurgeNow::reason($body);
        PurgeNow::assertName($body, $mailbox->address());
        $domain = $mailbox->getDomain();
        $external = $domain->getServer()->isExternal();

        return $this->planOrJob(
            $request,
            new Plan('mail.mailbox.purge_now', [['plan.purge_now_mailbox', ['address' => $mailbox->address(), 'usedMB' => $mailbox->getUsedMB()]], ['plan.purge_now_reason', ['reason' => $reason]], 'plan.purge_now_irreversible', $external ? 'plan.purge_now_no_cell' : 'plan.purge_now_second_signature'], true),
            fn () => $this->jobs->enqueue('mail.mailbox_purge_now', $user, $mailbox->address(), ['mailboxId' => $mailbox->getId(), 'reason' => $reason, 'approval' => $external ? [] : $this->approvals->envelope($body, $user, 'mail.purge_now', 'p-mail/'.$domain->getDomain().'/'.$mailbox->getLocalPart())], $domain, ['type' => 'mailbox', 'id' => $mailbox->getId()]),
        );
    }

    #[Op('POST', '/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/password', 'setMailboxPassword', 'mail.manage')]
    public function setPassword(string $mailDomainId, string $mailboxId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $mailbox = $this->editable($this->find($mailDomainId, $mailboxId));
        [$hash, $generate] = $this->password(Body::from($request));
        $hash === null || $mailbox->setPasswordHash($hash, false);
        $this->em->flush();

        return $this->accepted($this->jobs->enqueue('mail.mailbox_password', $user, $mailbox->address(), ['mailboxId' => $mailbox->getId(), 'generate' => $generate], $mailbox->getDomain(), ['type' => 'mailbox', 'id' => $mailbox->getId()]));
    }

    #[Op('GET', '/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/app-passwords', 'listMailAppPasswords', 'mail.read')]
    public function appPasswords(string $mailDomainId, string $mailboxId): JsonResponse
    {
        $mailbox = $this->find($mailDomainId, $mailboxId);

        return $this->json(['items' => array_map(static fn (MailAppPassword $p) => $p->toArray(), $this->em->getRepository(MailAppPassword::class)->findBy(['mailbox' => $mailbox], ['createdAt' => 'ASC']))]);
    }

    #[Op('POST', '/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/app-passwords', 'createMailAppPassword', 'mail.manage')]
    public function createAppPassword(string $mailDomainId, string $mailboxId, Request $request): JsonResponse
    {
        $mailbox = $this->editable($this->find($mailDomainId, $mailboxId));
        $b = Body::from($request);
        $name = $b->string('name', 1, 60);
        ($b->optionalString('scope') ?? 'imap_smtp') === 'imap_smtp' || throw ProblemException::invalid('scope', 'imap_smtp');
        $this->em->getRepository(MailAppPassword::class)->count(['mailbox' => $mailbox]) >= self::MAX_APP_PASSWORDS && throw ProblemException::conflict('limit.exceeded', ['limit' => 'appPasswords', 'max' => self::MAX_APP_PASSWORDS]);
        $plain = MailPasswords::generateApp();
        $app = new MailAppPassword($mailbox, $name, substr($plain, 0, 4), MailPasswords::hash($plain));
        $this->em->persist($app);
        $this->em->flush();

        return $this->json($app->toArray() + ['password' => $plain], 201);
    }

    #[Op('DELETE', '/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/app-passwords/{appPasswordId}', 'revokeMailAppPassword', 'mail.manage')]
    public function revokeAppPassword(string $mailDomainId, string $mailboxId, string $appPasswordId): Response
    {
        $mailbox = $this->find($mailDomainId, $mailboxId);
        $app = $this->em->find(MailAppPassword::class, $appPasswordId);
        $app !== null && $app->getMailbox()->getId() === $mailbox->getId() || throw ProblemException::notFound('mailapppassword.not_found');
        $this->em->remove($app);
        $this->em->flush();

        return new Response(status: 204);
    }

    #[Op('GET', '/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/autoresponder', 'getMailAutoresponder', 'mail.read')]
    public function autoresponder(string $mailDomainId, string $mailboxId): JsonResponse
    {
        return $this->json($this->find($mailDomainId, $mailboxId)->getAutoresponder());
    }

    #[Op('PUT', '/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/autoresponder', 'setMailAutoresponder', 'mail.manage')]
    public function setAutoresponder(string $mailDomainId, string $mailboxId, Request $request): JsonResponse
    {
        $mailbox = $this->editable($this->find($mailDomainId, $mailboxId));
        $b = Body::from($request);
        $enabled = $b->optionalBool('enabled') ?? throw ProblemException::invalid('enabled', 'required');
        $subject = $b->optionalString('subject', 0, 150) ?? '';
        $body = $b->optionalString('body', 0, 4000) ?? '';
        $enabled && ($subject === '' || $body === '') && throw ProblemException::invalid($subject === '' ? 'subject' : 'body', 'required when enabled');
        $time = static fn (?string $t): ?string => $t === null ? null : (strtotime($t) === false ? throw ProblemException::invalid('from', 'RFC 3339 time') : gmdate('Y-m-d\TH:i:s\Z', strtotime($t)));
        $mailbox->setAutoresponder(['enabled' => $enabled, 'subject' => $subject, 'body' => $body, 'from' => $time($b->optionalString('from')), 'until' => $time($b->optionalString('until'))]);
        HostingErrors::guard(fn () => $this->domains->pushMailbox($mailbox));
        $this->em->flush();

        return $this->json($mailbox->getAutoresponder());
    }

    #[Op('GET', '/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/forward', 'getMailForward', 'mail.read')]
    public function showForward(string $mailDomainId, string $mailboxId): JsonResponse
    {
        return $this->json($this->find($mailDomainId, $mailboxId)->getForward());
    }

    #[Op('PUT', '/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/forward', 'setMailForward', 'mail.manage')]
    public function setForward(string $mailDomainId, string $mailboxId, Request $request): JsonResponse
    {
        $mailbox = $this->editable($this->find($mailDomainId, $mailboxId));
        $domain = $mailbox->getDomain();
        $b = Body::from($request);
        $enabled = $b->optionalBool('enabled') ?? throw ProblemException::invalid('enabled', 'required');
        $keep = $b->optionalBool('keepCopy') ?? true;
        $own = $mailbox->address();
        $targets = [];
        foreach ($enabled ? ($b->optionalList('destinations', 1, 5) ?? throw ProblemException::invalid('destinations', 'required when enabled')) : [] as $d) {
            is_string($d) && filter_var($d, FILTER_VALIDATE_EMAIL) !== false || throw ProblemException::invalid('destinations', 'e-mail addresses');
            $d = strtolower($d);
            $d === $own && throw new ProblemException(422, 'mail.alias_loop');
            substr($d, (int) strrpos($d, '@') + 1) === $domain->getDomain() || $domain->allowsExternalForwarding() || throw new ProblemException(422, 'mail.forwarding_external_forbidden');
            $targets[$d] = $d;
        }
        $mailbox->setForward(array_values($targets), $keep);
        HostingErrors::guard(fn () => $this->domains->pushMailbox($mailbox));
        $this->em->flush();

        return $this->json($mailbox->getForward());
    }

    /** @return array{string|null, bool} hash (argon2id) of the given password, and whether the job has to make a one-time password */
    private function password(Body $b): array
    {
        $plain = $b->all()['password'] ?? null;
        $one = $b->optionalBool('oneTimePassword') ?? false;
        if ($plain !== null && $one) {
            throw ProblemException::invalid('password', 'either password or oneTimePassword');
        }
        if ($one) {
            return [null, true];
        }
        is_string($plain) && mb_strlen($plain) >= 12 && mb_strlen($plain) <= 128 || throw ProblemException::invalid('password', 'length 12-128 or oneTimePassword');

        return [MailPasswords::hash($plain), false];
    }

    private function managed(MailDomain $domain): MailDomain
    {
        in_array($domain->getStatus(), ['active', 'degraded'], true) || throw ProblemException::conflict('mail.domain_not_active');
        $domain->getServer()->isManaged() || throw ProblemException::conflict('mail.mailboxes_unmanaged');

        return $domain;
    }

    private function editable(Mailbox $mailbox): Mailbox
    {
        $this->managed($mailbox->getDomain());
        $mailbox->isPendingDeletion() && throw ProblemException::conflict('mail.mailbox_pending_deletion');

        return $mailbox;
    }

    private function find(string $domainId, string $id): Mailbox
    {
        $domain = $this->access->load(MailDomain::class, $domainId);
        $mailbox = $this->em->find(Mailbox::class, $id);

        return $mailbox !== null && $mailbox->getDomain()->getId() === $domain->getId() ? $mailbox : throw ProblemException::notFound('mailbox.not_found');
    }
}
