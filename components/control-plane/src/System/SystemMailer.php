<?php

declare(strict_types=1);

namespace App\System;

use App\Entity\MailServer;
use App\Hosting\Mail\MailRelayTester;
use App\System\Settings\SettingsEngine;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * The mailer of the panel itself (invitations, notifications, digests): it follows `settings.mail.smtp` of the operator. Three ways out,
 * checked on every message so a change of the settings acts at once:
 *  1. `smtp.useMailServerRelay`: the smarthost of the default mail server (same host, port and credentials as for customer mail),
 *  2. `smtp.enabled` with a host: the SMTP server given in the settings (relay of the panel, independent of customer mail),
 *  3. otherwise the installation default `MAILER_DSN` (host-setup, `--mail-dsn`).
 * `smtp.fromAddress` / `smtp.fromName` replace the sender when set (providers such as Mailjet only accept verified senders).
 */
#[AsDecorator('mailer.mailer')]
final class SystemMailer implements MailerInterface
{
    public function __construct(
        #[AutowireDecorated] private readonly MailerInterface $inner,
        private readonly SettingsEngine $engine,
        private readonly EntityManagerInterface $em,
        private readonly MailRelayTester $relay,
    ) {
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): void
    {
        $smtp = $this->engine->read('mail')['smtp'] ?? [];
        $from = ($smtp['fromAddress'] ?? null) ?: null;
        if ($from !== null && $message instanceof Email) {
            $message->from(new Address($from, (string) ($smtp['fromName'] ?? '')));
            $envelope = null; // the envelope sender follows the new From
        }
        $dsn = $this->dsn($smtp);
        $dsn === null ? $this->inner->send($message, $envelope) : (new Mailer(Transport::fromDsn($dsn)))->send($message, $envelope);
    }

    /** @param array<string, mixed> $smtp the `smtp` part of the settings; null: use the installation default */
    public function dsn(array $smtp): ?string
    {
        if (!empty($smtp['useMailServerRelay'])) {
            $server = $this->em->getRepository(MailServer::class)->findOneBy(['isDefault' => true]) ?? $this->em->getRepository(MailServer::class)->findOneBy([]);
            $relay = $server?->getRelay();

            return $server !== null && ($relay['mode'] ?? 'direct') === 'smarthost' ? $this->relay->dsn($server) : null;
        }
        if (empty($smtp['enabled']) || empty($smtp['host'])) {
            return null;
        }
        $scheme = ($smtp['security'] ?? 'starttls') === 'tls' ? 'smtps' : 'smtp';
        $user = ($smtp['username'] ?? '') !== '' ? rawurlencode((string) $smtp['username']).':'.rawurlencode((string) $this->engine->value('mail', 'smtp.password')).'@' : '';
        $query = ($smtp['security'] ?? 'starttls') === 'none' ? '?auto_tls=false' : '';

        return sprintf('%s://%s%s:%d%s', $scheme, $user, $smtp['host'], (int) ($smtp['port'] ?? 587), $query);
    }
}
