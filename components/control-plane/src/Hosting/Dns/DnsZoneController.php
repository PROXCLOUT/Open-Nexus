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
use App\Entity\Domain;
use App\Entity\DnsProvider;
use App\Entity\DnsZone;
use App\Entity\DnsZoneSnapshot;
use App\Entity\Subscription;
use App\Entity\User;
use App\Event\Events;
use App\Hosting\ConditionalReauth;
use App\Hosting\Dns\Template\DnsTemplates;
use App\Hosting\Dns\Template\TemplateSync;
use App\Hosting\HostingDiagnosis;
use App\Hosting\HostingErrors;
use App\Job\JobQueue;
use App\Security\Access;
use App\Security\Visibility;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class DnsZoneController extends ApiController
{
    private const HOSTNAME = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly DnsBackend $backend,
        private readonly DnsZones $zones,
        private readonly ZoneRecords $records,
        private readonly Lookup $lookup,
        private readonly JobQueue $jobs,
        private readonly Events $events,
        private readonly ConditionalReauth $reauth,
        private readonly ZoneReconciler $reconciler,
        private readonly ZoneSnapshots $snapshots,
        private readonly ProviderSync $sync,
        private readonly DnsTemplates $templates,
        private readonly TemplateSync $templateSync,
        #[Autowire('%env(NEXUS_BASE_DOMAIN)%')]
        private readonly string $baseDomain,
    ) {
    }

    #[Op('GET', '/dns/zones', 'listDnsZones', 'dns.read')]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $qb = Visibility::subscriptions($this->em->createQueryBuilder()->select('z')->from(DnsZone::class, 'z')->join('z.subscription', 's'), 's', $user);
        Filters::apply($qb, $request, ['subscriptionId' => 's.id', 'customerId' => 'IDENTITY(s.customer)', 'providerId' => 'IDENTITY(z.provider)', 'syncStatus' => 'z.syncStatus']);

        return $this->json(Page::from($request)->query($qb, 'z', ['z.domain'], ['domain' => 'z.domain', 'createdAt' => 'z.createdAt', 'serial' => 'z.serial'], 'domain', fn (DnsZone $z) => $this->view($z, $user)));
    }

    #[Op('POST', '/dns/zones', 'createDnsZone', 'dns.manage')]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $b = Body::from($request);
        $subscription = $this->access->load(Subscription::class, $b->string('subscriptionId', 1, 26), 'dns.manage');
        $domain = strtolower($b->string('domain', 3, 253));
        preg_match(self::HOSTNAME, $domain) === 1 && $domain !== $this->baseDomain && !str_ends_with($domain, '.'.$this->baseDomain) || throw new ProblemException(422, 'dns.domain_invalid', ['domain' => $domain]);
        $this->em->getRepository(DnsZone::class)->findOneBy(['domain' => $domain]) === null || throw ProblemException::conflict('dns.zone_exists');
        $provider = $this->provider($b->optionalString('providerId', 1, 26));

        $zone = new DnsZone($subscription, $provider, $domain, $this->backend->nameservers($provider));
        $this->em->persist($zone);
        $this->em->flush();
        $job = $this->jobs->enqueue('dns.zone_create', $user, $domain, ['zoneId' => $zone->getId(), 'applyTemplate' => $b->optionalBool('applyTemplate') ?? true, 'dnssec' => $b->optionalBool('dnssec') ?? false], $zone, ['type' => 'dnszone', 'id' => $zone->getId()]);

        return $this->accepted($job);
    }

    #[Op('GET', '/dns/zones/{zoneId}', 'getDnsZone', 'dns.read')]
    public function show(string $zoneId, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json($this->view($this->access->load(DnsZone::class, $zoneId), $user));
    }

    #[Op('PATCH', '/dns/zones/{zoneId}', 'updateDnsZone', 'dns.manage')]
    public function update(string $zoneId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $zone = $this->access->load(DnsZone::class, $zoneId);
        $b = Body::from($request);
        $payload = ['zoneId' => $zone->getId()];
        $force = $b->optionalBool('force') ?? false;
        if ($b->has('dnssec') && $b->optionalBool('dnssec') !== null && $b->optionalBool('dnssec') !== $zone->getDnssec()['enabled']) {
            $payload['dnssec'] = $b->optionalBool('dnssec');
            if ($payload['dnssec'] === false) {
                $this->reauth->require($request, $user);
                $zone->getDnssec()['status'] === 'active' && !$force && throw ProblemException::conflict('dns.dnssec_ds_present');
            }
        }
        if ($b->has('mailManaged') && $b->optionalBool('mailManaged') !== null) {
            $payload['mailManaged'] = $b->optionalBool('mailManaged');
            $payload['mailManaged'] === false && !$force && $this->activeMailDomains($zone) > 0 && throw ProblemException::conflict('dns.zone_in_use');
        }
        $zone->getStatus() === 'active' || throw ProblemException::conflict('dns.zone_not_ready');

        return $this->accepted($this->jobs->enqueue('dns.zone_update', $user, $zone->getDomain(), $payload, $zone, ['type' => 'dnszone', 'id' => $zone->getId()]));
    }

    #[Op('DELETE', '/dns/zones/{zoneId}', 'deleteDnsZone', 'dns.manage')]
    public function delete(string $zoneId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $zone = $this->access->load(DnsZone::class, $zoneId);
        $this->activeMailDomains($zone) > 0 && throw ProblemException::conflict('dns.zone_in_use');
        $domains = array_filter($this->em->getRepository(Domain::class)->findAll(), static fn (Domain $d) => $d->customerId() === $zone->customerId() && ($d->getHostname() === $zone->getDomain() || str_ends_with($d->getHostname(), '.'.$zone->getDomain())));
        $steps = [['plan.dns_zone_delete', ['domain' => $zone->getDomain(), 'count' => $this->records->count($zone)]]];
        $domains === [] || $steps[] = ['plan.dns_zone_domains', ['count' => count($domains)]];

        return $this->planOrJob($request, new Plan('dns.zone.delete', $steps, true), fn () => $this->jobs->enqueue('dns.zone_delete', $user, $zone->getDomain(), ['zoneId' => $zone->getId()], $zone, ['type' => 'dnszone', 'id' => $zone->getId()]));
    }

    #[Op('POST', '/dns/zones/{zoneId}/apply-template', 'applyDnsTemplate', 'dns.manage')]
    public function applyTemplate(string $zoneId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $zone = $this->access->load(DnsZone::class, $zoneId);
        $zone->getStatus() === 'active' || throw ProblemException::conflict('dns.zone_not_ready');
        $removeObsolete = Body::from($request)->optionalBool('removeObsolete') ?? false;
        $payload = ['zoneId' => $zone->getId(), 'removeObsolete' => $removeObsolete];
        $enqueue = fn () => $this->jobs->enqueue('dns.template_apply', $user, $zone->getDomain(), $payload, $zone, ['type' => 'dnszone', 'id' => $zone->getId()]);
        if ($this->templates->assignments($zone) !== []) {
            // the assigned templates with the conflict rules: the plan is the summary of the preview
            $summary = TemplateSync::present($this->templateSync->plan($zone, $removeObsolete))['summary'];
            $steps = [['plan.dns_template_summary', ['add' => $summary['create'], 'update' => $summary['update'], 'skip' => $summary['skipped']]]];
            $removeObsolete && $steps[] = ['plan.dns_template_delete', ['count' => $summary['delete']]];

            return $this->planOrJob($request, new Plan('dns.template.apply', $steps, $summary['delete'] > 0), $enqueue);
        }
        $steps = [];
        foreach ($this->records->template($zone) as $t) {
            $exists = $this->records->find($zone, $t['name'], $t['type'], $t['value']) !== null || $this->zones->conflicts($zone, $t['name'], $t['type']);
            $steps[] = [$exists ? 'plan.dns_template_skipped' : 'plan.dns_template_would_add', ['name' => $t['name'], 'type' => $t['type'], 'value' => $t['value']]];
        }

        return $this->planOrJob($request, new Plan('dns.template.apply', $steps), $enqueue);
    }

    #[Op('POST', '/dns/zones/{zoneId}/import', 'importDnsZone', 'dns.manage')]
    public function import(string $zoneId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $zone = $this->access->load(DnsZone::class, $zoneId);
        $b = Body::from($request);
        $text = $b->string('text', 1, 1048576);
        $mode = $b->optionalString('mode') ?? 'merge';
        in_array($mode, ['merge', 'replace'], true) || throw ProblemException::invalid('mode', 'merge or replace');
        $zone->getStatus() === 'active' || throw ProblemException::conflict('dns.zone_not_ready');
        [$add, $remove] = $this->zones->importPreview($zone, BindFile::parse($zone->getDomain(), $text), $mode);
        $steps = [['plan.dns_import_add', ['count' => count($add)]]];
        $mode === 'replace' && $steps[] = ['plan.dns_import_replace', ['count' => count($remove)]];

        return $this->planOrJob($request, new Plan('dns.zone.import', $steps, $mode === 'replace' && $remove !== []), fn () => $this->jobs->enqueue('dns.import_apply', $user, $zone->getDomain(), ['zoneId' => $zone->getId(), 'mode' => $mode, 'text' => $text], $zone, ['type' => 'dnszone', 'id' => $zone->getId()]));
    }

    #[Op('GET', '/dns/zones/{zoneId}/export', 'exportDnsZone', 'dns.read')]
    public function export(string $zoneId): Response
    {
        $zone = $this->access->load(DnsZone::class, $zoneId);

        return new Response(BindFile::export($zone, $this->records->all($zone), 'hostmaster.'.$zone->getDomain()), 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    #[Op('POST', '/dns/zones/{zoneId}/check', 'checkDnsZone', 'dns.manage')]
    public function check(string $zoneId): JsonResponse
    {
        $zone = $this->access->load(DnsZone::class, $zoneId);
        $last = $zone->getLastCheckAt();
        $last !== null && $last > new \DateTimeImmutable('-1 minute') && throw new ProblemException(429, 'dns.check_rate_limited');
        $zone->touchCheck();

        $expected = $zone->getNameservers();
        $found = $this->lookup->nameservers($zone->getDomain());
        sort($expected);
        sort($found);
        $status = match (true) {
            $zone->getProvider()->getType() === 'cloudflare' && $zone->getProviderStatus() === 'active' => 'external',
            $expected === [] => 'unknown',
            $found === [] => 'pending',
            $found === $expected => 'ok',
            default => 'mismatch',
        };
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $zone->setDelegation(['status' => $status, 'found' => $found, 'checkedAt' => $now]);
        $nodes = HostingErrors::guard(fn () => $this->zones->refreshStatus($zone));
        $mismatches = $this->resolverMismatches($zone);
        $dnssec = $zone->getDnssec();
        $diagnosis = null;
        if ($status === 'mismatch') {
            $diagnosis = HostingDiagnosis::of('dns.delegation_mismatch', ['expected' => implode(',', $expected), 'found' => implode(',', $found)], ['zoneId' => $zone->getId()]);
            $this->events->publish('dns.delegation_mismatch', ['domain' => $zone->getDomain(), 'expected' => implode(',', $expected), 'found' => implode(',', $found)], $this->zones->ids($zone), 'dns.delegation_mismatch:'.$zone->getId().':'.date('Ymd'));
        }
        $this->em->flush();

        return $this->json([
            'checkedAt' => $now,
            'delegation' => ['status' => $status, 'expected' => $expected, 'found' => $found],
            'serial' => ['expected' => $zone->getSerial(), 'nodes' => $nodes],
            'dnssec' => ['status' => !$dnssec['enabled'] ? 'off' : ($dnssec['status'] === 'active' ? 'ok' : 'ds_missing')],
            'resolvers' => [['resolver' => 'system', 'ok' => $mismatches === [], 'mismatches' => $mismatches]],
            'diagnosis' => $diagnosis,
        ]);
    }

    #[Op('POST', '/dns/zones/{zoneId}/sync', 'syncDnsZone', 'dns.manage')]
    public function sync(string $zoneId, #[CurrentUser] User $user): JsonResponse
    {
        $zone = $this->access->load(DnsZone::class, $zoneId);
        $zone->getStatus() === 'active' || throw ProblemException::conflict('dns.zone_not_ready');

        return $this->accepted($this->jobs->enqueue('dns.sync', $user, $zone->getDomain(), ['zoneId' => $zone->getId()], $zone, ['type' => 'dnszone', 'id' => $zone->getId()]));
    }

    /** Reads the provider and the zone's records again and takes over what is new there (job `dns.reconcile`) */
    #[Op('POST', '/dns/zones/{zoneId}/reconcile', 'reconcileDnsZone', 'dns.manage')]
    public function reconcile(string $zoneId, #[CurrentUser] User $user): JsonResponse
    {
        $zone = $this->access->load(DnsZone::class, $zoneId);
        $this->reconcilable($zone);

        return $this->accepted($this->jobs->enqueue('dns.reconcile', $user, $zone->getDomain(), ['zoneId' => $zone->getId()], $zone, ['type' => 'dnszone', 'id' => $zone->getId()]));
    }

    /** What differs between the platform and the provider, read live, nothing changed */
    #[Op('GET', '/dns/zones/{zoneId}/drift', 'getDnsZoneDrift', 'dns.manage')]
    public function drift(string $zoneId): JsonResponse
    {
        $zone = $this->access->load(DnsZone::class, $zoneId);
        $this->reconcilable($zone);
        try {
            $diff = $this->reconciler->diff($zone);
        } catch (ProviderException $e) {
            throw $e->toProblem();
        }

        return $this->json(['checkedAt' => gmdate('Y-m-d\TH:i:s\Z')] + $diff);
    }

    #[Op('GET', '/dns/zones/{zoneId}/snapshots', 'listDnsZoneSnapshots', 'dns.read')]
    public function snapshotList(string $zoneId, Request $request): JsonResponse
    {
        $zone = $this->access->load(DnsZone::class, $zoneId);
        $qb = $this->em->createQueryBuilder()->select('s')->from(DnsZoneSnapshot::class, 's')->where('s.zone = :z')->setParameter('z', $zone);

        return $this->json(Page::from($request)->query($qb, 's', [], ['createdAt' => 's.createdAt'], '-createdAt', static fn (DnsZoneSnapshot $s) => $s->toArray()));
    }

    /** Plan: how many records come back, change and go; confirmed: job `dns.snapshot_restore` (takes a snapshot of its own first) */
    #[Op('POST', '/dns/zones/{zoneId}/snapshots/{snapshotId}/restore', 'restoreDnsZoneSnapshot', 'dns.manage')]
    public function restore(string $zoneId, string $snapshotId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $zone = $this->access->load(DnsZone::class, $zoneId);
        $zone->getStatus() === 'active' || throw ProblemException::conflict('dns.zone_not_ready');
        $snapshot = $this->em->find(DnsZoneSnapshot::class, $snapshotId);
        $snapshot !== null && $snapshot->getZone()->getId() === $zone->getId() || throw ProblemException::notFound('dnssnapshot.not_found');
        $plan = $this->snapshots->preview($zone, $snapshot);
        $steps = [['plan.dns_restore_summary', ['add' => count($plan['add']), 'update' => count($plan['update']), 'remove' => count($plan['remove'])]]];

        return $this->planOrJob($request, new Plan('dns.snapshot.restore', $steps, $plan['remove'] !== []), fn () => $this->jobs->enqueue('dns.snapshot_restore', $user, $zone->getDomain(), ['zoneId' => $zone->getId(), 'snapshotId' => $snapshot->getId()], $zone, ['type' => 'dnszone', 'id' => $zone->getId()]));
    }

    private function reconcilable(DnsZone $zone): void
    {
        $this->sync->handles($zone->getProvider()) || throw ProblemException::conflict('dns.reconcile_unsupported');
        $zone->getStatus() === 'active' || throw ProblemException::conflict('dns.zone_not_ready');
    }

    private function provider(?string $id): DnsProvider
    {
        if ($id !== null) {
            return $this->em->find(DnsProvider::class, $id) ?? throw ProblemException::invalid('providerId', 'unknown provider');
        }

        return $this->em->getRepository(DnsProvider::class)->findOneBy(['isDefault' => true]) ?? $this->em->getRepository(DnsProvider::class)->findOneBy([]) ?? throw new ProblemException(422, 'dns.provider_missing');
    }

    /** @return int mail domains of the subscription on this zone that are not already being deleted */
    private function activeMailDomains(DnsZone $zone): int
    {
        $n = 0;
        foreach ($this->em->getRepository(\App\Entity\MailDomain::class)->findBy(['subscription' => $zone->getSubscription()]) as $m) {
            ($m->getDomain() === $zone->getDomain() || str_ends_with($m->getDomain(), '.'.$zone->getDomain())) && $m->getStatus() !== 'pending_deletion' && ++$n;
        }

        return $n;
    }

    /** @return list<array{name: string, type: string, expected: string, found: string|null}> records the public lookup does not show (A, AAAA, CNAME, TXT of the user and template records) */
    private function resolverMismatches(DnsZone $zone): array
    {
        if ($zone->getDelegation()['status'] !== 'ok') {
            return [];
        }
        $out = [];
        foreach (array_slice(array_filter($this->records->all($zone), static fn ($r) => in_array($r->getManagedBy(), ['user', 'template'], true) && in_array($r->getType(), ['A', 'AAAA', 'CNAME', 'TXT'], true)), 0, 10) as $r) {
            $answers = $this->lookup->records($r->getName(), $r->getType());
            in_array($r->getValue(), $answers, true) || $out[] = ['name' => $r->getName(), 'type' => $r->getType(), 'expected' => $r->getValue(), 'found' => $answers[0] ?? null];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function view(DnsZone $zone, User $user): array
    {
        return $zone->toArray($user->grants()->operator, $this->records->count($zone), $this->access->permissions($zone, ['dns.']), $this->records->driftCount($zone));
    }
}
