<?php

declare(strict_types=1);

namespace App\Hosting\Mail;

use App\Api\ApiController;
use App\Api\Op;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\MailDomain;
use App\Entity\MailWebmailSession;
use App\Entity\Mailbox;
use App\Entity\User;
use App\Hosting\HostingErrors;
use App\Hosting\Platform;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Webmail (Roundcube in the mail cell, ADR-0020): the panel only hands out a short-lived one-time sign-in. The token exists only in the answer;
 * the panel stores its hash and tells the mail cell the same hash (`mail.webmail.login.set`). The mailbox password is never needed, sent or stored.
 * Operators need a support grant (`x-content`, content type `mail`), see `ContentAccess`.
 */
final class MailWebmailController extends ApiController
{
    public const TTL_SECONDS = 120;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly Platform $platform,
        private readonly MailDomains $domains,
        private readonly MailPlatformSettings $settings,
        private readonly MailWebmailHosts $webmailHosts,
        private readonly Audit $audit,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
    ) {
    }

    #[Op('POST', '/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/webmail-session', 'createMailWebmailSession', 'mail.manage')]
    public function open(string $mailDomainId, string $mailboxId, #[CurrentUser] User $user): JsonResponse
    {
        $mailbox = $this->mailbox($mailDomainId, $mailboxId);
        $webmail = $this->settings->get()['webmail'];
        $webmail['enabled'] || throw ProblemException::conflict('mail.webmail_disabled');
        $domain = $mailbox->getDomain();
        $domain->getServer()->isExternal() && throw ProblemException::conflict('mail.mailboxes_unmanaged');
        in_array($domain->getStatus(), ['active', 'degraded'], true) && in_array($mailbox->getStatus(), ['active', 'over_quota'], true) && $mailbox->isEnabled() || throw ProblemException::conflict('mail.mailbox_not_usable');

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $hash = hash('sha256', $token);
        $expires = new \DateTimeImmutable('+'.self::TTL_SECONDS.' seconds');
        $this->em->persist(new MailWebmailSession($mailbox, $user->getId(), $hash, $expires));
        HostingErrors::guard(fn () => $this->platform->call($this->domains->node($domain->getServer()), 'mail.webmail.login.set', ['tokenHash' => $hash, 'address' => $mailbox->address(), 'expiresInSeconds' => self::TTL_SECONDS]));
        $this->em->flush();
        $this->audit->log('mail.webmail.session.created', [
            'category' => 'access_control', 'actor' => ['type' => 'user', 'id' => $user->getId()], 'customer_id' => $domain->customerId(), 'subscription_id' => $domain->subscriptionId(),
            'resource' => ['type' => 'mailbox', 'id' => $mailbox->getId()], 'metadata' => ['address' => $mailbox->address(), 'ttlSeconds' => self::TTL_SECONDS],
        ]);

        $host = $this->webmailHosts->hostFor($webmail['url'], $domain);

        return $this->json([
            'url' => $host === null ? '/webmail/'.$token.'/' : 'https://'.$host.'/?_nxsso='.$token,
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $expires->getTimestamp()),
            'devNotice' => $host === null && in_array($this->environment, ['dev', 'test'], true),
        ], 201);
    }

    #[Op('GET', '/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/groupware', 'getMailGroupwareSetup', 'mail.read')]
    public function groupware(string $mailDomainId, string $mailboxId): JsonResponse
    {
        $mailbox = $this->mailbox($mailDomainId, $mailboxId);
        $w = $this->settings->get()['webmail'];
        $on = $w['enabled'] && !$mailbox->getDomain()->getServer()->isExternal();
        $host = $mailbox->getDomain()->getServer()->getHostname();
        $base = 'https://'.$host.'/dav/'.$mailbox->address().'/';

        return $this->json([
            'enabled' => $on && ($w['calendarEnabled'] || $w['contactsEnabled']), 'username' => $mailbox->address(),
            'caldavUrl' => $on && $w['calendarEnabled'] ? $base.'calendar/' : null, 'carddavUrl' => $on && $w['contactsEnabled'] ? $base.'contacts/' : null,
            'wellKnownUrl' => $on && ($w['calendarEnabled'] || $w['contactsEnabled']) ? 'https://'.$host.'/.well-known/caldav' : null, 'passwordHint' => 'app_password',
        ]);
    }

    private function mailbox(string $domainId, string $id): Mailbox
    {
        $domain = $this->access->load(MailDomain::class, $domainId);
        $mailbox = $this->em->find(Mailbox::class, $id);

        return $mailbox !== null && $mailbox->getDomain()->getId() === $domain->getId() ? $mailbox : throw ProblemException::notFound('mailbox.not_found');
    }
}
