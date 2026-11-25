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
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use App\Metrics\NodeUsage;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\DependencyInjection\Attribute\Target;

/** Servers (Tag `Servers`): connect nodes, list them, drain and remove them, show cells with desired/actual state. */
final class NodeController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly Nodes $nodes,
        private readonly NodeRegistration $registration,
        private readonly CellScanner $cells,
        private readonly NodeUsage $usage,
        private readonly JobQueue $jobs,
        private readonly Approvals $approvals,
        private readonly Audit $audit,
        private readonly Lookup $lookup,
        private readonly MailHostDns $mailHost,
        #[Target('register')]
        private readonly RateLimiterFactoryInterface $registerLimiter,
        #[Autowire('%env(DEFAULT_URI)%')]
        private readonly string $panelUrl,
    ) {
    }

    #[Op('POST', '/nodes/register', 'registerNode', 'public')]
    public function register(Request $request): JsonResponse
    {
        if (!$this->registerLimiter->create((string) $request->getClientIp())->consume()->isAccepted()) {
            throw new ProblemException(429, 'auth.too_many_attempts', ['retryAfter' => 60]);
        }

        return $this->json($this->registration->register(Body::from($request)), 201);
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

    #[Op('POST', '/system/nodes/join-tokens', 'createJoinToken', 'node.manage')]
    public function createToken(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $body = Body::from($request);
        $name = $body->string('name', 2, 60);
        $roles = $body->optionalList('roles', 1, count(Node::ROLES)) ?? ['web'];
        foreach ($roles as $role) {
            in_array($role, Node::ROLES, true) || throw ProblemException::invalid('roles', 'one of: '.implode(', ', Node::ROLES));
        }
        $minutes = $body->optionalInt('expiresInMinutes', 5, 1440) ?? 60;

        $token = JoinToken::PREFIX.bin2hex(random_bytes(24));
        $joinToken = new JoinToken($name, array_values(array_unique($roles)), JoinToken::hash($token), new \DateTimeImmutable("+{$minutes} minutes"), $user->getEmail());
        $this->em->persist($joinToken);
        $this->em->flush();

        return $this->json($joinToken->toArray() + [
            'token' => $token,
            'installCommand' => sprintf('nexusd join --panel %s --token %s', rtrim($this->panelUrl, '/'), $token),
        ], 201);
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

        return $this->planOrJob(
            $request,
            new Plan('node.remove', [['plan.remove_node', ['name' => $node->getName()]], 'plan.second_signature'], true),
            fn () => $this->jobs->enqueue('node.remove', $user, $node->getName(), ['nodeId' => $node->getId(), 'approval' => $this->approvals->envelope(Body::from($request), $user, 'node.decommission', 'node')], null, ['type' => 'node', 'id' => $node->getId()]),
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
        return $node->toArray($this->nodes->cellCount($node), $this->usage->for($node));
    }
}
