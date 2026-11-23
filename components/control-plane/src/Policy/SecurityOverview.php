<?php

declare(strict_types=1);

namespace App\Policy;

use App\Entity\Finding;
use App\Entity\PolicyException;
use App\Entity\Project;
use App\Entity\Quarantine;
use App\Entity\RuleCheck;
use App\Entity\Subscription;
use App\Entity\User;
use App\Entity\Wire;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The security overview: per layer the status of the detective rules, each with evidence and time. No security theatre: a layer is `ok` only when every
 * check of every scope passed recently (the rule's freshness window); a check that never ran or is stale is `unknown`, a covered check is `exception`.
 */
final readonly class SecurityOverview
{
    private const RANK = ['ok' => 0, 'exception' => 1, 'unknown' => 2, 'warning' => 3, 'critical' => 4];

    public function __construct(private EntityManagerInterface $em, private Rules $rules)
    {
    }

    /**
     * @param list<Subscription> $subscriptions what the person may see (all for operators)
     *
     * @return array<string, mixed> `SecurityOverview`
     */
    public function build(User $user, array $subscriptions, ?Subscription $onlySubscription, ?Project $onlyProject): array
    {
        $operator = $user->isOperator();
        $subscriptions = $onlySubscription === null ? $subscriptions : [$onlySubscription];
        $projects = [];
        foreach ($subscriptions as $subscription) {
            foreach ($this->em->getRepository(Project::class)->findBy(['subscription' => $subscription]) as $project) {
                $onlyProject === null || $project->getId() === $onlyProject->getId() ? $projects[] = $project : null;
            }
        }
        $visible = array_map(static fn (Subscription $s) => $s->getId(), $subscriptions);
        $layers = [];
        foreach ($operator && $onlySubscription === null && $onlyProject === null ? Rules::LAYERS : ['subscription', 'project'] as $layer) {
            $scopes = match ($layer) {
                'server' => [['', null, null]],
                'subscription' => array_map(static fn (Subscription $s) => [$s->getId(), $s, null], $subscriptions),
                default => array_map(static fn (Project $p) => [$p->getId(), $p->getSubscription(), $p], $projects),
            };
            $layers[] = $this->layer($layer, $scopes, $visible, $operator);
        }
        $held = array_filter($this->em->getRepository(Quarantine::class)->findAll(), static fn (Quarantine $q) => $q->isHeld() && ($operator && $onlySubscription === null || in_array($q->getSubscriptionId(), $visible, true)));
        $exceptions = array_filter($this->em->getRepository(PolicyException::class)->findAll(), static fn (PolicyException $e) => $e->isActive() && ($operator && $onlySubscription === null || in_array($e->getScopeType(), ['subscription', 'project'], true)));

        return [
            'generatedAt' => Wire::iso(new \DateTimeImmutable()),
            'freshnessMinutes' => 120,
            'scope' => ['subscriptionId' => $onlySubscription?->getId(), 'projectId' => $onlyProject?->getId()],
            'layers' => $layers,
            'activeQuarantines' => count($held),
            'exceptions' => count($exceptions),
        ];
    }

    /** @param list<array{string, Subscription|null, Project|null}> $scopes @param list<string> $visible */
    private function layer(string $layer, array $scopes, array $visible, bool $operator): array
    {
        $checks = [];
        $oldest = null;
        $worst = 'ok';
        foreach (Rules::detective($layer) as $ruleId) {
            $check = $this->rule($ruleId, $layer, $scopes);
            $checks[] = $check;
            self::RANK[$check['status']] > self::RANK[$worst] && $worst = $check['status'];
            $check['checkedAt'] !== null && ($oldest === null || $check['checkedAt'] < $oldest) && $oldest = $check['checkedAt'];
            $check['checkedAt'] === null && $oldest = null;
        }
        $status = match (true) {
            $scopes === [] && $layer !== 'server' => 'unknown',
            $worst === 'exception' => 'ok',
            default => $worst,
        };
        $open = ['info' => 0, 'warning' => 0, 'critical' => 0];
        foreach ($this->em->getRepository(Finding::class)->findBy(['layer' => $layer]) as $finding) {
            if ($finding->isOpen() && ($operator && $layer === 'server' || in_array($finding->getScope()['subscriptionId'] ?? null, $visible, true) || $operator && $visible === [])) {
                ++$open[$finding->getSeverity()];
            }
        }

        return ['layer' => $layer, 'status' => $status, 'checkedAt' => $checks === [] || in_array(null, array_column($checks, 'checkedAt'), true) ? null : $oldest, 'checks' => $checks, 'openFindings' => $open];
    }

    /**
     * One rule across the scopes of a layer: the worst status wins; `unknown` when a scope has no fresh result.
     *
     * @param list<array{string, Subscription|null, Project|null}> $scopes
     */
    private function rule(string $ruleId, string $layer, array $scopes): array
    {
        $fresh = new \DateTimeImmutable('-'.Rules::freshnessMinutes($ruleId).' minutes');
        $status = $scopes === [] ? 'unknown' : 'ok';
        $mode = $this->rules->effective($ruleId)['mode'];
        $shown = null;
        $oldest = null;
        $missing = $scopes === [];
        foreach ($scopes as [$scopeId, $subscription, $project]) {
            $scopeMode = $this->rules->effective($ruleId, $subscription, $project)['mode'];
            Rules::MODES[$scopeMode] > Rules::MODES[$mode] && $mode = $scopeMode;
            $check = $this->em->getRepository(RuleCheck::class)->findOneBy(['ruleId' => $ruleId, 'scopeType' => $layer, 'scopeId' => $scopeId]);
            if ($check === null) {
                $scopeStatus = 'unknown';
                $missing = true;
            } else {
                $oldest = $oldest === null || $check->getCheckedAt() < $oldest ? $check->getCheckedAt() : $oldest;
                $scopeStatus = match (true) {
                    $check->getCheckedAt() < $fresh => 'unknown',
                    isset($check->getEvidence()['exception']) => 'exception',
                    $check->isOk() => 'ok',
                    default => $this->severityOf($check) === 'critical' ? 'critical' : 'warning',
                };
            }
            if (self::RANK[$scopeStatus] > self::RANK[$status]) {
                [$status, $shown] = [$scopeStatus, $check];
            } elseif ($shown === null) {
                $shown = $check;
            }
        }

        return [
            'ruleId' => $ruleId, 'titleKey' => 'security.rule.'.$ruleId.'.title', 'status' => $status, 'mode' => $mode, 'evidence' => $shown?->getEvidence(),
            'checkedAt' => Wire::iso($missing ? null : $oldest), 'findingId' => $shown?->getFindingId(),
        ];
    }

    private function severityOf(RuleCheck $check): string
    {
        $finding = $check->getFindingId() === null ? null : $this->em->find(Finding::class, $check->getFindingId());

        return $finding?->getSeverity() ?? 'warning';
    }
}
