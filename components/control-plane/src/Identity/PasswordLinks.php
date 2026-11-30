<?php

declare(strict_types=1);

namespace App\Identity;

use App\Api\Body;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Auth\WebAuthn;
use App\Entity\Customer;
use App\Entity\Membership;
use App\Entity\PasswordLink;
use App\Entity\Subscription;
use App\Entity\User;
use App\Entity\Wire;
use App\Security\Role;
use App\Security\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Links to set a password, for invitations and resets: `https://<panel>/set-password#token=…` (the token is in the fragment, so it never reaches a
 * server log or a Referer header). Single use, expires (default 72 hours, 1 hour to 14 days), bound to one user and one purpose, only the SHA-256
 * of the token is stored, a new link for a user ends all older ones. The token appears once: in the link given to the creator and in the mail.
 * Setting the password changes the session stamp (`TokenService`), so every older session of the user ends with it.
 */
final readonly class PasswordLinks
{
    public function __construct(
        private EntityManagerInterface $em,
        private UserFactory $users,
        private MailerInterface $mailer,
        private TranslatorInterface $translator,
        private Audit $audit,
        private WebAuthn $webauthn,
        #[Autowire('%env(MAILER_FROM)%')]
        private string $from,
    ) {
    }

    /**
     * A new link; every older, still usable link of the user ends.
     *
     * @return array{entity: PasswordLink, url: string}
     */
    public function issue(User $target, string $purpose, ?User $actor, int $hours): array
    {
        $this->revokeAll($target);
        $token = bin2hex(random_bytes(32));
        $link = new PasswordLink($target, $purpose, hash('sha256', $token), $hours, $actor?->getId());
        $this->em->persist($link);
        $this->em->flush();

        return ['entity' => $link, 'url' => rtrim($this->webauthn->origin(), '/').'/set-password#token='.$token];
    }

    /**
     * What the request asks for: send the mail (`sendEmail`, default yes), hand the link out (`returnLink`, default no), lifetime, purpose.
     *
     * @return array{send: bool, return: bool, hours: int, purpose: string}
     *
     * @throws ProblemException 422 validation.failed
     */
    public function options(Body $body, ?User $target, ?string $forcePurpose = null): array
    {
        $send = $body->optionalBool('sendEmail') ?? true;
        $return = $body->optionalBool('returnLink') ?? false;
        ($send || $return) || throw ProblemException::invalid('sendEmail', 'sendEmail or returnLink');
        $purpose = $forcePurpose ?? $body->optionalString('purpose', 1, 10) ?? ($target?->hasPassword() ? PasswordLink::RESET : PasswordLink::INVITE);
        in_array($purpose, [PasswordLink::INVITE, PasswordLink::RESET], true) || throw ProblemException::invalid('purpose', 'invite or reset');

        return ['send' => $send, 'return' => $return, 'hours' => $body->optionalInt('expiresInHours', PasswordLink::MIN_HOURS, PasswordLink::MAX_HOURS) ?? PasswordLink::DEFAULT_HOURS, 'purpose' => $purpose];
    }

    /**
     * Creates the link, mails it and/or hands it out, with the audit events `invite.link.created|sent|send_failed` / `password.reset.created|sent|send_failed`
     * (filed under the customer, so the customer sees what an operator did for their users). The URL is returned only when asked for or when the mail failed.
     *
     * @param array{send: bool, return: bool, hours: int, purpose: string} $o
     * @param array{inviter?: string, customer?: string, subscription?: string} $context
     *
     * @return array{purpose: string, expiresAt: string|null, emailSent: bool, url: string|null} `PasswordLinkResult`
     */
    public function deliver(User $target, User $actor, array $o, ?Customer $customer, ?Subscription $subscription, array $context = []): array
    {
        ['entity' => $link, 'url' => $url] = $this->issue($target, $o['purpose'], $actor, $o['hours']);
        $prefix = $o['purpose'] === PasswordLink::INVITE ? 'invite.link' : 'password.reset';
        $delivery = ($o['send'] ? 'email' : '').($o['send'] && $o['return'] ? '+' : '').($o['return'] ? 'link' : '');
        $this->audit($prefix.'.created', $target, $actor, $link, $customer, $subscription, ['delivery' => $delivery, 'hours' => $o['hours']]);
        $sent = false;
        if ($o['send']) {
            $sent = $this->mail($target, $link, $url, $context);
            $this->audit($prefix.($sent ? '.sent' : '.send_failed'), $target, $actor, $link, $customer, $subscription, [], $sent ? 'success' : 'failure');
        }

        return ['purpose' => $o['purpose'], 'expiresAt' => Wire::iso($link->getExpiresAt()), 'emailSent' => $sent, 'url' => $o['return'] || ($o['send'] && !$sent) ? $url : null];
    }

    public function revokeAll(User $user): void
    {
        foreach ($this->em->getRepository(PasswordLink::class)->findBy(['user' => $user, 'usedAt' => null, 'revokedAt' => null]) as $old) {
            $old->revoke();
        }
    }

    /** The usable link of a token, or null (unknown, used, revoked, expired: indistinguishable) */
    public function find(string $token): ?PasswordLink
    {
        $hash = hash('sha256', $token);
        $link = $this->em->getRepository(PasswordLink::class)->findOneBy(['tokenHash' => $hash]);

        return $link !== null && hash_equals($link->getTokenHash(), $hash) && $link->isUsable() ? $link : null;
    }

    /** Sets the password (the caller checked its length), ends the link and all others of the user; an invitation also activates the invited roles. */
    public function complete(PasswordLink $link, string $password, ?string $name): User
    {
        $user = $link->getUser();
        $firstPassword = !$user->hasPassword();
        $this->users->setPassword($user, $password);
        $firstPassword && $name !== null && $user->setName($name);
        $link->use();
        $this->revokeAll($user);
        if ($link->getPurpose() === PasswordLink::INVITE) {
            foreach ($user->getMemberships() as $m) {
                $m->getStatus() === 'invited' && $m->activate();
            }
        }
        $this->em->flush();

        return $user;
    }

    /**
     * Sends the link by e-mail. False when the mail could not be handed over (no SMTP set up, relay down): the caller then offers the link itself.
     *
     * @param array{inviter?: string, customer?: string, subscription?: string} $context
     */
    public function mail(User $target, PasswordLink $link, string $url, array $context = []): bool
    {
        $locale = $target->getLocale();
        $params = [
            '{inviter}' => $context['inviter'] ?? '',
            '{customer}' => $context['customer'] ?? '',
            '{subscription}' => $context['subscription'] ?? '',
            '{name}' => $target->getName(),
            '{link}' => $url,
            '{hours}' => (string) max(1, (int) round(($link->getExpiresAt()->getTimestamp() - time()) / 3600)),
        ];
        $kind = $link->getPurpose() === PasswordLink::INVITE && ($context['customer'] ?? '') !== '' ? 'invitation' : ($link->getPurpose() === PasswordLink::INVITE ? 'password_link.invite' : 'password_link.reset');
        try {
            $this->mailer->send((new Email())
                ->from(new Address($this->from, 'OpenNexus'))
                ->to(new Address($target->getEmail(), $target->getName()))
                ->subject($this->translator->trans("mail.{$kind}.subject", $params, 'messages', $locale))
                ->text($this->translator->trans("mail.{$kind}.body", $params, 'messages', $locale)));
        } catch (\Throwable) {
            return false; // never leak the link or the transport error into the response log
        }

        return true;
    }

    /**
     * Who may create a link for whom (customer side). A customer owner or admin only touches their own team: an operator never, an owner only as an owner,
     * and a link that is handed out (copied) only for users that have nothing outside this customer (otherwise the link would take over an account of
     * another customer); by e-mail the mailbox owner decides. Operators (capability `customer.users.manage`) may link any customer user.
     *
     * @throws ProblemException 403 password_link.operator_target|owner_only|shared_user
     */
    public function assertMayLink(User $actor, User $target, Customer $customer, bool $handOut): void
    {
        $target->isOperator() && throw new ProblemException(403, 'password_link.operator_target');
        if ($actor->isOperator()) {
            return;
        }
        $targetIsOwner = false;
        $outside = false;
        foreach ($target->getMemberships() as $m) {
            $mCustomer = $m->getCustomer() ?? $m->getSubscription()?->getCustomer();
            if ($mCustomer?->getId() !== $customer->getId()) {
                $outside = true;
            } elseif ($m->getRole() === Role::Owner) {
                $targetIsOwner = true;
            }
        }
        if ($targetIsOwner && !$this->isOwnerOf($actor, $customer)) {
            throw new ProblemException(403, 'password_link.owner_only');
        }
        $handOut && $outside && throw new ProblemException(403, 'password_link.shared_user');
    }

    public function audit(string $action, User $target, ?User $actor, PasswordLink $link, ?Customer $customer, ?Subscription $subscription, array $metadata = [], string $result = 'success'): void
    {
        $subscription ??= $customer === null ? null : $this->em->getRepository(Subscription::class)->findOneBy(['customer' => $customer]);
        $this->audit->log($action, [
            'actor' => $actor === null ? ['type' => 'system', 'id' => 'anonymous'] : ['type' => 'user', 'id' => $actor->getId()],
            'resource' => ['type' => 'user', 'id' => $target->getId()],
            'customer_id' => $customer?->getId(),
            'subscription_id' => $subscription?->getId(),
            'result' => $result,
            'metadata' => $metadata + ['name' => $target->getName(), 'purpose' => $link->getPurpose()],
        ]);
    }

    /** The customer a user belongs to (first active role), for the audit of the self-service steps */
    public function customerOf(User $user): ?Customer
    {
        foreach ($user->getMemberships() as $m) {
            if ($m instanceof Membership && $m->getRole() !== Role::Operator) {
                return $m->getCustomer() ?? $m->getSubscription()?->getCustomer();
            }
        }

        return null;
    }

    private function isOwnerOf(User $user, Customer $customer): bool
    {
        foreach ($user->getMemberships() as $m) {
            if ($m->isActive() && $m->getRole() === Role::Owner && $m->getCustomer()?->getId() === $customer->getId()) {
                return true;
            }
        }

        return false;
    }
}
