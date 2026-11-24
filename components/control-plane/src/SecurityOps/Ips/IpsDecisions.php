<?php

declare(strict_types=1);

namespace App\SecurityOps\Ips;

use App\Api\Body;
use App\Api\Filters;
use App\Api\Page;
use App\Api\ProblemException;
use App\Entity\IpsDecision;
use App\Entity\Node;
use App\Entity\User;
use App\Entity\Wire;
use App\Hosting\Platform;
use App\Nexusd\NexusdException;
use App\SecurityOps\Cidr;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;

/** Bans: list, manual ban (never of an own, allowlisted or operator address), lifting. nexusd does the blocking (`ips.ban`, `ips.unban`) on every node. */
final readonly class IpsDecisions
{
    public function __construct(private EntityManagerInterface $em, private IpsSettings $ips, private IpsAllowlist $allowlist, private Platform $platform)
    {
    }

    /** @return array{items: list<mixed>, total: int, page: int, perPage: int} */
    public function list(Request $request): array
    {
        $qb = $this->em->createQueryBuilder()->select('d')->from(IpsDecision::class, 'd');
        Filters::apply($qb, $request, ['nodeId' => 'd.nodeId', 'origin' => 'd.origin']);
        if (is_string($ip = $request->query->get('ip')) && $ip !== '') {
            $qb->andWhere('d.target = :ip')->setParameter('ip', Cidr::normalize($ip) ?? $ip);
        }
        $active = $request->query->get('active', 'true');
        $qb->andWhere(in_array($active, ['true', '1'], true) ? 'd.active = true AND d.expiresAt > :now' : 'd.active = false OR d.expiresAt <= :now')->setParameter('now', new \DateTimeImmutable());

        return Page::from($request)->query($qb, 'd', ['d.target', 'd.scenario', 'd.reason'], ['createdAt' => 'd.createdAt', 'expiresAt' => 'd.expiresAt'], '-createdAt', fn (IpsDecision $d) => $this->view($d));
    }

    /** @return array<string, mixed> `IpsDecision` */
    public function view(IpsDecision $d): array
    {
        return [
            'id' => $d->id, 'target' => $d->target, 'origin' => $d->origin, 'scenario' => $d->scenario, 'reason' => $d->reason, 'nodeId' => $d->nodeId,
            'country' => $d->country, 'asn' => $d->asn, 'createdAt' => Wire::iso($d->createdAt), 'expiresAt' => Wire::iso($d->expiresAt), 'active' => $d->isActive(), 'createdBy' => $d->createdBy,
        ];
    }

    public function find(string $id): IpsDecision
    {
        return $this->em->find(IpsDecision::class, $id) ?? throw ProblemException::notFound('ips_decision.not_found');
    }

    /**
     * @throws ProblemException 422 ips.target_protected, validation.failed
     */
    public function create(Body $body, User $user, ?string $callerIp): IpsDecision
    {
        $target = Cidr::normalize($body->string('target', 2, 64)) ?? throw ProblemException::invalid('target', 'IPv4/IPv6 address or CIDR range');
        $limit = Cidr::isV6($target) ? 48 : 16;
        (Cidr::prefix($target) ?? 0) >= $limit || throw ProblemException::invalid('target', "range not wider than /{$limit}");
        $max = $this->ips->int('maxManualBanDays');
        $seconds = $body->int('durationSeconds', 60, $max * 86400);
        $reason = $body->string('reason', 5, 200);
        ($callerIp !== null && Cidr::overlaps($target, $callerIp)) || $this->allowlist->covers($target) ? throw new ProblemException(422, 'ips.target_protected') : null;
        $nodes = $this->nodes($body->optionalList('nodeIds', 1, 100));
        $expires = new \DateTimeImmutable("+{$seconds} seconds");
        $ids = [];
        foreach ($nodes as $node) {
            try {
                $result = $this->platform->call($node, 'ips.ban', ['target' => $target, 'durationSeconds' => $seconds, 'reason' => self::reason($reason)], 'ipsban-'.substr(sha1($target.$user->getId().microtime()), 0, 30));
            } catch (NexusdException $e) {
                $e->errorCode === 'ips.target_protected' && throw new ProblemException(422, 'ips.target_protected');
                $node->isLocal() && throw $e;
                continue;
            }
            $ids[$node->getId()] = (string) ($result['decisionId'] ?? '');
        }
        $decision = new IpsDecision($target, 'manual', null, $reason, count($nodes) === 1 ? $nodes[0]->getId() : null, $expires, null, null, $user->getEmail(), true, $ids);
        $this->em->persist($decision);
        $this->em->flush();

        return $decision;
    }

    /** Lifts the ban on all nodes; unreachable workers catch up through the expiry of the ban. */
    public function revoke(IpsDecision $decision): void
    {
        foreach ($decision->nodeDecisions as $nodeId => $nodeDecision) {
            $node = $this->em->find(Node::class, $nodeId);
            try {
                $node !== null && $nodeDecision !== '' && $this->platform->call($node, 'ips.unban', ['decisionId' => $nodeDecision], 'ipsunban-'.substr(sha1($decision->id.$nodeId), 0, 30));
            } catch (NexusdException $e) {
                $node?->isLocal() && throw $e;
            }
        }
        $decision->active = false;
        $this->em->flush();
    }

    /** Lifts every active ban inside a newly trusted address or range. @return int lifted bans */
    public function liftWithin(string $cidr): int
    {
        $count = 0;
        /** @var IpsDecision $d */
        foreach ($this->em->getRepository(IpsDecision::class)->findBy(['active' => true]) as $d) {
            if ($d->isActive() && Cidr::overlaps($cidr, $d->target)) {
                $this->revoke($d);
                ++$count;
            }
        }

        return $count;
    }

    /** nexusd takes `^[A-Za-z0-9 ._,:-]{1,200}$` */
    private static function reason(string $reason): string
    {
        return mb_substr(preg_replace('/[^A-Za-z0-9 ._,:-]/u', '.', $reason) ?? '', 0, 200);
    }

    /**
     * @param list<mixed>|null $ids
     *
     * @return list<Node>
     */
    private function nodes(?array $ids): array
    {
        $all = $this->em->getRepository(Node::class)->findAll();
        if ($ids === null) {
            return $all;
        }
        $nodes = array_values(array_filter($all, static fn (Node $n) => in_array($n->getId(), $ids, true)));
        count($nodes) === count(array_unique($ids)) || throw ProblemException::invalid('nodeIds', 'unknown node');

        return $nodes;
    }
}
