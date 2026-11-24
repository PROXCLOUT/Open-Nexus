<?php

declare(strict_types=1);

namespace App\SecurityOps\Waf;

use App\Api\Body;
use App\Api\ProblemException;
use App\Entity\Domain;
use App\Entity\WafEvent;
use App\Entity\WafExclusion;
use App\Entity\WafSite;
use Doctrine\ORM\EntityManagerInterface;

/** The WAF of one website: own choice, server floor (ceiling principle: the stricter one is effective), the card „Geschützt“. */
final readonly class WafSites
{
    private const MODE_RANK = ['off' => 0, 'detect' => 1, 'block' => 2];

    public function __construct(private EntityManagerInterface $em, private WafSettings $settings)
    {
    }

    /** The own choice, or the server defaults when none was made yet */
    public function own(Domain $domain): WafSite
    {
        return $this->em->find(WafSite::class, $domain->getId())
            ?? new WafSite($domain->getId(), (string) $this->settings->section()->raw('defaultMode'), $this->settings->int('defaultParanoia'));
    }

    /**
     * Stricter choice of server floor and website: paranoia at least `minParanoia`; `off` becomes `detect` when `allowSiteOff` is false.
     *
     * @return array{mode: string, paranoia: int, crsVersion: string, inheritedFrom: string}
     */
    public function effective(Domain $domain): array
    {
        $own = $this->own($domain);
        $explicit = $this->em->find(WafSite::class, $domain->getId()) !== null;
        $mode = $own->mode;
        $mode === 'off' && !$this->settings->bool('allowSiteOff') && $mode = 'detect';
        $paranoia = max($own->paranoia, $this->settings->int('minParanoia'));
        $choice = $own->crsVersion === 'default' ? (string) $this->settings->section()->raw('crsVersion') : $own->crsVersion;

        return [
            'mode' => $mode,
            'paranoia' => $paranoia,
            'crsVersion' => $this->settings->resolveCrs($choice),
            'inheritedFrom' => !$explicit || $mode !== $own->mode || $paranoia !== $own->paranoia ? 'server' : 'site',
        ];
    }

    /** @return array<string, mixed> `SiteWaf` */
    public function view(Domain $domain, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $own = $this->own($domain);
        $effective = $this->effective($domain);
        $since = $now->getTimestamp() - 86400;
        $count = fn (string $action): int => (int) $this->em->createQuery('SELECT COUNT(e.id) FROM '.WafEvent::class.' e WHERE e.domainId = :d AND e.ts >= :t AND e.action = :a')
            ->setParameters(['d' => $domain->getId(), 't' => $since, 'a' => $action])->getSingleScalarResult();
        $blocked = $count('blocked');
        $state = ['block' => 'protected', 'detect' => 'detect_only', 'off' => 'off'][$effective['mode']];
        $exclusions = (int) $this->em->createQuery('SELECT COUNT(x.id) FROM '.WafExclusion::class.' x WHERE x.domainId = :d AND x.enabled = true AND x.expiresAt > :n')
            ->setParameters(['d' => $domain->getId(), 'n' => $now])->getSingleScalarResult();

        return [
            'domainId' => $domain->getId(),
            'mode' => $own->mode,
            'paranoia' => $own->paranoia,
            'crsVersion' => $own->crsVersion,
            'availableCrsVersions' => WafSettings::AVAILABLE_CRS,
            'exclusionCount' => $exclusions,
            'effective' => $effective,
            'card' => ['state' => $state, 'blocked' => $blocked, 'detected' => $count('detected'), 'windowHours' => 24, 'simpleKey' => 'waf.card.'.$state],
            'updatedAt' => $this->em->find(WafSite::class, $domain->getId())?->updatedAt?->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    /**
     * Applies a partial change after the ceiling check.
     *
     * @return array{WafSite, array<string, mixed>, array<string, mixed>} the site, effective values before and after
     *
     * @throws ProblemException 422 waf.off_not_allowed, waf.below_floor
     */
    public function update(Domain $domain, Body $body, ?\DateTimeImmutable $now = null): array
    {
        $before = $this->effective($domain);
        $own = $this->own($domain);
        $mode = $body->optionalString('mode', 1, 10) ?? $own->mode;
        isset(self::MODE_RANK[$mode]) || throw ProblemException::invalid('mode', 'one of: off, detect, block');
        $paranoia = $body->optionalInt('paranoia', 1, 4) ?? $own->paranoia;
        $crs = $body->optionalString('crsVersion', 1, 20) ?? $own->crsVersion;
        $crs === 'default' || in_array($crs, WafSettings::AVAILABLE_CRS, true) || throw ProblemException::invalid('crsVersion', 'default or one of: '.implode(', ', WafSettings::AVAILABLE_CRS));
        $body->has('mode') && $mode === 'off' && !$this->settings->bool('allowSiteOff') && throw new ProblemException(422, 'waf.off_not_allowed');
        $floor = $this->settings->int('minParanoia');
        $body->has('paranoia') && $paranoia < $floor && throw new ProblemException(422, 'waf.below_floor', ['minParanoia' => $floor]);

        $site = $this->em->find(WafSite::class, $domain->getId());
        if ($site === null) {
            $this->em->persist($site = new WafSite($domain->getId(), $mode, $paranoia, $crs));
        }
        $site->mode = $mode;
        $site->paranoia = $paranoia;
        $site->crsVersion = $crs;
        $site->updatedAt = $now ?? new \DateTimeImmutable();
        $this->em->flush();

        return [$site, $before, $this->effective($domain)];
    }
}
