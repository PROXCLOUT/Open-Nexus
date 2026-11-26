<?php

declare(strict_types=1);

namespace App\Hosting\Dns\Tunnel;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Customer;
use App\Entity\DnsTunnel;
use App\Entity\DnsTunnelHostname;
use App\Entity\Subscription;
use App\Entity\User;
use App\Job\JobQueue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Cloudflare Tunnels and their public hostnames (ADR-0025 §6). Tunnel permissions are separate from DNS permissions: `dns.tunnel.read` shows the
 * tunnels assigned to a customer, `dns.tunnel.manage` (operators) assigns tunnels and hostnames. Hostname changes are plan → confirm and jobs.
 */
final class DnsTunnelController extends ApiController
{
    private const SERVICE = '/^(https?:\/\/[A-Za-z0-9.\-_\[\]:]+(\/[^\s]*)?|http_status:[1-5][0-9]{2})$/';
    private const HOSTNAME = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/';

    public function __construct(private readonly EntityManagerInterface $em, private readonly Tunnels $tunnels, private readonly JobQueue $jobs, private readonly Audit $audit)
    {
    }

    #[Op('GET', '/dns/tunnels', 'listDnsTunnels', 'dns.tunnel.read')]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $operator = $user->grants()->operator;
        $qb = $this->em->createQueryBuilder()->select('t')->from(DnsTunnel::class, 't');
        if (!$operator) {
            $grants = $user->grants();
            $qb->andWhere('t.customerId IN (:cs) OR t.subscriptionId IN (:ss)')->setParameter('cs', array_keys($grants->customers) ?: [''])->setParameter('ss', array_keys($grants->subscriptions) ?: ['']);
        }
        foreach (['providerId' => 'IDENTITY(t.provider)', 'customerId' => 't.customerId'] as $param => $field) {
            is_string($v = $request->query->get($param)) && $v !== '' && $qb->andWhere("{$field} = :f_{$param}")->setParameter("f_{$param}", $v);
        }

        return $this->json(Page::from($request)->query($qb, 't', ['t.name', 't.tunnelId'], ['name' => 't.name', 'status' => 't.status'], 'name', fn (DnsTunnel $t) => $this->view($t, $operator)));
    }

    #[Op('POST', '/dns/tunnels/sync', 'syncDnsTunnels', 'dns.tunnel.manage')]
    public function sync(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $providerId = Body::from($request)->optionalString('providerId', 1, 26);
        $providers = $this->tunnels->providers($providerId);
        if ($providers === []) {
            $providerId !== null && $this->em->find(\App\Entity\DnsProvider::class, $providerId) === null && throw ProblemException::notFound('dnsprovider.not_found');
            throw ProblemException::conflict('dns.tunnel_no_provider');
        }

        return $this->accepted($this->jobs->enqueue('dns.tunnel_sync', $user, 'tunnels', ['providerId' => $providerId], null, ['type' => 'dnstunnel', 'id' => $providerId ?? 'all']));
    }

    #[Op('PATCH', '/dns/tunnels/{tunnelId}', 'updateDnsTunnel', 'dns.tunnel.manage')]
    public function update(string $tunnelId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tunnel = $this->find($tunnelId);
        $b = Body::from($request);
        $customerId = $b->has('customerId') ? $b->optionalString('customerId', 1, 26) : $tunnel->getCustomerId();
        $subscriptionId = $b->has('subscriptionId') ? $b->optionalString('subscriptionId', 1, 26) : $tunnel->getSubscriptionId();
        $customerId === null || $this->em->find(Customer::class, $customerId) !== null || throw ProblemException::notFound('customer.not_found');
        if ($subscriptionId !== null) {
            $subscription = $this->em->find(Subscription::class, $subscriptionId) ?? throw ProblemException::notFound('subscription.not_found');
            $customerId === null && $customerId = $subscription->customerId();
            $subscription->customerId() === $customerId || throw ProblemException::invalid('subscriptionId', 'belongs to another customer');
        }
        $tunnel->assign($customerId, $subscriptionId);
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'dns.tunnel.assigned', $tunnel->getName(), ['tunnelId' => $tunnel->getTunnelId(), 'customerId' => $customerId, 'subscriptionId' => $subscriptionId]);

        return $this->json($this->view($tunnel, true));
    }

    #[Op('POST', '/dns/tunnels/{tunnelId}/hostnames', 'assignDnsTunnelHostname', 'dns.tunnel.manage')]
    public function assign(string $tunnelId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tunnel = $this->find($tunnelId);
        $b = Body::from($request);
        $hostname = strtolower(rtrim($b->string('hostname', 3, 253), '.'));
        preg_match(self::HOSTNAME, $hostname) === 1 || throw ProblemException::invalid('hostname', 'hostname');
        $service = $b->optionalString('service', 1, 255) ?? Tunnels::DEFAULT_SERVICE;
        preg_match(self::SERVICE, $service) === 1 || throw ProblemException::invalid('service', 'http(s) address or http_status:<code>');
        ['zone' => $zone, 'adopt' => $adopt] = $this->tunnels->guard($tunnel, $hostname, $service);

        $steps = [
            ['plan.dns_tunnel_dns', ['hostname' => $hostname, 'target' => $tunnel->cnameTarget(), 'existing' => $adopt !== null ? 'yes' : 'no']],
            ['plan.dns_tunnel_route', ['hostname' => $hostname, 'service' => $service, 'tunnel' => $tunnel->getName()]],
        ];

        return $this->planOrJob($request, new Plan('dns.tunnel.hostname.assign', $steps), function () use ($tunnel, $zone, $hostname, $service, $user) {
            $row = new DnsTunnelHostname($tunnel, $zone, $hostname, $service);
            $this->em->persist($row);
            $this->em->flush();
            $this->audit->record($user->getEmail(), 'dns.tunnel.hostname_requested', $hostname, ['tunnel' => $tunnel->getName(), 'service' => $service], $zone->getSubscription());

            return $this->jobs->enqueue('dns.tunnel_assign', $user, $hostname, ['hostnameId' => $row->getId()], $zone, ['type' => 'dnstunnel', 'id' => $tunnel->getId()]);
        });
    }

    #[Op('DELETE', '/dns/tunnels/{tunnelId}/hostnames/{hostnameId}', 'unassignDnsTunnelHostname', 'dns.tunnel.manage')]
    public function unassign(string $tunnelId, string $hostnameId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tunnel = $this->find($tunnelId);
        $row = $this->em->find(DnsTunnelHostname::class, $hostnameId);
        $row !== null && $row->getTunnel()->getId() === $tunnel->getId() || throw ProblemException::notFound('dnstunnel.hostname_not_found');
        $steps = [['plan.dns_tunnel_unroute', ['hostname' => $row->getHostname(), 'tunnel' => $tunnel->getName()]], ['plan.dns_tunnel_undns', ['hostname' => $row->getHostname()]]];

        return $this->planOrJob($request, new Plan('dns.tunnel.hostname.unassign', $steps, true), fn () => $this->jobs->enqueue('dns.tunnel_unassign', $user, $row->getHostname(), ['hostnameId' => $row->getId()], $row->getZone(), ['type' => 'dnstunnel', 'id' => $tunnel->getId()]));
    }

    private function find(string $id): DnsTunnel
    {
        return $this->em->find(DnsTunnel::class, $id) ?? throw ProblemException::notFound('dnstunnel.not_found');
    }

    /** @return array<string, mixed> */
    private function view(DnsTunnel $t, bool $operator): array
    {
        return $t->toArray(array_map(static fn (DnsTunnelHostname $h) => $h->toArray(), $this->tunnels->hostnames($t)), $operator ? ['dns.tunnel.read', 'dns.tunnel.manage'] : ['dns.tunnel.read']);
    }
}
