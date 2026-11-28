<?php

declare(strict_types=1);

namespace App\Node;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Auth\Approvals;
use App\Entity\ApiToken;
use App\Entity\Node;
use App\Entity\User;
use App\Entity\Wire;
use App\Event\Events;
use App\Hosting\HostingErrors;
use App\Hosting\Files\SignedLinks;
use App\Hosting\Stream\StreamRelay;
use App\Nexusd\NexusdClients;
use App\Security\Access;
use App\Security\OperatorRoles;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Break-glass system terminal (ADR-0027): a root login shell on the host of a node, for the owner of the installation.
 *
 * The control plane only mediates. Capability `system.shell` (built-in Administrator only), fresh re-authentication (`x-reauth`), a reason, a lifetime of at most 60
 * minutes and the second signature of an approver over `host.shell.open` on the literal target `node` (nexusd verifies it itself; without a valid
 * signature, or with the switch `--allow-host-shell` off, it opens nothing). Never for tokens, service accounts or an impersonation. The session is recorded on the host
 * by nexusd; this controller writes the audit event and tells all operators.
 */
final class SystemShellController extends ApiController
{
    public function __construct(
        private readonly Access $access,
        private readonly Approvals $approvals,
        private readonly NexusdClients $clients,
        private readonly StreamRelay $relay,
        private readonly SignedLinks $links,
        private readonly Audit $audit,
        private readonly Events $events,
    ) {
    }

    #[Op('POST', '/system/nodes/{nodeId}/shell-sessions', 'createSystemShellSession', 'system.shell')]
    public function create(string $nodeId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        // a login session of a person only: tokens and service accounts never hold the capability, and this is the second wall
        $token = $request->attributes->get('_token');
        ($token instanceof ApiToken && $token->isPersonal()) || $request->attributes->get('_service_account') !== null || $request->attributes->get('_impersonation') !== null
            ? throw new ProblemException(403, 'auth.forbidden', ['capability' => OperatorRoles::SHELL]) : null;
        $node = $this->access->load(Node::class, $nodeId, OperatorRoles::SHELL);
        $b = Body::from($request);
        $reason = trim($b->string('reason', 10, 500));
        preg_match('/[\x00-\x1F\x7F]/u', $reason) === 1 && throw ProblemException::invalid('reason', 'no control characters');
        $minutes = $b->int('durationMinutes', 1, 60);
        $cols = $b->optionalInt('cols', 20, 500) ?? 120;
        $rows = $b->optionalInt('rows', 5, 200) ?? 30;
        $approval = $this->approvals->envelope($b, $user, 'host.shell.open', 'node');

        $actor = ['type' => 'user', 'id' => $user->getId()];
        try {
            $opened = $this->clients->for($node)->call('host.shell.open', ['reason' => $reason, 'ttlSeconds' => $minutes * 60, 'cols' => $cols, 'rows' => $rows], null, $approval);
        } catch (\App\Nexusd\NexusdException $e) {
            $this->audit->log('system.shell.denied', ['actor' => $actor, 'result' => 'denied', 'severity' => 'critical', 'category' => 'security', 'node_id' => $node->getId(), 'resource' => ['type' => 'node', 'id' => $node->getId()], 'metadata' => ['reason' => $reason, 'error' => $e->errorCode, 'duration_minutes' => $minutes]]);
            throw HostingErrors::map($e) ?? $e;
        }
        $ticket = (string) ($opened['ticket'] ?? '');
        $token = $this->relay->enabled()
            ? $this->relay->register($node, StreamRelay::TERMINAL, $ticket)
            : $this->links->make('terminal', ['sid' => (string) ($opened['sessionId'] ?? ''), 'uid' => $user->getId(), 'node' => $node->getId()], $ticket);
        $this->audit->log('system.shell.opened', ['actor' => $actor, 'severity' => 'critical', 'category' => 'security', 'node_id' => $node->getId(), 'resource' => ['type' => 'node', 'id' => $node->getId()], 'metadata' => ['reason' => $reason, 'duration_minutes' => $minutes, 'session_id' => $opened['sessionId'] ?? null, 'ends_at' => $opened['endsAt'] ?? null, 'credential_id' => $approval['credentialId'] ?? null]]);
        $this->events->publish('system_shell.opened', ['operator' => $user->getName(), 'node' => $node->getName(), 'minutes' => $minutes, 'reason' => $reason], ['nodeId' => $node->getId()]);

        return $this->json([
            'id' => (string) ($opened['sessionId'] ?? ''),
            'nodeId' => $node->getId(),
            'wsUrl' => $this->links->url('ws', '/ws/terminal/'.$token),
            'expiresAt' => Wire::iso(new \DateTimeImmutable('+'.SignedLinks::TTL.' seconds')),
            'endsAt' => (string) ($opened['endsAt'] ?? ''),
            'reason' => $reason,
            'recording' => true,
        ], 201);
    }
}
