<?php

declare(strict_types=1);

namespace App\Hosting\Terminal;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\ProblemException;
use App\Entity\ApiToken;
use App\Entity\Environment;
use App\Entity\Service;
use App\Entity\TerminalSession;
use App\Audit\Audit;
use App\Entity\User;
use App\Event\Events;
use App\Hosting\AccessGate;
use App\Hosting\Files\FileGateway;
use App\Hosting\Files\SignedLinks;
use App\Hosting\Stream\StreamRelay;
use App\Nexusd\Actor;
use App\Security\Access;
use App\Security\OperatorRoles;
use App\System\Settings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Web terminal sessions: `terminal.open` gives a one-time ticket, the session carries a signed WebSocket address (60 s, one use).
 * The WebSocket relay that connects browser and nexusd (`GET /v1/terminal/{ticket}`) is NOT part of the PHP control plane: it is `nexus-relay`
 * (components/nexusd/cmd/nexus-relay), registered through `StreamRelay`. Without `RELAY_URL` the session carries the signed link of the earlier stage.
 */
final class TerminalController extends ApiController
{
    private const MAX_OPEN_PER_USER = 3;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly AccessGate $gate,
        private readonly FileGateway $files,
        private readonly SignedLinks $links,
        private readonly Events $events,
        private readonly Settings $settings,
        private readonly StreamRelay $relay,
        private readonly Audit $audit,
        private readonly Actor $actor,
    ) {
    }

    #[Op('POST', '/environments/{environmentId}/terminal-sessions', 'createTerminalSession', 'terminal.use')]
    public function create(string $environmentId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        $this->gate->require($environment, 'terminal');
        $this->settings->get('terminal.enabled', '1') === '0' && throw new ProblemException(403, 'terminal.disabled');
        $b = Body::from($request);
        $target = $this->files->target($environment, $b->optionalString('serviceId', 1, 26));
        $maxDefault = (int) $this->settings->get('terminal.maxMinutes', '30');
        $maxMinutes = $b->optionalInt('maxMinutes', 1, 60) ?? min(60, max(1, $maxDefault));
        $idle = min($maxMinutes, max(1, (int) $this->settings->get('terminal.idleMinutes', '10')));
        // an operator may ask for root INSIDE the cell (never on the host): `content.access`, a reason, audited and visible to the customer (ADR-0021, ADR-0027)
        $asRoot = $b->optionalBool('asRoot') === true;
        $reason = null;
        if ($asRoot) {
            $token = $request->attributes->get('_token');
            !($token instanceof ApiToken && $token->isPersonal()) && $request->attributes->get('_service_account') === null && $user->isOperator() && $this->access->can('content.access')
                || throw new ProblemException(403, 'auth.forbidden', ['capability' => 'content.access']);
            $reason = trim($b->string('reason', 3, 500));
        }
        $cols = $b->optionalInt('cols', 20, 500) ?? 120;
        $rows = $b->optionalInt('rows', 5, 200) ?? 30;

        $open = array_filter($this->em->getRepository(TerminalSession::class)->findBy(['userId' => $user->getId()]), static fn (TerminalSession $s) => $s->isOpen());
        count($open) >= self::MAX_OPEN_PER_USER && throw ProblemException::conflict('terminal.limit');

        $openArgs = ['cols' => $cols, 'rows' => $rows, 'maxMinutes' => $maxMinutes, 'idleMinutes' => $idle, 'record' => false] + ($asRoot ? ['asRoot' => true] : []);
        // nexusd takes `asRoot` only from a `support` or `system` actor (BC-15): the operator who passed content.access acts as `support:<operator>`, a normal shell stays the user's call
        $opened = $asRoot
            ? $this->actor->as(null, 'support:'.$user->getId(), fn () => $this->files->call($target, 'terminal.open', $openArgs))
            : $this->files->call($target, 'terminal.open', $openArgs);
        // `service`: the shell runs in the instance of an image service (ADR-0028), not in the cell (user, directory and environment come from the instance, never from here)
        $inInstance = $target instanceof Service && $target->isImageService();
        $session = new TerminalSession($environment, $user->getId(), $target instanceof Service ? $target->getId() : null, $maxMinutes, $idle, false, new \DateTimeImmutable('+'.SignedLinks::TTL.' seconds'), $inInstance ? TerminalSession::SERVICE : TerminalSession::CELL);
        $this->em->persist($session);
        $this->em->flush();
        $node = $environment->getProject()->getNode();
        // with a stream relay the browser gets a relay token (the relay holds the nexusd ticket); without one the signed link of the earlier stage
        $token = $this->relay->enabled()
            ? $this->relay->register($node, StreamRelay::TERMINAL, (string) ($opened['ticket'] ?? ''))
            : $this->links->make('terminal', ['sid' => $session->getId(), 'uid' => $user->getId(), 'node' => $node->getId()], (string) ($opened['ticket'] ?? ''));
        if ($asRoot) {
            $this->audit->log('operator.terminal_root', [
                'actor' => ['type' => 'support', 'id' => $user->getId()], 'category' => 'support', 'severity' => 'warning',
                'customer_id' => $environment->customerId(), 'subscription_id' => $environment->subscriptionId(), 'project_id' => $environment->projectId(), 'environment_id' => $environment->getId(),
                'resource' => ['type' => 'environment', 'id' => $environment->getId()],
                'metadata' => ['operation' => 'createTerminalSession', 'content' => 'terminal_root', 'access_reason' => $reason, 'as_root' => true, 'name' => $environment->getName()],
            ]);
        }
        $this->audit->log('terminal.session.started', $this->sessionAudit($session, $environment, $target, $user, ['reason' => $reason, 'as_root' => $asRoot, 'max_minutes' => $maxMinutes, 'recording' => false] + $this->instance($target, $opened, $asRoot)));
        if ($inInstance && $user->isOperator() && !$this->isMember($user, $environment) && $user->grants()->has(OperatorRoles::CONTENT)) {
            // every operator session on a service target is a content access (ADR-0021): the gate (`x-content`) has recorded the request, this adds what the customer needs to see
            $this->audit->log('operator.content_access', $this->sessionAudit($session, $environment, $target, $user, ['operation' => 'createTerminalSession', 'content_type' => 'terminal', 'access_reason' => $reason, 'as_root' => $asRoot] + $this->instance($target, $opened, $asRoot), 'support'));
        }
        $this->events->publish('terminal.session_started', ['environment' => $environment->getName(), 'user' => $user->getEmail(), 'recording' => false, 'asRoot' => $asRoot], $this->ids($environment));

        return $this->json($session->toArray($this->links->url('ws', '/ws/terminal/'.$token)), 201);
    }

    #[Op('DELETE', '/environments/{environmentId}/terminal-sessions/{terminalSessionId}', 'closeTerminalSession', 'terminal.use')]
    public function close(string $environmentId, string $terminalSessionId, #[CurrentUser] User $user): Response
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        $session = $this->em->find(TerminalSession::class, $terminalSessionId);
        $session !== null && $session->getEnvironment()->getId() === $environment->getId() || throw ProblemException::notFound('terminalsession.not_found');
        // others' sessions: operators and owners/admins of the subscription (`terminal.manage` in the contract)
        $session->getUserId() === $user->getId() || $this->access->can('subscription.members.manage', $environment) || throw new ProblemException(403, 'auth.forbidden', ['capability' => 'terminal.manage']);
        if (!$session->isClosed()) {
            $minutes = $session->close();
            $this->em->flush();
            $killed = $session->getUserId() !== $user->getId();
            $service = $session->getServiceId() === null ? null : $this->em->find(Service::class, $session->getServiceId());
            $this->audit->log($killed ? 'terminal.session.killed' : 'terminal.session.ended', $this->sessionAudit($session, $environment, $service ?? $environment, $user, ['minutes' => $minutes, 'recording' => false, 'reason' => $killed ? 'closed_by_admin' : 'closed_by_user']));
            $this->events->publish('terminal.session_ended', ['environment' => $environment->getName(), 'user' => $user->getEmail(), 'reason' => 'closed', 'minutes' => $minutes], $this->ids($environment));
        }

        return new Response(status: 204);
    }

    /**
     * The audit record of a session (category `access_control`, never inputs or outputs): the target is always named, for an instance also the service and the image digest.
     *
     * @param array<string, mixed> $metadata
     *
     * @return array<string, mixed>
     */
    private function sessionAudit(TerminalSession $session, Environment $environment, Environment|Service $target, User $user, array $metadata, string $category = 'access_control'): array
    {
        $metadata += ['target' => $session->getTarget(), 'service_id' => $session->getServiceId(), 'environment' => $environment->getName()];
        $session->getTarget() === TerminalSession::SERVICE && $target instanceof Service && $metadata += ['image_digest' => $target->getSpec()['image']['image']['digest'] ?? null];

        return [
            'actor' => $user->isOperator() ? ['type' => 'support', 'id' => $user->getId()] : ['type' => 'user', 'id' => $user->getId()], 'category' => $category, 'severity' => 'info',
            'customer_id' => $environment->customerId(), 'subscription_id' => $environment->subscriptionId(), 'project_id' => $environment->projectId(), 'environment_id' => $environment->getId(),
            'resource' => ['type' => 'terminal_session', 'id' => $session->getId()], 'metadata' => $metadata,
        ];
    }

    /**
     * Instance and effective user of a session on a service target: what nexusd reports (`instance`, `uid`), else the opaque service id and, for `asRoot`, uid 0.
     *
     * @param array<string, mixed> $opened
     *
     * @return array<string, mixed>
     */
    private function instance(Environment|Service $target, array $opened, bool $asRoot): array
    {
        return $target instanceof Service && $target->isImageService()
            ? ['instance' => is_string($opened['instance'] ?? null) ? $opened['instance'] : $target->getWorkload(), 'uid' => is_int($opened['uid'] ?? null) ? $opened['uid'] : ($asRoot ? 0 : null)]
            : [];
    }

    private function isMember(User $user, Environment $environment): bool
    {
        foreach ($user->getMemberships() as $m) {
            if ($m->isActive() && ($m->getSubscription()?->getId() === $environment->subscriptionId() || $m->getCustomer()?->getId() === $environment->customerId())) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string> */
    private function ids(Environment $environment): array
    {
        return ['customerId' => $environment->customerId(), 'subscriptionId' => (string) $environment->subscriptionId(), 'projectId' => $environment->projectId(), 'environmentId' => $environment->getId()];
    }
}
