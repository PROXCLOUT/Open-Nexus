<?php

declare(strict_types=1);

namespace App\Hosting\Dns;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Filters;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Entity\DnsProvider;
use App\Entity\DnsZone;
use App\Entity\Subscription;
use App\Entity\User;
use App\Event\Events;
use App\Hosting\ConditionalReauth;
use App\Hosting\HostingDiagnosis;
use App\Hosting\HostingErrors;
use App\Hosting\Platform;
use App\Job\JobQueue;
use App\Security\Access;
use App\Security\Secrets;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** DNS providers (operators): the targets zones write their records to. The token is write-only. */
final class DnsProviderController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Secrets $secrets,
        private readonly DnsBackend $backend,
        private readonly Platform $platform,
        private readonly JobQueue $jobs,
        private readonly Events $events,
        private readonly ConditionalReauth $reauth,
        private readonly ExternalDns $external,
        private readonly ProviderSync $sync,
        private readonly Access $access,
    ) {
    }

    #[Op('GET', '/dns/providers', 'listDnsProviders', 'dns.provider.read')]
    public function list(Request $request): JsonResponse
    {
        $qb = Filters::apply($this->em->createQueryBuilder()->select('p')->from(DnsProvider::class, 'p'), $request, ['type' => 'p.type']);

        return $this->json(Page::from($request)->query($qb, 'p', ['p.name'], ['name' => 'p.name', 'type' => 'p.type', 'createdAt' => 'p.createdAt'], 'name', $this->view(...)));
    }

    #[Op('POST', '/dns/providers', 'createDnsProvider', 'dns.provider.manage')]
    public function create(Request $request): JsonResponse
    {
        $b = Body::from($request);
        $name = $b->string('name', 1, 80);
        $type = $b->string('type');
        in_array($type, DnsProvider::TYPES, true) || throw ProblemException::invalid('type', 'one of: '.implode(', ', DnsProvider::TYPES));
        $this->em->getRepository(DnsProvider::class)->findOneBy(['name' => $name]) === null || throw ProblemException::conflict('dnsprovider.exists');
        $token = $b->optionalString('apiToken', 1, 512);
        in_array($type, ['cloudflare', 'hetzner'], true) && $token === null && throw ProblemException::invalid('apiToken', 'required');
        $secondaries = $this->nodeIds($b);
        $provider = new DnsProvider($name, $type, $token === null ? null : $this->secrets->encrypt($token), $token === null ? null : mb_substr($token, 0, 4), $b->optionalString('accountId', 1, 100), $type === 'powerdns-local' ? $this->platform->node($b->optionalString('primaryNodeId', 1, 26))->getId() : null, $type === 'powerdns-local' ? $secondaries : [], $this->nameservers($b), $b->optionalInt('defaultTtl', 30, 86400), $b->optionalBool('isDefault') ?? false);
        if ($type === 'powerdns-local') {
            foreach (array_unique([$provider->getPrimaryNodeId(), ...$provider->getSecondaryNodeIds()]) as $nodeId) {
                $this->platform->ensure($this->platform->node($nodeId), 'dns');
            }
        }
        $this->verify($provider);
        $provider->isDefault() && $this->clearDefault();
        $this->em->persist($provider);
        $this->em->flush();

        return $this->json($this->view($provider), 201);
    }

    #[Op('GET', '/dns/providers/{dnsProviderId}', 'getDnsProvider', 'dns.provider.read')]
    public function show(string $dnsProviderId): JsonResponse
    {
        return $this->json($this->view($this->find($dnsProviderId)));
    }

    #[Op('PATCH', '/dns/providers/{dnsProviderId}', 'updateDnsProvider', 'dns.provider.manage')]
    public function update(string $dnsProviderId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $provider = $this->find($dnsProviderId);
        $b = Body::from($request);
        ($b->has('apiToken') || $b->has('type') || $b->has('secondaryNodeIds')) && $this->reauth->require($request, $user);
        $type = $b->optionalString('type') ?? $provider->getType();
        in_array($type, DnsProvider::TYPES, true) || throw ProblemException::invalid('type', 'one of: '.implode(', ', DnsProvider::TYPES));
        $type !== $provider->getType() && $this->zoneCount($provider) > 0 && throw ProblemException::conflict('dns.provider_in_use');
        $name = $b->optionalString('name', 1, 80) ?? $provider->getName();
        $existing = $this->em->getRepository(DnsProvider::class)->findOneBy(['name' => $name]);
        $existing === null || $existing->getId() === $provider->getId() || throw ProblemException::conflict('dnsprovider.exists');

        if ($b->has('apiToken')) {
            $token = $b->optionalString('apiToken', 0, 512) ?? '';
            if ($token === '') {
                $this->zoneCount($provider) > 0 && throw ProblemException::conflict('dns.provider_in_use');
                $provider->setToken(null, null);
            } else {
                $provider->setToken($this->secrets->encrypt($token), mb_substr($token, 0, 4));
            }
        }
        $provider->change(
            $name, $type, $b->has('accountId') ? $b->optionalString('accountId', 1, 100) : $provider->getAccountId(),
            $type === 'powerdns-local' ? ($b->has('primaryNodeId') ? $this->platform->node($b->optionalString('primaryNodeId', 1, 26))->getId() : ($provider->getPrimaryNodeId() ?? $this->platform->node()->getId())) : null,
            $type === 'powerdns-local' ? ($b->has('secondaryNodeIds') ? $this->nodeIds($b) : $provider->getSecondaryNodeIds()) : [],
            $b->has('nameservers') ? $this->nameservers($b) : $provider->getNameservers(),
            $b->has('defaultTtl') ? $b->optionalInt('defaultTtl', 30, 86400) : $provider->getDefaultTtl(),
            $b->optionalBool('isDefault') ?? $provider->isDefault(),
        );
        $provider->isDefault() && $this->clearDefault($provider);
        $this->em->flush();

        return $this->json($this->view($provider));
    }

    #[Op('DELETE', '/dns/providers/{dnsProviderId}', 'deleteDnsProvider', 'dns.provider.manage')]
    public function delete(string $dnsProviderId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $provider = $this->find($dnsProviderId);
        $this->zoneCount($provider) > 0 && throw ProblemException::conflict('dns.provider_in_use');

        return $this->planOrJob(
            $request,
            new Plan('dns.provider.delete', [['plan.dns_provider_delete', ['name' => $provider->getName()]]], true),
            fn () => $this->jobs->enqueue('dns.provider_delete', $user, $provider->getName(), ['providerId' => $provider->getId()], null, ['type' => 'dnsprovider', 'id' => $provider->getId()]),
        );
    }

    #[Op('POST', '/dns/providers/{dnsProviderId}/test', 'testDnsProvider', 'dns.provider.manage')]
    public function test(string $dnsProviderId): JsonResponse
    {
        $provider = $this->find($dnsProviderId);
        $checks = HostingErrors::guard(fn () => $this->backend->test($provider));
        $failed = array_values(array_filter($checks, static fn (array $c) => !$c['ok']));
        $provider->recordCheck($failed === [], $failed === [] ? null : $this->diagnosis($failed[0]['code'] ?? 'dns.provider_unreachable', $provider->getId()));
        $this->em->flush();
        $failed === [] || $this->events->publish('dns.provider_error', ['provider' => $provider->getName(), 'code' => (string) ($failed[0]['code'] ?? 'dns.provider_unreachable')], [], 'dns.provider_error:'.$provider->getId().':'.date('Ymd'));

        return $this->json(['ok' => $failed === [], 'checks' => $checks]);
    }

    /** The zones of the provider's account, live, with the ones already in the platform marked */
    #[Op('GET', '/dns/providers/{dnsProviderId}/zones', 'listDnsProviderZones', 'dns.provider.manage')]
    public function zones(string $dnsProviderId): JsonResponse
    {
        $provider = $this->api($this->find($dnsProviderId));
        $zones = $this->call(fn () => $this->external->zones($provider->getType(), $this->sync->token($provider), $provider->getAccountId()));
        $known = [];
        foreach ($this->em->getRepository(DnsZone::class)->findBy(['provider' => $provider]) as $z) {
            $known[$z->getProviderZoneId() ?? $z->getDomain()] = $z;
        }
        $items = array_map(static function (ProviderZone $z) use ($known): array {
            $local = $known[$z->id] ?? $known[$z->name] ?? null;

            return ['providerZoneId' => $z->id, 'name' => $z->name, 'status' => $z->status, 'nameservers' => $z->nameservers, 'imported' => $local !== null, 'zoneId' => $local?->getId()];
        }, $zones);

        return $this->json(['items' => $items, 'total' => count($items)]);
    }

    /** Takes a zone of the account into the platform (job `dns.zone_import`): records become `external`, nothing is written to the provider */
    #[Op('POST', '/dns/providers/{dnsProviderId}/zones', 'importDnsProviderZone', 'dns.provider.manage')]
    public function importZone(string $dnsProviderId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $provider = $this->api($this->find($dnsProviderId));
        $b = Body::from($request);
        $subscription = $this->access->load(Subscription::class, $b->string('subscriptionId', 1, 26));
        $zoneId = $b->string('providerZoneId', 1, 64);
        $found = $this->call(fn () => $this->external->zone($provider->getType(), $this->sync->token($provider), $zoneId));
        $this->em->getRepository(DnsZone::class)->findOneBy(['domain' => $found->name]) === null || throw ProblemException::conflict('dns.zone_exists');
        $zone = new DnsZone($subscription, $provider, $found->name, $found->nameservers);
        $zone->setProviderZone($found->id, $found->status, $found->nameservers);
        $this->em->persist($zone);
        $this->em->flush();

        return $this->accepted($this->jobs->enqueue('dns.zone_import', $user, $found->name, ['zoneId' => $zone->getId(), 'providerId' => $provider->getId()], $zone, ['type' => 'dnszone', 'id' => $zone->getId()]));
    }

    /** Only providers with an HTTP API list and import zones */
    private function api(DnsProvider $provider): DnsProvider
    {
        $this->sync->handles($provider) || throw new ProblemException(422, 'dns.provider_unsupported');

        return $provider;
    }

    /**
     * @template T
     *
     * @param \Closure(): T $call
     *
     * @return T
     */
    private function call(\Closure $call): mixed
    {
        try {
            return $call();
        } catch (ProviderException $e) {
            throw $e->toProblem();
        } catch (\RuntimeException $e) {
            throw new ProblemException(422, str_starts_with($e->getMessage(), 'dns.') ? $e->getMessage() : 'dns.provider_unsupported');
        }
    }

    private function find(string $id): DnsProvider
    {
        return $this->em->find(DnsProvider::class, $id) ?? throw ProblemException::notFound('dnsprovider.not_found');
    }

    private function zoneCount(DnsProvider $provider): int
    {
        return $this->em->getRepository(DnsZone::class)->count(['provider' => $provider]);
    }

    /** @return array<string, mixed> */
    private function view(DnsProvider $provider): array
    {
        return $provider->toArray($this->zoneCount($provider));
    }

    /** Immediately checks the access of a new provider: 422 dns.provider_auth_failed, 502 dns.provider_unreachable */
    private function verify(DnsProvider $provider): void
    {
        if ($provider->isPowerDns() || $provider->getType() === 'manual') {
            return;
        }
        foreach (HostingErrors::guard(fn () => $this->backend->test($provider)) as $check) {
            if (!$check['ok']) {
                throw new ProblemException(($check['code'] ?? '') === 'dns.provider_unreachable' ? 502 : 422, $check['code'] ?? 'dns.provider_auth_failed');
            }
        }
        $provider->recordCheck(true, null);
    }

    private function clearDefault(?DnsProvider $except = null): void
    {
        foreach ($this->em->getRepository(DnsProvider::class)->findBy(['isDefault' => true]) as $other) {
            $other === $except || $other->change($other->getName(), $other->getType(), $other->getAccountId(), $other->getPrimaryNodeId(), $other->getSecondaryNodeIds(), $other->getNameservers(), $other->getDefaultTtl(), false);
        }
    }

    /** @return list<string> */
    private function nodeIds(Body $b): array
    {
        return array_values(array_unique(array_map(fn ($id) => is_string($id) ? $this->platform->node($id)->getId() : throw ProblemException::invalid('secondaryNodeIds', 'list of node ids'), $b->optionalList('secondaryNodeIds', 0, 5) ?? [])));
    }

    /** @return list<string> */
    private function nameservers(Body $b): array
    {
        return array_map(static fn ($h) => is_string($h) && preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/', $h) === 1 ? $h : throw ProblemException::invalid('nameservers', 'hostnames'), $b->optionalList('nameservers', 0, 6) ?? []);
    }

    /** @return array<string, mixed> `ErrorDiagnosis` of a failed check */
    private function diagnosis(string $code, string $id): array
    {
        return HostingDiagnosis::of($code, [], ['dnsProviderId' => $id]);
    }
}
