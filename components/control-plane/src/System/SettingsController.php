<?php

declare(strict_types=1);

namespace App\System;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\MailServer;
use App\Entity\User;
use App\Hosting\Mail\MailRelayTester;
use App\Event\Events;
use App\System\Settings\SettingsEngine;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mime\Email;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * `/system/settings*` on top of `SettingsEngine`: all sections in one answer, the schema for generic forms, one section (GET/PATCH) and the SMTP test.
 * Sections of the contract without a provider yet answer `501 feature.not_available`. A change needs the re-authentication of `x-reauth`
 * (the contract's "bedingt" is enforced as always: the gate cannot look at the fields), is audited (`settings.section.changed`, field names and
 * before/after without secrets) and raises `settings.changed`.
 */
final class SettingsController extends ApiController
{
    /** Sections named by the contract; the ones without a provider answer 501 until their owners arrive */
    private const KNOWN = ['general', 'customerDefaults', 'hostingDefaults', 'dns', 'mail', 'backups', 'security', 'notifications', 'updates', 'store', 'legal', 'capacity', 'certificates', 'files', 'terminal', 'ssh', 'waf', 'intrusionPrevention', 'malware', 'vulnerabilities', 'monitoring', 'ai', 'deletion'];

    public function __construct(
        private readonly SettingsEngine $engine,
        private readonly Audit $audit,
        private readonly Events $events,
        private readonly EntityManagerInterface $em,
        private readonly MailerInterface $mailer,
        private readonly MailRelayTester $relayTester,
        private readonly SystemMailer $systemMailer,
        private readonly SingleOwner $singleOwner,
    ) {
    }

    #[Op('GET', '/system/settings', 'getSystemSettings', 'settings.read')]
    public function all(): JsonResponse
    {
        return $this->json(array_map(fn (string $id) => $this->engine->read($id), array_combine(array_keys($this->engine->sections()), array_keys($this->engine->sections()))));
    }

    #[Op('GET', '/system/settings/schema', 'getSystemSettingsSchema', 'settings.read')]
    public function schema(): JsonResponse
    {
        return $this->json($this->engine->schema());
    }

    #[Op('GET', '/system/single-owner-mode', 'getSingleOwnerMode', 'settings.read')]
    public function singleOwner(): JsonResponse
    {
        return $this->json($this->singleOwner->status());
    }

    #[Op('POST', '/system/settings/mail/test', 'testSystemMail', 'settings.manage')]
    public function testMail(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $to = Body::from($request)->email('to');
        $recipient = $this->em->getRepository(User::class)->findOneBy(['email' => mb_strtolower($to)]);
        $recipient instanceof User && $recipient->grants()->operator || throw ProblemException::invalid('to', 'operator');
        $smtp = $this->engine->read('mail')['smtp'] ?? [];
        if (!empty($smtp['useMailServerRelay'])) { // same relay as the mail server: host, port and credentials come from there
            $server = $this->em->getRepository(MailServer::class)->findOneBy(['isDefault' => true]) ?? $this->em->getRepository(MailServer::class)->findOneBy([]);
            $server === null && throw new ProblemException(409, 'mailserver.relay_not_set');
            try {
                $this->relayTester->send($server, $to);
            } catch (ProblemException $e) {
                throw $e->status === 502 ? new ProblemException(502, 'settings.mail_test_failed', ['reason' => $e->params['reason'] ?? 'connect']) : $e;
            }
            $this->audit->log('settings.mail.tested', ['category' => 'configuration', 'actor' => ['type' => 'user', 'id' => $user->getId()], 'resource' => ['type' => 'settings', 'id' => 'mail'], 'metadata' => ['relay' => 'mailserver']]);

            return $this->json(['sent' => true]);
        }
        $from = ($smtp['fromAddress'] ?? null) ?: 'nexus@localhost';
        $mail = (new Email())->from(($smtp['fromName'] ?? null) ? "{$smtp['fromName']} <{$from}>" : $from)->to($to)
            ->subject('OpenNexus: Testnachricht / test message')->text("Die SMTP-Einstellungen funktionieren.\nThe SMTP settings work.");
        try {
            $dsn = $this->systemMailer->dsn($smtp);
            $mailer = $dsn !== null ? new Mailer(Transport::fromDsn($dsn)) : $this->mailer;
            $mailer->send($mail);
        } catch (TransportExceptionInterface $e) {
            throw new ProblemException(502, 'settings.mail_test_failed', ['reason' => self::reason($e->getMessage())]);
        } catch (\InvalidArgumentException) {
            throw new ProblemException(502, 'settings.mail_test_failed', ['reason' => 'connect']);
        }
        $this->audit->log('settings.mail.tested', ['category' => 'configuration', 'actor' => ['type' => 'user', 'id' => $user->getId()], 'resource' => ['type' => 'settings', 'id' => 'mail'], 'metadata' => []]);

        return $this->json(['sent' => true]);
    }

    #[Op('GET', '/system/settings/{section}', 'getSystemSettingsSection', 'settings.read')]
    public function show(string $section): JsonResponse
    {
        return $this->json($this->read($section));
    }

    #[Op('PATCH', '/system/settings/{section}', 'updateSystemSettingsSection', 'settings.manage')]
    public function update(string $section, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->read($section); // 404 / 501
        $body = Body::from($request);
        $changes = $body->object('changes');
        $this->guardLockout($section, $changes, $request);
        $owner = $section === 'general' && array_key_exists('singleOwnerMode', $changes) ? ($changes['singleOwnerMode'] ?? false) : null;
        $owner === true && !$this->singleOwner->enabled() && $this->singleOwner->assertCanEnable(); // 409 system.single_owner_blocked before anything is stored
        $result = $this->engine->patch($section, $body->int('version', 0), $changes);
        $owner === true && $this->singleOwner->ensureInternal($user);
        if ($result['fields'] !== []) {
            $this->audit->log('settings.section.changed', [
                'category' => 'configuration', 'actor' => ['type' => 'user', 'id' => $user->getId()], 'resource' => ['type' => 'settings', 'id' => $section],
                'metadata' => ['section' => $section, 'fields' => implode(',', $result['fields']), 'before' => json_encode($result['before']), 'after' => json_encode($result['after'])],
            ]);
            $this->events->publish('settings.changed', ['section' => $section, 'by' => $user->getName()], []);
        }

        return $this->json($result['section']);
    }

    /** @return array<string, mixed> */
    private function read(string $section): array
    {
        if ($this->engine->has($section)) {
            return $this->engine->read($section);
        }

        return in_array($section, self::KNOWN, true) ? throw new ProblemException(501, 'feature.not_available') : throw ProblemException::notFound('settings.section_not_found');
    }

    /** An operator allow-list without the caller's own address would lock the operators out (`422 security.ip_lockout`) */
    private function guardLockout(string $section, array $changes, Request $request): void
    {
        $list = $changes['operatorIpAllowlist'] ?? null;
        if ($section === 'security' && is_array($list) && $list !== [] && array_is_list($list)) {
            $ip = (string) $request->getClientIp();
            IpUtils::checkIp($ip, array_values(array_filter($list, 'is_string'))) || throw new ProblemException(422, 'security.ip_lockout');
        }
    }

    private static function reason(string $message): string
    {
        return match (true) {
            (bool) preg_match('/authenticat|535|credentials/i', $message) => 'auth',
            (bool) preg_match('/tls|ssl|starttls|certificate/i', $message) => 'tls',
            (bool) preg_match('/expected response code|rejected|550|553|554/i', $message) => 'rejected',
            default => 'connect',
        };
    }
}
