<?php

declare(strict_types=1);

namespace App\SecurityOps\Waf;

use App\Entity\Job;
use App\Entity\WafCustomRule;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\SecurityOps\SecAudit;
use Doctrine\ORM\EntityManagerInterface;

/**
 * `waf.apply`: writes the complete configuration to the edge. With `ruleId` and `change` (activate, deactivate, delete) the change of an own rule is
 * made first and only kept when the edge accepted it; otherwise the previous state stays (also in the edge: nexusd keeps the old configuration).
 */
final readonly class WafJobs implements JobAction
{
    public function __construct(private EntityManagerInterface $em, private WafConfig $config, private SecAudit $audit)
    {
    }

    public static function types(): array
    {
        return ['waf.apply'];
    }

    public function run(Job $job): ?array
    {
        $payload = $job->getPayload();
        $change = $payload['change'] ?? null;
        if ($change === null) {
            return $this->result($this->config->apply('waf-'.$job->getId()));
        }
        $rule = $this->em->find(WafCustomRule::class, (string) ($payload['ruleId'] ?? '')) ?? throw new JobFailure('waf_rule.not_found');
        $active = array_values(array_filter($this->em->getRepository(WafCustomRule::class)->findBy(['status' => 'active']), static fn (WafCustomRule $r) => $r->id !== $rule->id));
        $hash = CustomRules::hash($rule->secLang);
        $version = $rule->version;
        switch ($change) {
            case 'activate':
                $rule->activeSecLang = $rule->secLang;
                $rule->activeVersion = $rule->version;
                $rule->draftVersion = null;
                $rule->status = 'active';
                $active[] = $rule;
                break;
            case 'deactivate':
                $rule->activeSecLang = null;
                $rule->activeVersion = null;
                $rule->status = 'inactive';
                break;
            case 'delete':
                break;
            default:
                throw new JobFailure('validation.failed');
        }
        try {
            $result = $this->config->apply('waf-'.$job->getId(), $active);
        } catch (\Throwable $e) {
            $this->em->refresh($rule);
            throw $e;
        }
        $change === 'delete' ? $this->em->remove($rule) : $rule->updatedAt = new \DateTimeImmutable();
        $this->em->flush();
        $this->audit->log($job->getActor(), 'waf.rule.'.['activate' => 'activated', 'deactivate' => 'deactivated', 'delete' => 'deleted'][$change], (string) $payload['ruleId'], ['hash' => $hash, 'version' => $version]);

        return $this->result($result);
    }

    public function failed(Job $job): void
    {
    }

    /** @param array<string, mixed> $result @return array<string, mixed> */
    private function result(array $result): array
    {
        $this->config->deactivateBroken($result);

        return ['applied' => (bool) ($result['applied'] ?? true), 'sites' => $result['sites'] ?? 0, 'hash' => $result['hash'] ?? null];
    }
}
