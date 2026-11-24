<?php

declare(strict_types=1);

namespace App\SecurityOps;

use App\SecurityOps\Ips\IpsAllowlist;
use App\SecurityOps\Ips\IpsEngine;
use App\SecurityOps\Ips\IpsSettings;
use App\SecurityOps\Waf\WafMaintenance;
use Doctrine\ORM\EntityManagerInterface;

/** The part of `nexus:security:run` for WAF and intrusion prevention: retention of hits and bans, expired allowlist entries, attack spikes. */
final readonly class SecurityOpsMaintenance
{
    public function __construct(private WafMaintenance $waf, private IpsAllowlist $allowlist, private IpsEngine $engine, private IpsSettings $ips, private EntityManagerInterface $em)
    {
    }

    /** @return array<string, int> */
    public function run(): array
    {
        $limit = new \DateTimeImmutable('-'.$this->ips->int('eventRetentionDays').' days');
        $old = (int) $this->em->createQuery('DELETE FROM App\Entity\IpsDecision d WHERE d.expiresAt < :l')->setParameter('l', $limit)->execute();
        $changed = $this->allowlist->prune();
        $changed && $this->engine->push();

        return ['waf_pruned' => $this->waf->prune(), 'waf_spikes' => $this->waf->spikes(), 'ips_pruned' => $old, 'ips_allowlist_expired' => (int) $changed];
    }
}
