<?php

declare(strict_types=1);

namespace App\Hosting\Mail;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\MailServer;
use App\Entity\User;
use App\Hosting\HostingErrors;
use App\Hosting\Platform;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** The mail queue of a mail cell as a table (operators): sender, recipients, size, age, state and a short reason code, never subject or content. */
final class MailQueueController extends ApiController
{
    private const ACTIONS = ['retry', 'hold', 'release', 'delete', 'flush'];
    private const ID = '/^[A-Za-z0-9]{6,30}$/';
    private const MAX_FETCH = 200;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Platform $platform,
        private readonly MailDomains $domains,
        private readonly Audit $audit,
    ) {
    }

    #[Op('GET', '/mail/servers/{mailServerId}/queue/messages', 'listMailQueueMessages', 'mailserver.read')]
    public function messages(string $mailServerId, Request $request): JsonResponse
    {
        $server = $this->server($mailServerId);
        $status = $request->query->get('status');
        $status === null || in_array($status, ['active', 'deferred', 'held'], true) || throw ProblemException::invalid('status', 'active, deferred or held');
        $result = HostingErrors::guard(fn () => $this->platform->call($this->domains->node($server), 'mail.queue.list', ['status' => $status ?? 'all', 'limit' => self::MAX_FETCH, 'offset' => 0]));
        $now = time();
        $items = array_map(static function (array $m) use ($now): array {
            $queued = strtotime((string) $m['queuedAt']) ?: $now;

            return [
                'id' => (string) $m['id'], 'from' => (string) ($m['from'] ?? ''), 'to' => array_values(array_map('strval', (array) ($m['to'] ?? []))), 'sizeBytes' => (int) ($m['sizeBytes'] ?? 0),
                'queuedAt' => gmdate('Y-m-d\TH:i:s\Z', $queued), 'ageSeconds' => max(0, $now - $queued), 'status' => (string) ($m['status'] ?? 'deferred'), 'reason' => $m['reason'] ?? null, 'attempts' => (int) ($m['attempts'] ?? 0),
            ];
        }, $result['messages'] ?? []);

        $page = Page::from($request);
        $sort = $page->sortField(['queuedAt', 'sizeBytes'], '-queuedAt');
        $field = ltrim($sort, '-');
        usort($items, static fn (array $a, array $b) => $field === 'sizeBytes' ? $a['sizeBytes'] <=> $b['sizeBytes'] : $a['queuedAt'] <=> $b['queuedAt']);
        str_starts_with($sort, '-') && $items = array_reverse($items);

        return $this->json($page->slice($items, static fn (array $m) => $m['id'].' '.$m['from'].' '.implode(' ', $m['to']).' '.($m['reason'] ?? '')));
    }

    #[Op('POST', '/mail/servers/{mailServerId}/queue/actions', 'actMailQueue', 'mailserver.manage')]
    public function act(string $mailServerId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $server = $this->server($mailServerId);
        $b = Body::from($request);
        $action = $b->string('action');
        in_array($action, self::ACTIONS, true) || throw ProblemException::invalid('action', implode(', ', self::ACTIONS));
        $ids = array_map(static fn ($id) => is_string($id) && preg_match(self::ID, $id) === 1 ? $id : throw ProblemException::invalid('ids', 'queue ids'), $b->optionalList('ids', 0, 100) ?? []);
        $action === 'flush' && $ids !== [] && throw ProblemException::invalid('ids', 'not allowed for flush');
        $action !== 'flush' && $ids === [] && throw ProblemException::invalid('ids', 'at least one queue id');

        if (in_array($action, ['delete', 'flush'], true) && !$b->confirmed()) {
            $step = $action === 'delete' ? ['plan.mail_queue_delete', ['count' => count($ids), 'server' => $server->getName()]] : ['plan.mail_queue_flush', ['server' => $server->getName()]];

            return $this->json((new Plan('mail.queue.'.$action, [$step], $action === 'delete'))->toArray());
        }
        $result = HostingErrors::guard(fn () => $this->platform->call($this->domains->node($server), 'mail.queue.action', ['action' => $action, 'ids' => $ids]));
        $affected = (int) ($result['affected'] ?? 0);
        $this->audit->log('mail.queue.action', [
            'category' => 'configuration', 'actor' => ['type' => 'user', 'id' => $user->getId()], 'resource' => ['type' => 'mailserver', 'id' => $server->getId()],
            'metadata' => ['action' => $action, 'affected' => $affected],
        ]);

        return $this->json(['action' => $action, 'affected' => $affected]);
    }

    private function server(string $id): MailServer
    {
        $server = $this->em->find(MailServer::class, $id) ?? throw ProblemException::notFound('mailserver.not_found');
        $server->isExternal() && throw ProblemException::conflict('mailserver.external');

        return $server;
    }
}
