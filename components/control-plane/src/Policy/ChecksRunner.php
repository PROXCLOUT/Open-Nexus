<?php

declare(strict_types=1);

namespace App\Policy;

use App\Entity\Project;
use App\Entity\RuleCheck;
use App\Entity\Subscription;
use App\Entity\Wire;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Runs the detective rules and stores the result per rule and scope with evidence and time (`RuleCheck`). The overview is green only from a result that
 * is fresh. A failing check keeps a finding (modes `warn` and stricter), a passing one closes it; mode `quarantine` freezes the project when the rule says so.
 */
final class ChecksRunner
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Rules $rules,
        private readonly RuleChecks $checks,
        private readonly Findings $findings,
        private readonly Quarantines $quarantines,
    ) {
    }

    /** Evaluates every detective rule in every scope (or only the given rules) @return int results stored */
    public function runAll(?array $only = null): int
    {
        $this->checks->forget();
        $count = 0;
        foreach (Rules::detective('server') as $id) {
            $only !== null && !in_array($id, $only, true) || $count += (int) $this->evaluate($id, 'server', '', null, null);
        }
        foreach ($this->em->getRepository(Subscription::class)->findAll() as $subscription) {
            if (in_array($subscription->getStatus(), ['deleting', 'provisioning'], true)) {
                continue;
            }
            foreach (Rules::detective('subscription') as $id) {
                $only !== null && !in_array($id, $only, true) || $count += (int) $this->evaluate($id, 'subscription', $subscription->getId(), $subscription, null);
            }
            foreach ($this->em->getRepository(Project::class)->findBy(['subscription' => $subscription]) as $project) {
                if (in_array($project->getStatus(), ['deleting', 'pending_deletion', 'provisioning'], true)) {
                    continue;
                }
                foreach (Rules::detective('project') as $id) {
                    $only !== null && !in_array($id, $only, true) || $count += (int) $this->evaluate($id, 'project', $project->getId(), $subscription, $project);
                }
            }
        }

        return $count;
    }

    /** One rule in one scope */
    public function evaluate(string $ruleId, string $scopeType, string $scopeId, ?Subscription $subscription, ?Project $project): bool
    {
        $result = $this->checks->check($ruleId, $subscription, $project);
        if ($result === null) {
            return false; // nothing to say: the old result ages and the check turns `unknown`
        }
        ['mode' => $mode, 'from' => $from] = $this->rules->effective($ruleId, $subscription, $project);
        $scope = $this->scope($scopeType, $subscription, $project);
        $exception = $from === 'exception';
        $evidence = ['source' => 'rule:'.$ruleId, 'time' => Wire::iso(new \DateTimeImmutable()), 'text' => $result['text']] + ($exception ? ['exception' => true] : []);
        $finding = null;
        if ($result['ok'] || $exception) {
            $this->findings->clear($ruleId, $scope);
        } else {
            $name = $project?->getName() ?? $subscription?->getName() ?? 'server';
            $finding = $this->findings->report($ruleId, $scope, $result['severity'], $result['params'], [$evidence], $mode, $name);
            if ($mode === 'quarantine' && $project !== null && in_array('cell.quarantine', Rules::get($ruleId)['actions'], true) && $this->quarantines->active('project', $project->getId()) === null) {
                $this->quarantines->start($project, 'rule '.$ruleId.': '.$result['text'], true, null, 'system', $ruleId);
            }
        }
        $check = $this->em->getRepository(RuleCheck::class)->findOneBy(['ruleId' => $ruleId, 'scopeType' => $scopeType, 'scopeId' => $scopeId]);
        if ($check === null) {
            $this->em->persist(new RuleCheck($ruleId, $scopeType, $scopeId, $result['ok'] || $exception, $evidence, $finding?->getId()));
        } else {
            $check->record($result['ok'] || $exception, $evidence, $finding?->getId());
        }
        $this->em->flush();

        return true;
    }

    /** @return array<string, string|null> */
    private function scope(string $type, ?Subscription $subscription, ?Project $project): array
    {
        return match ($type) {
            'project' => ['customerId' => $project?->customerId(), 'subscriptionId' => $project?->subscriptionId(), 'projectId' => $project?->getId()],
            'subscription' => ['customerId' => $subscription?->customerId(), 'subscriptionId' => $subscription?->getId()],
            default => ['nodeId' => null],
        };
    }
}
