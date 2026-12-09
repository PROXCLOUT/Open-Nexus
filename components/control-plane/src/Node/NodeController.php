<?php

declare(strict_types=1);

namespace App\Node;

use App\Api\ApiController;
use App\Api\Body;
use App\Audit\Audit;
use App\Auth\Approvals;
use App\Hosting\Dns\Lookup;
use App\Hosting\Mail\MailHostDns;
use App\Entity\MailServer;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Entity\JoinToken;
use App\Entity\Node;
use App\Entity\User;
use App\Job\JobQueue;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Metrics\NodeUsage;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Servers (Tag `Servers`): connecting nodes is disabled until ADR-0029 phase 2 is accepted; list them, drain and remove them, show cells with desired/actual state. */
final class NodeController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly Nodes $nodes,
        private readonly CellScanner $cells,
        private readonly NodeUsage $usage,
        private readonly JobQueue $jobs,
        private readonly Approvals $approvals,
        private readonly Audit $audit,
        private readonly Lookup $lookup,
        private readonly MailHostDns $mailHost,
        private readonly NodeJoin $join,
        private readonly MultiNodeSwitch $multiNode,
        private readonly NodeUpdate $update,
    ) {
    }

    #[Op('GET', '/system/nodes', 'listNodes', 'system.read')]
    public function list(Request $request): JsonResponse
    {
        $this->nodes->local();
        $qb = $this->em->createQueryBuilder()->select('n')->from(Node::class, 'n');
        if (is_string($status = $request->query->get('status'))) {
            $qb->andWhere('n.status = :status')->setParameter('status', $status);
        }
        if (is_string($role = $request->query->get('role'))) {
            $qb->andWhere("CONCAT(',', n.roles, ',') LIKE :role")->setParameter('role', '%,'.addcslashes($role, '%_\\').',%');
        }

        return $this->json(Page::from($request)->query($qb, 'n', ['n.name'], ['name' => 'n.name', 'status' => 'n.status', 'joinedAt' => 'n.joinedAt'], 'name', fn (Node $n) => $this->view($n)));
    }

    #[Op('GET', '/system/nodes/join-tokens', 'listJoinTokens', 'node.manage')]
    public function listTokens(Request $request): JsonResponse
    {
        $qb = $this->em->createQueryBuilder()->select('t')->from(JoinToken::class, 't');
        if (is_string($status = $request->query->get('status'))) {
            $now = new \DateTimeImmutable();
            match ($status) {
                'used' => $qb->andWhere('t.usedAt IS NOT NULL'),
                'revoked' => $qb->andWhere('t.usedAt IS NULL AND t.revokedAt IS NOT NULL'),
                'expired' => $qb->andWhere('t.usedAt IS NULL AND t.revokedAt IS NULL AND t.expiresAt <= :now')->setParameter('now', $now),
                'pending' => $qb->andWhere('t.usedAt IS NULL AND t.revokedAt IS NULL AND t.expiresAt > :now')->setParameter('now', $now),
                default => throw ProblemException::invalid('status', 'pending, used, expired or revoked'),
            };
        }

        return $this->json(Page::from($request)->query($qb, 't', ['t.name'], ['createdAt' => 't.createdAt', 'expiresAt' => 't.expiresAt'], '-createdAt', static fn (JoinToken $t) => $t->toArray()));
    }

    /**
     * Join file (ADR-0029): creates the node as `joining`, the one-time token (only its check value is stored) and the one-line file, shown once.
     * Gated by `NEXUS_MULTI_NODE_ENABLED` until the checkpoint MN-26: off = `409 node.multi_disabled`, nothing is created.
     */
    #[Op('POST', '/system/nodes/join-tokens', 'createJoinToken', 'node.manage')]
    public function createToken(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->multiNode->require();
        $body = Body::from($request);
        $created = $this->join->create(
            $body->string('name', 2, 60),
            $body->string('address', 1, 53),
            $body->optionalList('roles', 1, 1) ?? Node::WORKER_ROLES,
            $body->optionalInt('expiresInMinutes', 5, 60),
            $user->getId(),
        );
        $this->jobs->enqueue('node.connect', $user, $created['node']->getName(), ['nodeId' => $created['node']->getId()], null, ['type' => 'node', 'id' => $created['node']->getId()]);

        return $this->json($created['token']->toArray() + ['joinFile' => $created['joinFile'], 'nodeId' => $created['node']->getId(), 'fingerprint' => $created['fingerprint']], 201);
    }

    #[Op('DELETE', '/system/nodes/join-tokens/{joinTokenId}', 'revokeJoinToken', 'node.manage')]
    public function revokeToken(string $joinTokenId): Response
    {
        $token = $this->access->load(JoinToken::class, $joinTokenId);
        $token->revoke();
        $this->em->flush();

        return new Response(status: 204);
    }

    #[Op('GET', '/system/nodes/{nodeId}', 'getNode', 'system.read')]
    public function show(string $nodeId): JsonResponse
    {
        $node = $this->access->load(Node::class, $nodeId);

        return $this->json($this->view($node));
    }

    #[Op('PATCH', '/system/nodes/{nodeId}', 'updateNode', 'node.manage')]
    public function update(string $nodeId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $node = $this->access->load(Node::class, $nodeId);
        $body = Body::from($request);
        $roles = $body->optionalList('roles', 1, count(Node::ROLES)) ?? $node->getRoles();
        foreach ($roles as $role) {
            in_array($role, Node::ROLES, true) || throw ProblemException::invalid('roles', 'one of: '.implode(', ', Node::ROLES));
        }
        $node->rename($body->optionalString('name', 2, 60) ?? $node->getName(), array_values(array_unique($roles)));
        $addressChanged = $body->has('publicIPv4') || $body->has('publicIPv6') || $body->has('publicHostname');
        $before = [$node->getPublicIPv4(), $node->getPublicIPv6(), $node->getPublicHostname()];
        if ($addressChanged) {
            $node->setPublicAddress(
                $body->has('publicIPv4') ? PublicAddress::ipv4($body->optionalString('publicIPv4', 0, 45)) : $before[0],
                $body->has('publicIPv6') ? PublicAddress::ipv6($body->optionalString('publicIPv6', 0, 45)) : $before[1],
                $body->has('publicHostname') ? PublicAddress::hostname($body->optionalString('publicHostname', 0, 253)) : $before[2],
            );
        }
        $this->em->flush();
        if ($addressChanged && $before !== [$node->getPublicIPv4(), $node->getPublicIPv6(), $node->getPublicHostname()]) {
            $this->audit->log('node.public_address.changed', [
                'category' => 'configuration', 'actor' => ['type' => 'user', 'id' => $user->getId()], 'resource' => ['type' => 'node', 'id' => $node->getId()],
                'metadata' => ['before' => implode(' ', array_filter($before)), 'after' => implode(' ', array_filter([$node->getPublicIPv4(), $node->getPublicIPv6(), $node->getPublicHostname()]))],
            ]);
            // the mail host name follows the address of its server (our DNS only)
            foreach ($this->em->getRepository(MailServer::class)->findBy(['nodeId' => $node->getId()]) as $server) {
                $this->mailHost->publish($server);
            }
        }

        return $this->json($this->view($node));
    }

    /**
     * Compares the public address with the DNS: the host name must resolve (A/AAAA) to the stored addresses and the addresses must point back (PTR).
     * Only DNS lookups, no other external service.
     */
    #[Op('POST', '/system/nodes/{nodeId}/public-address/check', 'checkNodePublicAddress', 'node.manage')]
    public function checkPublicAddress(string $nodeId): JsonResponse
    {
        $node = $this->access->load(Node::class, $nodeId);
        $host = $node->getPublicHostname();
        $checks = [];
        foreach ([['ipv4', 'A', $node->getPublicIPv4()], ['ipv6', 'AAAA', $node->getPublicIPv6()]] as [$family, $type, $ip]) {
            if ($ip === null) {
                continue;
            }
            $found = $host === null ? [] : $this->lookup->records($host, $type);
            $checks[] = ['id' => 'hostname_'.$family, 'status' => $host === null ? 'skipped' : ($found === [] ? 'missing' : (in_array($ip, $found, true) ? 'ok' : 'mismatch')), 'expected' => $ip, 'found' => $found];
            $ptr = $this->lookup->ptr($ip);
            $checks[] = ['id' => 'ptr_'.$family, 'status' => $ptr === [] ? 'missing' : ($host === null ? 'skipped' : (in_array($host, $ptr, true) ? 'ok' : 'mismatch')), 'expected' => $host ?? '', 'found' => $ptr];
        }
        $bad = array_filter($checks, static fn (array $c) => in_array($c['status'], ['missing', 'mismatch'], true));

        return $this->json(['checkedAt' => gmdate('Y-m-d\TH:i:s\Z'), 'ok' => $checks !== [] && $bad === [], 'checks' => $checks]);
    }

    #[Op('DELETE', '/system/nodes/{nodeId}', 'removeNode', 'node.manage')]
    public function remove(string $nodeId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $node = $this->access->load(Node::class, $nodeId);
        $node->isLocal() && throw ProblemException::conflict('node.local');
        $this->nodes->cellCount($node) > 0 && throw ProblemException::conflict('node.not_empty');
        // a worker that never ran has no keys to forget: no second signature (the decommission would find nobody to ask)
        $ran = !in_array($node->getStatus(), ['joining', 'pending_approval', 'revoked'], true);

        return $this->planOrJob(
            $request,
            new Plan('node.remove', [['plan.remove_node', ['name' => $node->getName()]], ...($ran ? ['plan.second_signature'] : [])], true),
            fn () => $this->jobs->enqueue('node.remove', $user, $node->getName(), ['nodeId' => $node->getId(), 'approval' => $ran ? $this->approvals->envelope(Body::from($request), $user, 'node.decommission', 'node') : null], null, ['type' => 'node', 'id' => $node->getId()]),
        );
    }

    #[Op('POST', '/system/nodes/{nodeId}/drain', 'drainNode', 'node.manage')]
    public function drain(string $nodeId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $node = $this->access->load(Node::class, $nodeId);
        $count = $this->nodes->cellCount($node);
        $count > 0 && $this->nodes->place($node); // 409 node.no_target when nowhere to go

        return $this->planOrJob(
            $request,
            new Plan('node.drain', [['plan.drain_node', ['name' => $node->getName()]], ['plan.move_cells', ['count' => $count]], 'plan.downtime_short']),
            fn () => $this->jobs->enqueue('node.drain', $user, $node->getName(), ['nodeId' => $node->getId()], null, ['type' => 'node', 'id' => $node->getId()]),
        );
    }

    /**
     * Admission (ADR-0029, step 6) with the second signature over `node.admit` (target `node/<nodeId>/<fingerprint>/<address>`, executed by the nexusd of
     * the main server), then `node.activate` at the worker. Gated by `NEXUS_MULTI_NODE_ENABLED` (MN-26).
     */
    #[Op('POST', '/system/nodes/{nodeId}/approve', 'approveNode', 'node.manage')]
    public function approve(string $nodeId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $node = $this->access->load(Node::class, $nodeId);
        $this->multiNode->require();
        $node->isLocal() && throw ProblemException::conflict('node.local');
        $node->getStatus() === 'pending_approval' || throw ProblemException::conflict('node.not_pending');
        $node->baselineGreen() || throw ProblemException::conflict('node.baseline_failed');

        return $this->planOrJob(
            $request,
            new Plan('node.approve', [['plan.approve_node', ['name' => $node->getName(), 'address' => (string) $node->address(), 'fingerprint' => KeySets::display((string) $node->getFingerprint())]], 'plan.compare_fingerprint', 'plan.second_signature'], true),
            fn () => $this->jobs->enqueue('node.approve', $user, $node->getName(), ['nodeId' => $node->getId(), 'approval' => $this->approvals->envelope(Body::from($request), $user, 'node.admit', 'node/'.$node->getId().'/'.$node->getFingerprint().'/'.$node->address())], null, ['type' => 'node', 'id' => $node->getId()]),
        );
    }

    /** Immediate revocation (ADR-0029, O-10): `node.revoke` at the main server without a second signature; the worker is unreachable for the relay at once. */
    #[Op('POST', '/system/nodes/{nodeId}/revoke', 'revokeNode', 'node.manage')]
    public function revoke(string $nodeId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $node = $this->access->load(Node::class, $nodeId);
        $node->isLocal() && throw ProblemException::conflict('node.local');
        $this->multiNode->require();

        return $this->planOrJob(
            $request,
            new Plan('node.revoke', [['plan.revoke_node', ['name' => $node->getName()]], 'plan.revoke_secrets_hint'], true),
            fn () => $this->jobs->enqueue('node.revoke', $user, $node->getName(), ['nodeId' => $node->getId()], null, ['type' => 'node', 'id' => $node->getId()]),
        );
    }

    /** Re-admission after `opennexus node rekey` (ADR-0029, MN-31): rekey proof through the relay, then the usual check and admission with the second signature. */
    #[Op('POST', '/system/nodes/{nodeId}/rekey', 'rekeyNode', 'node.manage')]
    public function rekey(string $nodeId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $node = $this->access->load(Node::class, $nodeId);
        $node->isLocal() && throw ProblemException::conflict('node.local');
        $this->multiNode->require();

        return $this->planOrJob(
            $request,
            new Plan('node.rekey', [['plan.rekey_node', ['name' => $node->getName()]], 'plan.compare_fingerprint']),
            fn () => $this->jobs->enqueue('node.rekey', $user, $node->getName(), ['nodeId' => $node->getId()], null, ['type' => 'node', 'id' => $node->getId()]),
        );
    }

    /** Update of a worker to the version of the main server (ADR-0029, MN-32): main server first, then the workers one by one. */
    #[Op('POST', '/system/nodes/{nodeId}/update', 'upgradeNode', 'system.update')]
    public function updateWorker(string $nodeId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $node = $this->access->load(Node::class, $nodeId);
        $node->isLocal() && throw ProblemException::conflict('node.local');
        $this->multiNode->require();
        $version = $this->update->target($node);

        return $this->planOrJob(
            $request,
            new Plan('node.update', [['plan.update_node', ['name' => $node->getName(), 'from' => (string) $node->version(), 'version' => $version]], 'plan.downtime_short']),
            fn () => $this->jobs->enqueue('node.update', $user, $node->getName(), ['nodeId' => $node->getId(), 'version' => $version], null, ['type' => 'node', 'id' => $node->getId()]),
        );
    }

    /**
     * What to rotate after a worker was revoked (ADR-0029, MN-33, handbook „Server sperren“): everything its cells held or could read is to be treated as
     * known to whoever took the server. Computed from the cells the control plane placed there; nothing is rotated automatically.
     */
    #[Op('GET', '/system/nodes/{nodeId}/revoke-checklist', 'getNodeRevokeChecklist', 'system.read')]
    public function revokeChecklist(string $nodeId): JsonResponse
    {
        $node = $this->access->load(Node::class, $nodeId);
        $node->isLocal() && throw ProblemException::conflict('node.local');
        $projects = [];
        foreach ($this->cells->scan() as $cell) {
            if ($cell['projectId'] === null || !in_array($node->getId(), [$cell['nodeId'], $cell['desiredNodeId']], true)) {
                continue;
            }
            $project = $this->em->find(\App\Entity\Project::class, $cell['projectId']);
            $projects[$cell['projectId']] ??= ['projectId' => $cell['projectId'], 'name' => $project?->getName() ?? $cell['projectId'], 'cells' => []];
            $projects[$cell['projectId']]['cells'][] = $cell['name'];
        }
        $perProject = ['revoke.app_secrets', 'revoke.database_credentials', 'revoke.mail_credentials', 'revoke.api_tokens', 'revoke.deploy_keys'];
        $host = ['revoke.routes_dns', 'revoke.certificates', 'revoke.terminal_sessions', 'revoke.backup_credentials', 'revoke.reinstall'];

        return $this->json([
            'nodeId' => $nodeId,
            'projects' => array_values($projects),
            'items' => [
                ...array_map(static fn (string $k) => ['key' => $k, 'scope' => 'project'], $projects === [] ? [] : $perProject),
                ...array_map(static fn (string $k) => ['key' => $k, 'scope' => 'node'], $host),
            ],
        ]);
    }

    #[Op('GET', '/system/cells', 'listCells', 'system.read')]
    public function listCells(Request $request): JsonResponse
    {
        $page = Page::from($request);
        $sort = $page->sortField(['name', 'drift'], 'name');
        $items = array_values(array_filter($this->cells->scan(), static fn (array $c) => ($request->query->get('nodeId') === null || in_array($request->query->get('nodeId'), [$c['nodeId'], $c['desiredNodeId']], true))
            && (!$request->query->has('drift') || $c['drift'] === $request->query->getBoolean('drift'))));
        $field = ltrim($sort, '-');
        usort($items, static fn (array $a, array $b) => ($sort[0] === '-' ? -1 : 1) * ($a[$field] <=> $b[$field]));

        return $this->json($page->slice($items, static fn (array $c) => $c['name']));
    }

    /** @return array<string, mixed> */
    private function view(Node $node): array
    {
        $view = $node->toArray($this->nodes->cellCount($node), $this->usage->for($node));
        $local = $node->isLocal() || $node->getFingerprint() === null;

        return $view + ['panelFingerprint' => $local ? null : $this->join->panelFingerprint()];
    }
}
