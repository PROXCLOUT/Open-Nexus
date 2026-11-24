<?php

declare(strict_types=1);

namespace App\Hosting\Mail;

use App\Api\ApiController;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\MailDomain;
use App\Entity\MailServer;
use App\Entity\User;
use App\Hosting\HostingErrors;
use App\Hosting\Platform;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Spam and virus statistics (numbers per day) and the quarantine of a mail domain (the content is never shown). */
final class MailSpamController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly Platform $platform,
        private readonly MailDomains $domains,
        private readonly MailPlatformSettings $settings,
        private readonly Audit $audit,
    ) {
    }

    #[Op('GET', '/mail/domains/{mailDomainId}/spam/stats', 'getMailSpamStats', 'mail.read')]
    public function domainStats(string $mailDomainId, Request $request): JsonResponse
    {
        $domain = $this->access->load(MailDomain::class, $mailDomainId);

        return $this->json($this->stats($domain->getServer(), $domain->getDomain(), $this->days($request)));
    }

    #[Op('GET', '/mail/servers/{mailServerId}/spam/stats', 'getMailServerSpamStats', 'mailserver.read')]
    public function serverStats(string $mailServerId, Request $request): JsonResponse
    {
        $server = $this->em->find(MailServer::class, $mailServerId) ?? throw ProblemException::notFound('mailserver.not_found');

        return $this->json($this->stats($server, null, $this->days($request)));
    }

    #[Op('GET', '/mail/domains/{mailDomainId}/quarantine', 'listMailQuarantine', 'mail.read')]
    public function quarantine(string $mailDomainId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $domain = $this->usable($this->access->load(MailDomain::class, $mailDomainId));
        $reason = $request->query->get('reason');
        $reason === null || in_array($reason, ['spam', 'virus'], true) || throw ProblemException::invalid('reason', 'spam or virus');
        $page = Page::from($request);
        $operator = $user->grants()->operator;
        $result = HostingErrors::guard(fn () => $this->platform->call($this->domains->node($domain->getServer()), 'mail.quarantine.list', ['domain' => $domain->getDomain(), 'reason' => $reason ?? 'all', 'limit' => 200, 'offset' => 0]));
        $items = array_map(static fn (array $q): array => [
            'id' => (string) $q['id'], 'from' => (string) $q['from'], 'to' => (string) $q['to'],
            'subject' => ($q['reason'] ?? 'spam') === 'virus' ? null : (isset($q['subject']) ? mb_substr((string) $q['subject'], 0, 120) : null),
            'reason' => (string) $q['reason'], 'score' => $q['score'] ?? null, 'virusName' => $operator ? ($q['virusName'] ?? null) : null,
            'receivedAt' => (string) $q['receivedAt'], 'canRelease' => $q['reason'] !== 'virus' || $operator,
        ], $result['items'] ?? []);
        usort($items, static fn (array $a, array $b) => strcmp($b['receivedAt'], $a['receivedAt']));

        return $this->json($page->slice($items, static fn (array $i) => $i['from'].' '.$i['to'].' '.($i['subject'] ?? '')) + ['retentionDays' => (int) ($result['retentionDays'] ?? $this->settings->get()['spam']['quarantineRetentionDays'])]);
    }

    #[Op('POST', '/mail/domains/{mailDomainId}/quarantine/{quarantineId}/release', 'releaseMailQuarantine', 'mail.manage')]
    public function release(string $mailDomainId, string $quarantineId, #[CurrentUser] User $user): JsonResponse
    {
        $domain = $this->usable($this->access->load(MailDomain::class, $mailDomainId));
        $this->id($quarantineId);
        $item = $this->find($domain, $quarantineId);
        ($item['reason'] ?? 'spam') === 'virus' && !$user->grants()->operator && throw new ProblemException(403, 'mail.quarantine_virus_operator_only');
        $result = HostingErrors::guard(fn () => $this->platform->call($this->domains->node($domain->getServer()), 'mail.quarantine.release', ['domain' => $domain->getDomain(), 'id' => $quarantineId]));
        $this->audit->log('mail.quarantine.released', [
            'category' => 'configuration', 'actor' => ['type' => 'user', 'id' => $user->getId()], 'customer_id' => $domain->customerId(), 'subscription_id' => $domain->subscriptionId(),
            'resource' => ['type' => 'maildomain', 'id' => $domain->getId()], 'metadata' => ['reason' => (string) ($item['reason'] ?? 'spam')],
        ]);

        return $this->json(['released' => (bool) ($result['released'] ?? true)]);
    }

    #[Op('DELETE', '/mail/domains/{mailDomainId}/quarantine/{quarantineId}', 'deleteMailQuarantine', 'mail.manage')]
    public function delete(string $mailDomainId, string $quarantineId): Response
    {
        $domain = $this->usable($this->access->load(MailDomain::class, $mailDomainId));
        $this->id($quarantineId);
        HostingErrors::guard(fn () => $this->platform->call($this->domains->node($domain->getServer()), 'mail.quarantine.delete', ['domain' => $domain->getDomain(), 'id' => $quarantineId]));

        return new Response(status: 204);
    }

    /** @return array<string, mixed> the quarantine entry (404 when the cell does not know it) */
    private function find(MailDomain $domain, string $id): array
    {
        $result = HostingErrors::guard(fn () => $this->platform->call($this->domains->node($domain->getServer()), 'mail.quarantine.list', ['domain' => $domain->getDomain(), 'reason' => 'all', 'limit' => 200, 'offset' => 0]));
        foreach ($result['items'] ?? [] as $item) {
            if ((string) $item['id'] === $id) {
                return $item;
            }
        }

        throw ProblemException::notFound('mail.quarantine_not_found');
    }

    private function id(string $id): void
    {
        preg_match('/^[A-Za-z0-9_-]{6,64}$/', $id) === 1 || throw ProblemException::notFound('mail.quarantine_not_found');
    }

    private function usable(MailDomain $domain): MailDomain
    {
        $domain->getServer()->isExternal() && throw ProblemException::conflict('mail.mailboxes_unmanaged');

        return $domain;
    }

    private function days(Request $request): int
    {
        $raw = $request->query->get('days');
        $raw === null && $raw = '14';

        return is_numeric($raw) && (int) $raw >= 1 && (int) $raw <= 90 ? (int) $raw : throw ProblemException::invalid('days', 'integer 1-90');
    }

    /** @return array<string, mixed> `MailSpamStats` */
    private function stats(MailServer $server, ?string $domain, int $days): array
    {
        $server->isExternal() && throw ProblemException::conflict('mailserver.external');
        $result = HostingErrors::guard(fn () => $this->platform->call($this->domains->node($server), 'mail.spam.stats', ['domain' => $domain, 'days' => $days]));
        $rows = array_map(static fn (array $d): array => ['date' => (string) $d['date'], 'ham' => (int) $d['ham'], 'spam' => (int) $d['spam'], 'virus' => (int) $d['virus']], $result['days'] ?? []);
        usort($rows, static fn (array $a, array $b) => strcmp($a['date'], $b['date']));

        return ['from' => gmdate('Y-m-d', strtotime('-'.($days - 1).' days')), 'to' => gmdate('Y-m-d'), 'days' => $rows];
    }
}
