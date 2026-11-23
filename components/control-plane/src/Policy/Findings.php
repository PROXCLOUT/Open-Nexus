<?php

declare(strict_types=1);

namespace App\Policy;

use App\Audit\Audit;
use App\Entity\Finding;
use App\Event\Events;
use Doctrine\ORM\EntityManagerInterface;

/** Creates, merges and closes findings (`SecurityFinding`): equal findings (rule, scope, resource) are one finding with a counter; a passing check closes them. */
final readonly class Findings
{
    public function __construct(private EntityManagerInterface $em, private Events $events, private Audit $audit)
    {
    }

    /**
     * A violation was seen. `observe` only writes the audit event; `warn` and stricter keep a finding and notify the operators.
     *
     * @param array<string, string|null>         $scope  customerId, subscriptionId, projectId, environmentId, nodeId, resource {type,id}
     * @param array<string, scalar|null>         $params
     * @param list<array<string, mixed>>         $evidence `{source, time, text}`
     */
    public function report(string $ruleId, array $scope, string $severity, array $params, array $evidence, string $mode, string $scopeName = '', bool $exploited = false, string $source = 'rule'): ?Finding
    {
        $rule = Rules::get($ruleId);
        $this->audit->log('policy.violation', [
            'category' => 'security', 'result' => 'denied', 'severity' => $severity === 'critical' ? 'critical' : 'warning', 'policy_id' => $ruleId,
            'customer_id' => $scope['customerId'] ?? null, 'subscription_id' => $scope['subscriptionId'] ?? null, 'project_id' => $scope['projectId'] ?? null, 'node_id' => $scope['nodeId'] ?? null,
            'metadata' => ['rule' => $ruleId, 'mode' => $mode] + $params,
        ]);
        if ($mode === 'observe') {
            return null;
        }
        $fingerprint = $this->fingerprint($ruleId, $scope);
        $open = $this->em->getRepository(Finding::class)->findOneBy(['fingerprint' => $fingerprint, 'status' => 'open']) ?? $this->em->getRepository(Finding::class)->findOneBy(['fingerprint' => $fingerprint, 'status' => 'acknowledged']);
        if ($open !== null) {
            $open->seenAgain($evidence);
            $this->em->flush();

            return $open;
        }
        $actions = array_map(static fn (string $a) => ['id' => $a, 'key' => 'finding.'.$ruleId.'.action.'.$a, 'requiresConfirm' => true, 'destructive' => $a === 'cell.quarantine'], $rule['actions']);
        $finding = new Finding($fingerprint, $ruleId, $source, $rule['layer'], $severity, $params, $scope, $evidence, $actions, $exploited, Finding::dueIn($severity, $exploited));
        $this->em->persist($finding);
        $this->em->flush();
        $this->events->publish('finding.created', ['severity' => $severity, 'title' => $ruleId, 'scope' => $scopeName], array_filter(['findingId' => $finding->getId(), 'customerId' => $scope['customerId'] ?? null, 'subscriptionId' => $scope['subscriptionId'] ?? null, 'projectId' => $scope['projectId'] ?? null]));

        return $finding;
    }

    /** A finding that does not come from a rule (customer report, operator, quarantine) */
    public function manual(string $source, string $severity, string $layer, array $scope, array $params, array $evidence, string $scopeName = ''): Finding
    {
        $finding = new Finding($this->fingerprint($source.'.'.bin2hex(random_bytes(4)), $scope), null, $source, $layer, $severity, $params, $scope, $evidence, [], false, Finding::dueIn($severity, false));
        $this->em->persist($finding);
        $this->em->flush();
        $this->events->publish('finding.created', ['severity' => $severity, 'title' => $source, 'scope' => $scopeName], array_filter(['findingId' => $finding->getId(), 'customerId' => $scope['customerId'] ?? null, 'subscriptionId' => $scope['subscriptionId'] ?? null, 'projectId' => $scope['projectId'] ?? null]));

        return $finding;
    }

    /** The check passes again: open findings of this rule and scope close by themselves (`resolution: auto_cleared`) */
    public function clear(string $ruleId, array $scope): int
    {
        $closed = 0;
        foreach ($this->em->getRepository(Finding::class)->findBy(['fingerprint' => $this->fingerprint($ruleId, $scope)]) as $finding) {
            if ($finding->isOpen()) {
                $this->close($finding, 'auto_cleared', null);
                ++$closed;
            }
        }

        return $closed;
    }

    public function close(Finding $finding, string $resolution, ?string $by): void
    {
        $finding->resolve($resolution, $by);
        $this->em->flush();
        $scope = $finding->getScope();
        $this->audit->log('finding.resolved', ['category' => 'security', 'policy_id' => $finding->getRuleId(), 'customer_id' => $scope['customerId'] ?? null, 'subscription_id' => $scope['subscriptionId'] ?? null, 'project_id' => $scope['projectId'] ?? null, 'resource' => ['type' => 'finding', 'id' => $finding->getId()], 'metadata' => ['resolution' => $resolution]]);
        $this->events->publish('finding.resolved', ['title' => $finding->getRuleId() ?? 'manual', 'resolution' => $resolution], array_filter(['findingId' => $finding->getId(), 'customerId' => $scope['customerId'] ?? null, 'subscriptionId' => $scope['subscriptionId'] ?? null]));
    }

    /** Findings past their deadline are announced once (`finding.overdue`) @return int announced */
    public function announceOverdue(): int
    {
        $count = 0;
        foreach ($this->em->getRepository(Finding::class)->findBy(['status' => ['open', 'acknowledged']]) as $finding) {
            if ($finding->overdue() && !$finding->wasOverdueNotified()) {
                $finding->markOverdueNotified();
                $this->em->flush();
                $this->events->publish('finding.overdue', ['title' => $finding->getRuleId() ?? 'manual', 'dueAt' => $finding->getDueAt()->format('Y-m-d\TH:i:s\Z')], ['findingId' => $finding->getId()]);
                ++$count;
            }
        }

        return $count;
    }

    /** @param array<string, string|null> $scope */
    private function fingerprint(string $ruleId, array $scope): string
    {
        ksort($scope);

        return 'fp_'.substr(hash('sha256', $ruleId.'|'.json_encode(array_filter($scope, 'is_string'))), 0, 24);
    }
}
