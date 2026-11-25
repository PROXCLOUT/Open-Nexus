<?php

declare(strict_types=1);

namespace App\Situation;

use App\Api\ProblemException;
use App\Entity\IpsDecision;
use App\Entity\LoginEvent;
use App\Entity\WafEvent;
use App\SecurityOps\Cidr;
use App\SecurityOps\Ips\IpsAllowlist;
use App\SecurityOps\Ips\IpsDecisions;
use App\SecurityOps\Waf\WafEvents;
use App\System\Settings\SettingsEngine;
use Doctrine\ORM\EntityManagerInterface;

/** Everything the platform knows about one address (operators only): GeoIP origin, WAF hits, bans, sign-in failures, a rough classification and the actions that are possible. */
final readonly class IpDetails
{
    private const LIMIT = 100;

    public function __construct(
        private EntityManagerInterface $em,
        private GeoIp $geoip,
        private WafEvents $wafEvents,
        private IpsDecisions $decisions,
        private IpsAllowlist $allowlist,
        private SettingsEngine $settings,
    ) {
    }

    /** @return array<string, mixed> `SecurityIpDetail` */
    public function of(string $ip, Period $period): array
    {
        $normal = Cidr::normalize($ip);
        $normal !== null && filter_var($normal, FILTER_VALIDATE_IP) !== false || throw ProblemException::invalid('ip', 'IPv4 or IPv6 address');
        $retentionDays = max(1, (int) $this->settings->value('security', 'eventRetention.ipLevelDays'));
        $from = max($period->from, $period->to - $retentionDays * 86400); // IP-level data is only kept this long

        /** @var list<WafEvent> $hits */
        $hits = $this->em->createQueryBuilder()->select('e')->from(WafEvent::class, 'e')->where('e.ip = :ip AND e.ts >= :from AND e.ts <= :to')
            ->setParameter('ip', $normal)->setParameter('from', $from)->setParameter('to', $period->to)->orderBy('e.ts', 'DESC')->setMaxResults(self::LIMIT)->getQuery()->getResult();
        $failures = (int) $this->em->createQueryBuilder()->select('COUNT(l.id)')->from(LoginEvent::class, 'l')->where("l.ip = :ip AND l.result <> 'success' AND l.at >= :from AND l.at <= :to")
            ->setParameter('ip', $normal)->setParameter('from', new \DateTimeImmutable('@'.$from))->setParameter('to', new \DateTimeImmutable('@'.$period->to))->getQuery()->getSingleScalarResult();
        /** @var list<IpsDecision> $candidates */
        $candidates = $this->em->createQueryBuilder()->select('d')->from(IpsDecision::class, 'd')->where('d.createdAt >= :from OR d.active = true')
            ->setParameter('from', new \DateTimeImmutable('@'.$from))->orderBy('d.createdAt', 'DESC')->setMaxResults(500)->getQuery()->getResult();
        $bans = array_values(array_filter($candidates, static fn (IpsDecision $d) => Cidr::contains($d->target, $normal)));
        $banned = array_filter($bans, static fn (IpsDecision $d) => $d->isActive()) !== [];
        $allowlisted = $this->allowlist->covers($normal);

        $times = [...array_map(static fn (WafEvent $e) => $e->ts, $hits), ...array_map(static fn (IpsDecision $d) => $d->createdAt->getTimestamp(), $bans)];
        $geo = $this->geoip->lookup($normal);
        $scanner = array_filter($hits, static fn (WafEvent $e) => $e->category === 'scanner') !== [];
        $classification = match (true) {
            $failures >= 5 => 'brute_force',
            $scanner => 'scanner',
            $hits !== [] || $bans !== [] || $failures > 0 => 'unknown',
            default => null,
        };

        return [
            'ip' => $normal,
            'country' => $geo['country'],
            'asn' => $geo['asn'],
            'asnName' => $geo['asnName'],
            'firstSeenAt' => $times === [] ? null : gmdate('Y-m-d\TH:i:s\Z', min($times)),
            'lastSeenAt' => $times === [] ? null : gmdate('Y-m-d\TH:i:s\Z', max($times)),
            'wafHits' => array_map(fn (WafEvent $e) => $this->wafEvents->view($e, true), $hits),
            'bans' => array_map(fn (IpsDecision $d) => $this->decisions->view($d), $bans),
            'loginFailures' => $failures,
            'classification' => $classification,
            'allowlisted' => $allowlisted,
            'actions' => [
                ['id' => 'ban', 'operationId' => 'createIpsDecision', 'available' => !$banned && !$allowlisted, 'reasonKey' => $allowlisted ? 'ips.target_protected' : ($banned ? 'ips.already_banned' : null)],
                ['id' => 'unban', 'operationId' => 'deleteIpsDecision', 'available' => $banned, 'reasonKey' => $banned ? null : 'ips.not_banned'],
                ['id' => 'allowlist', 'operationId' => 'createIpsAllowlistEntry', 'available' => !$allowlisted, 'reasonKey' => $allowlisted ? 'ips.already_allowlisted' : null],
            ],
        ];
    }
}
