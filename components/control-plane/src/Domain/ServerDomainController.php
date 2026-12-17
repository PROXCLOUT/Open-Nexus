<?php

declare(strict_types=1);

namespace App\Domain;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Node;
use App\Entity\Project;
use App\Entity\ServerDomain;
use App\Entity\User;
use App\Job\JobQueue;
use App\Security\Access;
use App\Security\Visibility;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Server domains (Tag `Servers`, ADR-0019): connect a domain to a node, keep it healthy, release it for customers, disconnect it. */
final class ServerDomainController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly ServerDomains $serverDomains,
        private readonly JobQueue $jobs,
        private readonly Audit $audit,
        private readonly TemporaryAddresses $addresses,
    ) {
    }

    #[Op('GET', '/system/nodes/{nodeId}/domains', 'listNodeServerDomains', 'system.read')]
    public function listOfNode(string $nodeId, Request $request): JsonResponse
    {
        $node = $this->access->load(Node::class, $nodeId);
        $qb = $this->em->createQueryBuilder()->select('d')->from(ServerDomain::class, 'd')->where('d.node = :node')->setParameter('node', $node);
        if (is_string($status = $request->query->get('status'))) {
            $qb->andWhere('d.status = :status')->setParameter('status', $status);
        }

        return $this->json(Page::from($request)->query($qb, 'd', ['d.hostname'], ['hostname' => 'd.hostname', 'status' => 'd.status', 'createdAt' => 'd.createdAt'], 'hostname', $this->serverDomains->view(...)));
    }

    #[Op('POST', '/system/nodes/{nodeId}/domains', 'connectServerDomain', 'node.manage')]
    public function connect(string $nodeId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $node = $this->access->load(Node::class, $nodeId);
        $body = Body::from($request);
        $hostname = $this->serverDomains->normalize($body->string('hostname', 3, 253));
        $purpose = $body->optionalString('purpose') ?? 'temporary';
        in_array($purpose, ServerDomain::PURPOSES, true) || throw ProblemException::invalid('purpose', 'one of: '.implode(', ', ServerDomain::PURPOSES));
        $provider = $this->serverDomains->provider($body->optionalString('dnsProviderId', 1, 26));
        $zone = $body->optionalString('zone', 3, 253);

        return $this->planOrJob($request, $this->serverDomains->connectPlan($hostname, $provider), function () use ($node, $hostname, $provider, $body, $zone, $user) {
            $domain = new ServerDomain($node, $hostname, $provider?->getId(), 'temporary', false, $body->optionalBool('customerSelectable') ?? false);
            $domain->setZone($zone === null ? null : mb_strtolower($zone));
            $this->em->persist($domain);
            $this->em->flush();
            ($body->optionalBool('isDefault') ?? false) || $this->serverDomains->defaultFor($node) !== null || $this->makeDefault($domain); // the first domain of a node is its default
            ($body->optionalBool('isDefault') ?? false) && $this->makeDefault($domain);
            $this->em->flush();
            $this->audit->record($user->getEmail(), 'server_domain.connect_requested', $hostname, ['nodeId' => $node->getId(), 'serverDomainId' => $domain->getId(), 'provider' => $provider?->getType() ?? 'manual']);

            return $this->jobs->enqueue('serverdomain.connect', $user, $hostname, ['serverDomainId' => $domain->getId()], null, ['type' => 'server_domain', 'id' => $domain->getId()]);
        });
    }

    /** The domains the caller may use for temporary addresses: ready ones; customers only the released ones on nodes that host their projects. */
    #[Op('GET', '/server-domains', 'listServerDomains', 'domain.read')]
    public function selectable(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $operator = $this->access->can('node.manage');
        $qb = $this->em->createQueryBuilder()->select('d')->from(ServerDomain::class, 'd')->where("d.status = 'ready'");
        $operator || $qb->andWhere('d.customerSelectable = true');
        if (is_string($serviceId = $request->query->get('serviceId'))) {
            $service = $this->access->load(\App\Entity\Service::class, $serviceId, 'domain.read');
            $qb->andWhere('d.node = :node')->setParameter('node', $service->getEnvironment()->getProject()->getNode());
        } elseif (!$operator) {
            $nodes = Visibility::projects($this->em->createQueryBuilder()->select('IDENTITY(vis_pr.node)')->from(Project::class, 'vis_pr'), 'vis_pr', $user)->getQuery()->getSingleColumnResult();
            $nodes === [] ? $qb->andWhere('1 = 0') : $qb->andWhere('IDENTITY(d.node) IN (:nodes)')->setParameter('nodes', array_unique($nodes));
        }

        return $this->json(Page::from($request)->query($qb, 'd', ['d.hostname'], ['hostname' => 'd.hostname'], 'hostname', fn (ServerDomain $d) => $this->selectableView($d, $operator)));
    }

    #[Op('GET', '/server-domains/{serverDomainId}', 'getServerDomain', 'system.read')]
    public function show(string $serverDomainId): JsonResponse
    {
        return $this->json($this->serverDomains->view($this->access->load(ServerDomain::class, $serverDomainId)));
    }

    #[Op('PATCH', '/server-domains/{serverDomainId}', 'updateServerDomain', 'node.manage')]
    public function update(string $serverDomainId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $domain = $this->access->load(ServerDomain::class, $serverDomainId);
        $body = Body::from($request);
        $default = $body->optionalBool('isDefault');
        $default === false && $domain->isDefault() && throw ProblemException::conflict('serverdomain.default_required'); // a default is replaced by making another one default
        $domain->change($domain->isDefault(), $body->optionalBool('customerSelectable') ?? $domain->isCustomerSelectable());
        $default === true && $this->makeDefault($domain);
        $this->em->flush();
        $domain->isReady() && $this->addresses->backfill($domain->getNode());
        $this->audit->record($user->getEmail(), 'server_domain.updated', $domain->getHostname(), ['serverDomainId' => $domain->getId(), 'isDefault' => $domain->isDefault(), 'customerSelectable' => $domain->isCustomerSelectable()]);

        return $this->json($this->serverDomains->view($domain));
    }

    #[Op('DELETE', '/server-domains/{serverDomainId}', 'disconnectServerDomain', 'node.manage')]
    public function disconnect(string $serverDomainId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $domain = $this->access->load(ServerDomain::class, $serverDomainId);
        $domain->getStatus() === 'disconnecting' && throw ProblemException::conflict('serverdomain.disconnecting');

        return $this->planOrJob($request, $this->serverDomains->disconnectPlan($domain), function () use ($domain, $user) {
            $this->audit->record($user->getEmail(), 'server_domain.disconnected', $domain->getHostname(), ['serverDomainId' => $domain->getId(), 'addresses' => $this->serverDomains->addresses($domain)]);

            return $this->jobs->enqueue('serverdomain.disconnect', $user, $domain->getHostname(), ['serverDomainId' => $domain->getId()], null, ['type' => 'server_domain', 'id' => $domain->getId()]);
        });
    }

    #[Op('POST', '/server-domains/{serverDomainId}/check', 'checkServerDomain', 'node.manage')]
    public function check(string $serverDomainId, #[CurrentUser] User $user): JsonResponse
    {
        $domain = $this->access->load(ServerDomain::class, $serverDomainId);
        // a domain still waiting for its proof, or in error (a failed connect, a lost certificate), runs the idempotent connect job again
        $type = in_array($domain->getStatus(), ['pending', 'verifying', 'error'], true) ? 'serverdomain.connect' : 'serverdomain.check';

        return $this->accepted($this->jobs->enqueue($type, $user, $domain->getHostname(), ['serverDomainId' => $domain->getId()], null, ['type' => 'server_domain', 'id' => $domain->getId()]));
    }

    /** One default per node */
    private function makeDefault(ServerDomain $domain): void
    {
        foreach ($this->serverDomains->ofNode($domain->getNode()) as $other) {
            $other->change($other->getId() === $domain->getId(), $other->isCustomerSelectable());
        }
    }

    /** @return array<string, mixed> customers do not see provider, proof or state details */
    private function selectableView(ServerDomain $domain, bool $operator): array
    {
        $full = $this->serverDomains->view($domain);

        return $operator ? $full : array_intersect_key($full, array_flip(['id', 'nodeId', 'hostname', 'wildcard', 'purpose', 'status', 'isDefault', 'customerSelectable', 'exampleAddress', 'createdAt']));
    }
}
