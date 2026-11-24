<?php

declare(strict_types=1);

namespace App\SecurityOps\Waf;

use App\Entity\Domain;
use App\Entity\WafCustomRule;
use App\Entity\WafExclusion;
use App\Event\Events;
use App\Hosting\Platform;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The complete WAF configuration of the node as `waf.config.set` takes it (typed fields, never free SecLang for customers): every routed website with its
 * effective mode and paranoia and its active exceptions, the active own rules, thresholds and limits. nexusd replaces the whole state;
 * if checking or loading fails the previous configuration stays active.
 */
final class WafConfig
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly WafSettings $settings,
        private readonly WafSites $sites,
        private readonly Platform $platform,
        private readonly Events $events,
    ) {
    }

    /**
     * @param list<WafCustomRule>|null $rules rules to send as active (default: all that are active); lets a caller check a state before it is stored
     *
     * @return array<string, mixed> arguments of `waf.config.set`
     */
    public function args(?array $rules = null, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $exclusions = [];
        foreach ($this->em->getRepository(WafExclusion::class)->findAll() as $exclusion) {
            $exclusion->status($now) === 'active' && $exclusions[$exclusion->domainId][] = $exclusion;
        }
        $globally = array_map(static fn (int $id) => ['ruleId' => $id, 'target' => new \stdClass(), 'expiresAt' => $now->modify('+1 year')->format('Y-m-d\TH:i:s\Z')], $this->settings->disabledRuleIds());
        $hosts = [];
        $sites = [];
        /** @var Domain $domain */
        foreach ($this->em->createQuery('SELECT d FROM '.Domain::class.' d WHERE d.verificationStatus = :v AND d.service IS NOT NULL ORDER BY d.hostname')->setParameter('v', 'verified')->getResult() as $domain) {
            $effective = $this->sites->effective($domain);
            $hosts[$domain->getId()] = $domain->getHostname();
            $sites[] = [
                'host' => $domain->getHostname(), 'mode' => $effective['mode'], 'paranoia' => $effective['paranoia'],
                'exclusions' => [...$globally, ...array_map(self::exclusion(...), $exclusions[$domain->getId()] ?? [])],
            ];
        }

        return [
            'sites' => $sites,
            'crsVersion' => $this->settings->resolveCrs((string) $this->settings->section()->raw('crsVersion')),
            'anomalyThreshold' => ['inbound' => $this->settings->int('anomalyThreshold.inbound'), 'outbound' => $this->settings->int('anomalyThreshold.outbound')],
            'bodyLimits' => ['requestKb' => $this->settings->int('requestBodyLimitKb'), 'uploadMb' => $this->settings->int('uploadBodyLimitMb')],
            'customRules' => $this->customRules($rules ?? $this->em->getRepository(WafCustomRule::class)->findBy(['status' => 'active']), $hosts, $now),
            'validateOnly' => false,
            'dryRun' => null,
        ];
    }

    /**
     * Writes the configuration; the previous one stays when nexusd refuses (`waf.apply_failed`).
     *
     * @return array<string, mixed> result of nexusd
     *
     * @throws \App\Nexusd\NexusdException
     */
    public function apply(string $requestId, ?array $rules = null): array
    {
        $args = $this->args($rules);
        $result = $this->platform->call(null, 'waf.config.set', $args, mb_substr($requestId, 0, 64));
        $this->settings->remember($result);

        return $result + ['sites' => count($args['sites'])];
    }

    /**
     * Checks a rule text in Coraza without changing anything.
     *
     * @return array<string, mixed> result of nexusd (`errors`, `warnings`, `hash`, `coreVersion`)
     *
     * @throws \App\Nexusd\NexusdException
     */
    public function check(string $secLang, string $mode): array
    {
        $args = ['sites' => [], 'customRules' => [['id' => 'check', 'mode' => $mode, 'secLang' => $secLang, 'scope' => ['host' => null]]], 'validateOnly' => true, 'dryRun' => null]
            + $this->args([]);

        return $this->platform->call(null, 'waf.config.set', $args);
    }

    /**
     * @param list<array<string, mixed>> $samples
     *
     * @return array<string, mixed>
     *
     * @throws \App\Nexusd\NexusdException
     */
    public function dryRun(string $secLang, array $samples, int $paranoia, bool $includeCrs): array
    {
        $args = ['sites' => [], 'customRules' => [], 'validateOnly' => true, 'dryRun' => ['secLang' => $secLang, 'paranoia' => $paranoia, 'includeCrs' => $includeCrs, 'samples' => $samples]]
            + $this->args([]);

        return $this->platform->call(null, 'waf.config.set', $args);
    }

    /** Own rules of the operator that nexusd could not load any more (e.g. after a CRS update): switched off and announced */
    public function deactivateBroken(array $result): int
    {
        $broken = [];
        foreach ((array) ($result['errors'] ?? []) as $error) {
            is_array($error) && isset($error['ruleId']) && $broken[(string) $error['ruleId']] = (string) ($error['code'] ?? 'syntax');
        }
        $count = 0;
        /** @var WafCustomRule $rule */
        foreach ($this->em->getRepository(WafCustomRule::class)->findBy(['status' => 'active']) as $rule) {
            foreach ($broken as $id => $code) {
                if ($id === $rule->id || str_starts_with($id, $rule->id.':')) {
                    $rule->status = 'inactive';
                    $rule->activeVersion = null;
                    $this->em->flush();
                    $this->events->publish('waf.rules_invalid', ['rule' => $rule->name, 'reason' => $code], [], 'waf.rules_invalid.'.$rule->id.'.'.$rule->version);
                    ++$count;
                    break;
                }
            }
        }

        return $count;
    }

    /** @return array<string, mixed> */
    private static function exclusion(WafExclusion $x): array
    {
        $target = array_filter(['pathPrefix' => $x->pathPrefix, 'variable' => $x->variable, 'name' => $x->name], static fn (?string $v) => $v !== null);

        return array_filter([
            'ruleId' => $x->ruleId,
            'ruleIdRange' => $x->rangeFrom !== null ? ['from' => $x->rangeFrom, 'to' => $x->rangeTo] : null,
            'ruleTag' => $x->ruleTag,
        ], static fn (mixed $v) => $v !== null) + ['target' => $target === [] ? new \stdClass() : $target, 'expiresAt' => $x->expiresAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')];
    }

    /**
     * @param list<WafCustomRule>   $rules
     * @param array<string, string> $hosts domain id => hostname
     *
     * @return list<array<string, mixed>>
     */
    private function customRules(array $rules, array $hosts, \DateTimeImmutable $now): array
    {
        $out = [];
        foreach ($rules as $rule) {
            if ($rule->activeSecLang === null || $rule->expiresAt !== null && $rule->expiresAt <= $now) {
                continue;
            }
            if ($rule->scopeType === 'server') {
                $out[] = ['id' => $rule->id, 'mode' => $rule->mode, 'secLang' => $rule->activeSecLang, 'scope' => ['host' => null]];
                continue;
            }
            foreach ($rule->domainIds as $i => $domainId) {
                isset($hosts[$domainId]) && $out[] = ['id' => $rule->id.':'.$i, 'mode' => $rule->mode, 'secLang' => $rule->activeSecLang, 'scope' => ['host' => $hosts[$domainId]]];
            }
        }

        return $out;
    }

    /** Number of websites an own rule reaches (all routed websites for server scope) */
    public function reach(WafCustomRule $rule): int
    {
        if ($rule->scopeType === 'domain') {
            return count($rule->domainIds);
        }

        return (int) $this->em->createQuery('SELECT COUNT(d.id) FROM '.Domain::class.' d WHERE d.verificationStatus = :v AND d.service IS NOT NULL')->setParameter('v', 'verified')->getSingleScalarResult();
    }
}
