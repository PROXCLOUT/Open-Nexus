<?php

declare(strict_types=1);

namespace App\Hosting\Mail;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\MailDomain;
use App\Entity\MailServer;
use App\Entity\User;
use App\Event\Events;
use App\Hosting\HostingErrors;
use App\Hosting\Platform;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Global mail settings of the operator: limits, greylisting, spam defaults, virus scan and webmail (ADR-0020). What lives in the mail cell is
 * pushed there (`mail.webmail.set` per server, `mail.domain.set` per domain); the panel keeps the wanted state.
 */
final class MailSettingsController extends ApiController
{
    private const LEVELS = ['relaxed', 'balanced', 'strict'];
    private const ACTIONS = ['mark', 'junk_folder', 'reject'];
    private const HOSTNAME = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/';

    public function __construct(
        private readonly MailPlatformSettings $settings,
        private readonly EntityManagerInterface $em,
        private readonly Platform $platform,
        private readonly MailDomains $domains,
        private readonly Audit $audit,
        private readonly Events $events,
    ) {
    }

    #[Op('GET', '/mail/settings', 'getMailPlatformSettings', 'mailserver.read')]
    public function show(): JsonResponse
    {
        return $this->json($this->view($this->settings->get()));
    }

    #[Op('PATCH', '/mail/settings', 'updateMailPlatformSettings', 'mailserver.manage')]
    public function update(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $b = Body::from($request);
        $current = $this->settings->get();
        $b->int('version', 0) === $current['version'] || throw ProblemException::conflict('settings.version_conflict');
        $next = $current;

        $b->has('defaultServerId') && $next['defaultServerId'] = $this->serverId($b->optionalString('defaultServerId', 1, 26));
        $b->has('defaultQuotaMB') && $next['defaultQuotaMB'] = $b->int('defaultQuotaMB', 50, 1048576);
        $b->has('defaultSendLimitPerHour') && $next['defaultSendLimitPerHour'] = $b->int('defaultSendLimitPerHour', 1, 100000);
        $b->has('maxMessageSizeMB') && $next['maxMessageSizeMB'] = $b->int('maxMessageSizeMB', 1, 100);
        $b->has('greylisting') && $next['greylisting'] = $b->optionalBool('greylisting') ?? false;
        $b->has('autoconfigEnabled') && $next['autoconfigEnabled'] = $b->optionalBool('autoconfigEnabled') ?? true;
        if ($b->has('dmarcDefaultPolicy')) {
            $policy = $b->string('dmarcDefaultPolicy');
            in_array($policy, ['none', 'quarantine', 'reject'], true) || throw ProblemException::invalid('dmarcDefaultPolicy', 'none, quarantine or reject');
            $next['dmarcDefaultPolicy'] = $policy;
        }
        if (($spam = $b->optionalObject('spam')) !== null) {
            $s = Body::of($spam);
            $s->has('defaultLevel') && $next['spam']['defaultLevel'] = $this->enum($s->string('defaultLevel'), self::LEVELS, 'spam.defaultLevel');
            $s->has('defaultAction') && $next['spam']['defaultAction'] = $this->enum($s->string('defaultAction'), self::ACTIONS, 'spam.defaultAction');
            $s->has('quarantineRetentionDays') && $next['spam']['quarantineRetentionDays'] = $s->int('quarantineRetentionDays', 1, 90);
        }
        if (($av = $b->optionalObject('antivirus')) !== null) {
            $a = Body::of($av);
            $a->has('enabled') && $next['antivirus']['enabled'] = $a->optionalBool('enabled') ?? true;
            $a->has('action') && $next['antivirus']['action'] = $this->enum($a->string('action'), ['reject', 'quarantine', 'tag'], 'antivirus.action');
            $a->has('lockedForCustomers') && $next['antivirus']['lockedForCustomers'] = $a->optionalBool('lockedForCustomers') ?? true;
        }
        if (($wm = $b->optionalObject('webmail')) !== null) {
            $w = Body::of($wm);
            $w->has('enabled') && $next['webmail']['enabled'] = $w->optionalBool('enabled') ?? false;
            $w->has('calendarEnabled') && $next['webmail']['calendarEnabled'] = $w->optionalBool('calendarEnabled') ?? true;
            $w->has('contactsEnabled') && $next['webmail']['contactsEnabled'] = $w->optionalBool('contactsEnabled') ?? true;
            if ($w->has('url')) {
                $url = $w->optionalString('url', 3, 253);
                $url = $url === null ? null : strtolower(rtrim($url, '.'));
                $url === null || preg_match(self::HOSTNAME, $url) === 1 || throw ProblemException::invalid('webmail.url', 'hostname');
                $next['webmail']['url'] = $url;
            }
            if ($w->has('productName')) {
                $name = $w->string('productName', 1, 40);
                preg_match('/[\x00-\x1f<>"\\\\]/u', $name) === 1 && throw ProblemException::invalid('webmail.productName', 'plain text');
                $next['webmail']['productName'] = $name;
            }
            if ($w->has('logoUrl')) {
                $logo = $w->optionalString('logoUrl', 8, 300);
                $logo === null || preg_match('#^https://[^\s"\'<>]+$#', $logo) === 1 || throw ProblemException::invalid('webmail.logoUrl', 'https address');
                $next['webmail']['logoUrl'] = $logo;
            }
        }

        $saved = $this->settings->save($next);
        $this->apply($current, $saved);
        $changed = array_keys(array_filter($next, static fn (mixed $v, string $k) => $k !== 'version' && $current[$k] !== $v, ARRAY_FILTER_USE_BOTH));
        $this->audit->log('settings.section.changed', [
            'category' => 'configuration', 'actor' => ['type' => 'user', 'id' => $user->getId()], 'resource' => ['type' => 'settings', 'id' => 'mail'],
            'metadata' => ['section' => 'mail', 'fields' => implode(',', $changed)],
        ]);
        $this->events->publish('settings.changed', ['section' => 'mail', 'by' => $user->getName()], []);

        return $this->json($this->view($saved));
    }

    /** Pushes what changed to the mail cells: webmail to every managed server, the domain settings (virus scan, size limit) to every active domain */
    private function apply(array $before, array $after): void
    {
        if ($before['webmail'] !== $after['webmail']) {
            foreach ($this->em->getRepository(MailServer::class)->findAll() as $server) {
                if ($server->isExternal() || !in_array($server->getStatus(), ['online', 'degraded'], true)) {
                    continue;
                }
                $w = $after['webmail'];
                HostingErrors::guard(fn () => $this->platform->call($this->domains->node($server), 'mail.webmail.set', [
                    'enabled' => $w['enabled'], 'hostname' => $w['url'], 'calendar' => $w['calendarEnabled'], 'contacts' => $w['contactsEnabled'],
                    'productName' => $w['productName'], 'logoUrl' => $w['logoUrl'],
                ]));
            }
        }
        if ($before['antivirus'] !== $after['antivirus'] || $before['maxMessageSizeMB'] !== $after['maxMessageSizeMB'] || $before['greylisting'] !== $after['greylisting'] || $before['spam']['quarantineRetentionDays'] !== $after['spam']['quarantineRetentionDays']) {
            foreach ($this->em->getRepository(MailDomain::class)->findBy(['status' => 'active']) as $domain) {
                HostingErrors::guard(fn () => $this->domains->push($domain));
            }
        }
    }

    /** @param array<string, mixed> $s @return array<string, mixed> */
    private function view(array $s): array
    {
        $s['webmail']['version'] = MailPlatformSettings::ROUNDCUBE_VERSION;

        return $s + ['status' => ['webmail' => $s['webmail']['enabled'] ? 'online' : 'off', 'antivirus' => $s['antivirus']['enabled'] ? 'online' : 'off', 'signaturesAt' => null]];
    }

    private function serverId(?string $id): ?string
    {
        $id === null || $this->em->find(MailServer::class, $id) !== null || throw new ProblemException(422, 'mail.server_unavailable');

        return $id;
    }

    /** @param list<string> $allowed */
    private function enum(string $value, array $allowed, string $field): string
    {
        return in_array($value, $allowed, true) ? $value : throw ProblemException::invalid($field, 'one of: '.implode(', ', $allowed));
    }
}
