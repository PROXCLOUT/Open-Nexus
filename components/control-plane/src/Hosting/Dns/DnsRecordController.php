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
use App\Entity\DnsRecord;
use App\Entity\DnsZone;
use App\Entity\User;
use App\Job\JobQueue;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class DnsRecordController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly ZoneRecords $records,
        private readonly DnsZones $zones,
        private readonly JobQueue $jobs,
    ) {
    }

    #[Op('GET', '/dns/zones/{zoneId}/records', 'listDnsRecords', 'dns.read')]
    public function list(string $zoneId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $zone = $this->access->load(DnsZone::class, $zoneId);
        $qb = $this->em->createQueryBuilder()->select('r')->from(DnsRecord::class, 'r')->where('r.zone = :z')->setParameter('z', $zone);
        Filters::apply($qb, $request, ['type' => 'r.type', 'managedBy' => 'r.managedBy']);
        if (is_string($p = $request->query->get('protected'))) {
            $protected = filter_var($p, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? throw ProblemException::invalid('protected', 'boolean');
            $qb->andWhere('r.managedBy '.($protected ? 'IN' : 'NOT IN').' (:protected)')->setParameter('protected', ['mail', 'verification', 'certificate', 'ingress', 'system']);
        }

        return $this->json(Page::from($request)->query($qb, 'r', ['r.name', 'r.value'], ['name' => 'r.name', 'type' => 'r.type', 'ttl' => 'r.ttl'], 'name', static fn (DnsRecord $r) => $r->toArray($user->grants()->operator)));
    }

    #[Op('POST', '/dns/zones/{zoneId}/records', 'createDnsRecord', 'dns.manage')]
    public function create(string $zoneId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $zone = $this->active($this->access->load(DnsZone::class, $zoneId));
        $b = Body::from($request);
        $type = $b->string('type', 1, 10);
        in_array($type, RecordData::TYPES, true) || throw RecordData::invalid('type', 'one of: '.implode(', ', RecordData::TYPES));
        $name = RecordData::name($zone->getDomain(), $b->string('name', 1, 253));
        $fields = RecordData::fields($zone->getDomain(), $type, $b);
        $ttl = $b->optionalInt('ttl', 30, 86400) ?? $this->records->defaultTtl($zone);
        $proxied = $b->optionalBool('proxied');
        $proxied === null || $zone->getProvider()->getType() === 'cloudflare' && in_array($type, ['A', 'AAAA', 'CNAME'], true) || throw RecordData::invalid('proxied', 'cloudflare A, AAAA or CNAME only');
        $comment = $b->optionalString('comment', 0, 200);

        $type === 'NS' && $name === $zone->getDomain() && throw ProblemException::conflict('dns.record_protected');
        $this->records->find($zone, $name, $type, $fields['value'], $fields['priority'], $fields['weight'], $fields['port']) === null || throw ProblemException::conflict('dns.record_conflict', ['name' => $name, 'type' => $type]);
        $this->zones->conflicts($zone, $name, $type) && throw ProblemException::conflict('dns.record_conflict', ['name' => $name, 'type' => $type]);

        $record = new DnsRecord($zone, $name, $type, $fields['value'], $ttl, $fields['priority'], $fields['weight'], $fields['port'], $proxied, $comment);
        $this->em->persist($record);
        $this->em->flush();
        $this->change($zone, $record, $user);

        return $this->json($record->toArray($user->grants()->operator), 201);
    }

    #[Op('GET', '/dns/zones/{zoneId}/records/{recordId}', 'getDnsRecord', 'dns.read')]
    public function show(string $zoneId, string $recordId, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json($this->find($zoneId, $recordId)->toArray($user->grants()->operator));
    }

    #[Op('PATCH', '/dns/zones/{zoneId}/records/{recordId}', 'updateDnsRecord', 'dns.manage')]
    public function update(string $zoneId, string $recordId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $record = $this->find($zoneId, $recordId);
        $zone = $this->active($record->getZone());
        $b = Body::from($request);
        $this->assertEditable($record, $b->optionalBool('acknowledgeProtected') ?? false, $user);

        $current = ['value' => $record->getValue(), 'priority' => $record->getPriority(), 'weight' => $record->getWeight(), 'port' => $record->getPort()];
        $changes = RecordData::fields($zone->getDomain(), $record->getType(), $b, $current);
        $new = ['ttl' => $b->has('ttl') ? ($b->optionalInt('ttl', 30, 86400) ?? $this->records->defaultTtl($zone)) : $record->getTtl()] + $changes;
        if ($b->has('proxied')) {
            $proxied = $b->optionalBool('proxied');
            $proxied === null || $zone->getProvider()->getType() === 'cloudflare' && in_array($record->getType(), ['A', 'AAAA', 'CNAME'], true) || throw RecordData::invalid('proxied', 'cloudflare A, AAAA or CNAME only');
            $new['proxied'] = $proxied;
        }
        $b->has('comment') && $new['comment'] = $b->optionalString('comment', 0, 200);
        $twin = $this->records->find($zone, $record->getName(), $record->getType(), $changes['value'], $changes['priority'], $changes['weight'], $changes['port']);
        $twin === null || $twin->getId() === $record->getId() || throw ProblemException::conflict('dns.record_conflict', ['name' => $record->getName(), 'type' => $record->getType()]);

        // only the flags (lock, sync) changed: not a change of the record, nothing to write
        $touched = array_filter(['value', 'ttl', 'priority', 'weight', 'port', 'proxied', 'comment'], static fn (string $k) => $b->has($k)) !== [];
        $touched && $record->change($new);
        if ($b->has('isLocked') && $b->optionalBool('isLocked') !== null) {
            $user->grants()->operator || throw new ProblemException(403, 'auth.forbidden', ['capability' => 'dns.provider.manage']); // only operators lock
            $record->lock((bool) $b->optionalBool('isLocked'));
        }
        $b->has('syncEnabled') && $b->optionalBool('syncEnabled') !== null && $record->setSyncEnabled((bool) $b->optionalBool('syncEnabled'));
        $this->em->flush();
        $touched && $this->change($zone, $record, $user);

        return $this->json($record->toArray($user->grants()->operator));
    }

    #[Op('DELETE', '/dns/zones/{zoneId}/records/{recordId}', 'deleteDnsRecord', 'dns.manage')]
    public function delete(string $zoneId, string $recordId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $record = $this->find($zoneId, $recordId);
        $zone = $this->active($record->getZone());
        $b = Body::from($request);
        $steps = [['plan.dns_record_delete', ['name' => $record->getName(), 'type' => $record->getType()]]];
        if ($record->isProtected()) {
            $steps[] = ['plan.dns_record_protected', ['reason' => $record->getManagedBy()]];
            $b->confirmed() && $this->assertEditable($record, $b->optionalBool('acknowledgeProtected') ?? false, $user);
        }
        $record->isLocked() && !$user->grants()->operator && throw ProblemException::conflict('dns.record_locked');

        return $this->planOrJob(
            $request,
            new Plan('dns.record.delete', $steps, true),
            fn () => $this->jobs->enqueue('dns.record_change', $user, $record->getName(), ['zoneId' => $zone->getId(), 'name' => $record->getName(), 'type' => $record->getType(), 'deleteRecordId' => $record->getId()], $zone, ['type' => 'dnszone', 'id' => $zone->getId()]),
        );
    }

    /** Writes the local value to the provider (`overwrite`) or takes over the provider's value (`adopt`, job `dns.record_adopt`) */
    #[Op('POST', '/dns/zones/{zoneId}/records/{recordId}/resolve', 'resolveDnsRecordDrift', 'dns.manage')]
    public function resolve(string $zoneId, string $recordId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $record = $this->find($zoneId, $recordId);
        $zone = $this->active($record->getZone());
        $action = Body::from($request)->string('action');
        in_array($action, ['adopt', 'overwrite'], true) || throw ProblemException::invalid('action', 'adopt or overwrite');
        $record->getDrift() === null && throw ProblemException::conflict('dns.no_drift');
        $record->isLocked() && !$user->grants()->operator && throw ProblemException::conflict('dns.record_locked');
        if ($action === 'adopt') {
            $record->isProtected() && throw ProblemException::conflict('dns.record_protected');
            $job = $this->jobs->enqueue('dns.record_adopt', $user, $record->getName(), ['zoneId' => $zone->getId(), 'recordId' => $record->getId(), 'name' => $record->getName(), 'type' => $record->getType()], $zone, ['type' => 'dnsrecord', 'id' => $record->getId()]);
        } else {
            $record->requeue(); // back to `pending`: the next write sends the local value
            $this->em->flush();
            $job = $this->jobs->enqueue('dns.record_change', $user, $record->getName(), ['zoneId' => $zone->getId(), 'name' => $record->getName(), 'type' => $record->getType()], $zone, ['type' => 'dnsrecord', 'id' => $record->getId()]);
        }

        return $this->accepted($job);
    }

    /** Protected records change only with `acknowledgeProtected`; the zone's own records never; locked ones only operators change */
    private function assertEditable(DnsRecord $record, bool $acknowledged, User $user): void
    {
        ($record->isSystem() || $record->isProtected() && !$acknowledged) && throw ProblemException::conflict('dns.record_protected');
        $record->isLocked() && !$user->grants()->operator && throw ProblemException::conflict('dns.record_locked');
    }

    private function change(DnsZone $zone, DnsRecord $record, User $user): void
    {
        $job = $this->jobs->enqueue('dns.record_change', $user, $record->getName(), ['zoneId' => $zone->getId(), 'name' => $record->getName(), 'type' => $record->getType()], $zone, ['type' => 'dnsrecord', 'id' => $record->getId()]);
        $record->mark($record->getState(), $job->getId());
        $this->em->flush();
    }

    private function active(DnsZone $zone): DnsZone
    {
        return $zone->getStatus() === 'active' ? $zone : throw ProblemException::conflict('dns.zone_not_ready');
    }

    private function find(string $zoneId, string $recordId): DnsRecord
    {
        $zone = $this->access->load(DnsZone::class, $zoneId);
        $record = $this->em->find(DnsRecord::class, $recordId);

        return $record !== null && $record->getZone()->getId() === $zone->getId() ? $record : throw ProblemException::notFound('dnsrecord.not_found');
    }
}
