<?php

declare(strict_types=1);

namespace App\Hosting\Mail;

use App\Api\ProblemException;
use App\Entity\MailServer;
use App\Security\Secrets;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mime\Email;

/** Sends a test message through the outbound relay (smarthost) of a mail server. The password is decrypted only here and never leaves this class. */
class MailRelayTester
{
    public function __construct(private readonly Secrets $secrets)
    {
    }

    /** The Mailer DSN of the relay: port 465 is implicit TLS (`smtps`), everything else STARTTLS when offered */
    public function dsn(MailServer $server): string
    {
        $relay = $server->getRelay();
        ($relay['mode'] ?? 'direct') === 'smarthost' && ($relay['host'] ?? null) !== null || throw new ProblemException(409, 'mailserver.relay_not_set');
        $user = ($relay['username'] ?? '') !== '' ? rawurlencode((string) $relay['username']).':'.rawurlencode(($relay['password'] ?? null) === null ? '' : $this->secrets->decrypt($relay['password'])).'@' : '';
        $port = (int) ($relay['port'] ?? 587);

        return sprintf('%s://%s%s:%d', $port === 465 ? 'smtps' : 'smtp', $user, $relay['host'], $port);
    }

    /** @throws ProblemException 409 mailserver.relay_not_set, 502 mailserver.relay_test_failed (`reason`: auth, tls, connect) */
    public function send(MailServer $server, string $to): void
    {
        $dsn = $this->dsn($server);
        $mail = (new Email())->from('nexus@'.$server->getHostname())->to($to)
            ->subject('OpenNexus: Relay-Test / relay test')->text("Das ausgehende Relay funktioniert.\nThe outbound relay works.");
        try {
            $this->transport($dsn)->send($mail);
        } catch (TransportExceptionInterface $e) {
            throw new ProblemException(502, 'mailserver.relay_test_failed', ['reason' => self::reason($e->getMessage())]);
        } catch (\InvalidArgumentException) {
            throw new ProblemException(502, 'mailserver.relay_test_failed', ['reason' => 'connect']);
        }
    }

    protected function transport(string $dsn): Mailer
    {
        return new Mailer(Transport::fromDsn($dsn));
    }

    private static function reason(string $message): string
    {
        return match (true) {
            (bool) preg_match('/authenticat|535|credentials/i', $message) => 'auth',
            (bool) preg_match('/tls|ssl|starttls|certificate/i', $message) => 'tls',
            default => 'connect',
        };
    }
}
