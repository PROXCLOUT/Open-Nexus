<?php

declare(strict_types=1);

namespace App\Situation;

use App\Entity\Domain;
use App\Entity\IpsDecision;
use App\Entity\LoginEvent;
use App\Entity\MalwareFinding;
use App\Entity\MalwareScan;
use App\Entity\Node;
use App\Entity\User;
use App\Entity\VulnerabilityFinding;
use App\Entity\WafEvent;
use App\Monitoring\Visible;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Reads the real security events (WAF hits, intrusion prevention bans, sign-in failures, malware findings, scanner hits) of a period, restricted to what the
 * person may see (customers: only events on their own sites and services; the platform-wide sources are operator-only), and resolves country and AS from the
 * local GeoIP data. Bounded: at most `LIMIT` rows per source (the newest), at most `LOOKUPS` distinct addresses are looked up.
 */
final class Signals
{
    public const LIMIT = 20000;
    private const LOOKUPS = 3000;

    /** @var array<string, array{label: string}> */
    private array $nodes = [];

    public function __construct(private readonly EntityManagerInterface $em, private readonly Visible $visible, private readonly GeoIp $geoip)
    {
    }

    /**
     * @param list<string> $kinds     subset of `Signal::KINDS`
     * @param bool         $withGeo   resolve country and AS (the live stream only needs them for the summary of the origin)
     *
     * @return list<Signal> newest first
     */
    public function collect(User $user, int $from, int $to, array $kinds = Signal::KINDS, ?string $nodeId = null, ?string $customerId = null, bool $withGeo = true): array
    {
        $operator = $user->grants()->operator;
        $customerId === null || $operator || $customerId = null;
        $out = [];
        if (array_intersect(['waf', 'scan'], $kinds) !== []) {
            array_push($out, ...$this->waf($user, $from, $to, $kinds, $customerId));
        }
        if ($operator && $customerId === null && in_array('ips', $kinds, true)) {
            array_push($out, ...$this->ips($from, $to));
        }
        if ($operator && $customerId === null && in_array('login', $kinds, true)) {
            array_push($out, ...$this->logins($from, $to));
        }
        if (in_array('malware', $kinds, true)) {
            array_push($out, ...$this->malware($user, $from, $to, $customerId));
        }
        $nodeId === null || $out = array_values(array_filter($out, static fn (Signal $s) => $s->nodeId === $nodeId));
        usort($out, static fn (Signal $a, Signal $b) => strcmp($b->id, $a->id));
        $withGeo && $out = $this->resolve($out);

        return $out;
    }

    /**
     * Open critical vulnerabilities and the services that carry them (the CVE layer of the map).
     *
     * @return array{critical: int, byService: array<string, array{critical: int, high: int, label: string}>}
     */
    public function cves(User $user, ?string $customerId = null): array
    {
        $qb = $this->visible->restrict($this->em->createQueryBuilder()->select('f.severity AS severity', 'f.resourceType AS type', 'f.resourceId AS id', 'f.resourceName AS name')->from(VulnerabilityFinding::class, 'f'), 'f', $user)
            ->andWhere("f.status = 'open'")->andWhere("f.severity IN ('critical','high')");
        $customerId !== null && $user->grants()->operator && $qb->andWhere('f.customerId = :cid')->setParameter('cid', $customerId);
        $critical = 0;
        $by = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $row['severity'] === 'critical' && ++$critical;
            if ($row['type'] === 'service') {
                $by[$row['id']] ??= ['critical' => 0, 'high' => 0, 'label' => (string) ($row['name'] ?? $row['id'])];
                ++$by[$row['id']][$row['severity']];
            }
        }

        return ['critical' => $critical, 'byService' => $by];
    }

    /** @return list<Signal> */
    private function waf(User $user, int $from, int $to, array $kinds, ?string $customerId): array
    {
        $qb = $this->visible->restrict($this->em->createQueryBuilder()->select('e')->from(WafEvent::class, 'e'), 'e', $user)
            ->andWhere('e.ts >= :from AND e.ts <= :to')->setParameter('from', $from)->setParameter('to', $to)
            ->andWhere("e.action IN ('blocked','detected')")->orderBy('e.ts', 'DESC')->setMaxResults(self::LIMIT);
        $customerId === null || $qb->andWhere('e.customerId = :cid')->setParameter('cid', $customerId);
        /** @var list<WafEvent> $events */
        $events = $qb->getQuery()->getResult();
        $domains = $this->domains(array_values(array_unique(array_map(static fn (WafEvent $e) => $e->domainId, $events))));
        $out = [];
        foreach ($events as $e) {
            $kind = $e->category === 'scanner' ? 'scan' : 'waf';
            if (!in_array($kind, $kinds, true)) {
                continue;
            }
            $d = $domains[$e->domainId] ?? null;
            $out[] = new Signal(
                sprintf('%010d-%s', $e->ts, $e->id), $e->ts, $kind, $e->action, in_array($e->severity, ['critical', 'error'], true) ? 'critical' : ($e->action === 'blocked' ? 'warning' : 'info'),
                $e->ip, $e->country, null, null, 'domain', $e->domainId, $d['host'] ?? $e->domainId, $d['nodeId'] ?? null, (string) $e->ruleId, $e->messageKey, '/domains/'.$e->domainId,
            );
        }

        return $out;
    }

    /** @return list<Signal> */
    private function ips(int $from, int $to): array
    {
        $out = [];
        /** @var list<IpsDecision> $rows */
        $rows = $this->em->createQueryBuilder()->select('d')->from(IpsDecision::class, 'd')
            ->where('d.createdAt >= :from AND d.createdAt <= :to')->setParameter('from', (new \DateTimeImmutable('@'.$from)))->setParameter('to', new \DateTimeImmutable('@'.$to))
            ->orderBy('d.createdAt', 'DESC')->setMaxResults(self::LIMIT)->getQuery()->getResult();
        foreach ($rows as $d) {
            $ts = $d->createdAt->getTimestamp();
            $ip = explode('/', $d->target)[0];
            $out[] = new Signal(
                sprintf('%010d-%s', $ts, $d->id), $ts, 'ips', 'ban', 'warning', $ip, $d->country, $d->asn, null,
                $d->nodeId === null ? null : 'node', $d->nodeId, $d->nodeId === null ? null : $this->nodeLabel($d->nodeId), $d->nodeId, $d->scenario, 'ips.scenario.'.($d->scenario ?? 'manual'), '/system/security/ips',
            );
        }

        return $out;
    }

    /** @return list<Signal> */
    private function logins(int $from, int $to): array
    {
        $rows = $this->em->createQueryBuilder()->select('l.id', 'l.at', 'l.ip', 'l.result')->from(LoginEvent::class, 'l')
            ->where("l.result <> 'success'")->andWhere('l.at >= :from AND l.at <= :to')
            ->setParameter('from', new \DateTimeImmutable('@'.$from))->setParameter('to', new \DateTimeImmutable('@'.$to))
            ->orderBy('l.at', 'DESC')->setMaxResults(self::LIMIT)->getQuery()->getArrayResult();
        $out = [];
        foreach ($rows as $r) {
            $ts = $r['at']->getTimestamp();
            $out[] = new Signal(sprintf('%010d-%s', $ts, $r['id']), $ts, 'login', 'fail', $r['result'] === 'blocked' ? 'warning' : 'info', $r['ip'], null, null, null, null, null, null, null, null, 'login.'.$r['result'], '/system/audit');
        }

        return $out;
    }

    /** @return list<Signal> */
    private function malware(User $user, int $from, int $to, ?string $customerId): array
    {
        $qb = $this->visible->restrict($this->em->createQueryBuilder()->select('f.id AS id', 'f.severity AS severity', 'f.signature AS signature', 's.createdAt AS at', 's.nodeId AS nodeId', 's.scopeType AS scopeType', 's.scopeId AS scopeId', 's.scopeName AS scopeName')
            ->from(MalwareFinding::class, 'f')->join(MalwareScan::class, 's', 'WITH', 's.id = f.scanId'), 's', $user)
            ->andWhere('f.allowlisted = false')->andWhere('s.createdAt >= :from AND s.createdAt <= :to')
            ->setParameter('from', new \DateTimeImmutable('@'.$from))->setParameter('to', new \DateTimeImmutable('@'.$to))->orderBy('s.createdAt', 'DESC')->setMaxResults(self::LIMIT);
        $customerId === null || $qb->andWhere('s.customerId = :cid')->setParameter('cid', $customerId);
        $out = [];
        foreach ($qb->getQuery()->getArrayResult() as $r) {
            $ts = $r['at']->getTimestamp();
            $service = $r['scopeType'] === 'service';
            $out[] = new Signal(
                sprintf('%010d-%s', $ts, $r['id']), $ts, 'malware', 'found', in_array($r['severity'], ['critical', 'high'], true) ? 'critical' : 'warning', null, null, null, null,
                $service ? 'service' : 'node', $service ? $r['scopeId'] : $r['nodeId'], $service ? (string) ($r['scopeName'] ?? $r['scopeId']) : $this->nodeLabel($r['nodeId']), $r['nodeId'], null, 'malware.found', '/security',
            );
        }

        return $out;
    }

    /**
     * @param list<Signal> $signals
     *
     * @return list<Signal> with country and AS where the local data knows the address
     */
    private function resolve(array $signals): array
    {
        $seen = 0;
        $known = [];
        $out = [];
        foreach ($signals as $s) {
            if ($s->ip === null) {
                $out[] = $s;
                continue;
            }
            if (!isset($known[$s->ip])) {
                if ($seen >= self::LOOKUPS) {
                    $out[] = $s;
                    continue;
                }
                ++$seen;
                $known[$s->ip] = $this->geoip->lookup($s->ip);
            }
            $g = $known[$s->ip];
            $out[] = new Signal($s->id, $s->ts, $s->kind, $s->action, $s->severity, $s->ip, $s->country ?? $g['country'], $s->asn ?? $g['asn'], $s->asnName ?? $g['asnName'], $s->targetType, $s->targetId, $s->targetLabel, $s->nodeId, $s->ruleId, $s->messageKey, $s->link);
        }

        return $out;
    }

    /** @param list<string> $ids @return array<string, array{host: string, nodeId: string|null}> */
    private function domains(array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = $this->em->createQuery('SELECT d.id AS id, d.hostname AS host, n.id AS nodeId FROM '.Domain::class.' d JOIN d.environment e JOIN e.project p JOIN p.node n WHERE d.id IN (:ids)')->setParameter('ids', $chunk)->getArrayResult();
            foreach ($rows as $r) {
                $out[$r['id']] = ['host' => $r['host'], 'nodeId' => $r['nodeId']];
            }
        }

        return $out;
    }

    private function nodeLabel(string $id): string
    {
        return ($this->nodes[$id] ??= ['label' => $this->em->find(Node::class, $id)?->getName() ?? $id])['label'];
    }
}
