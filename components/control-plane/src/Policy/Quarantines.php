<?php

declare(strict_types=1);

namespace App\Policy;

use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\ApiToken;
use App\Entity\Backup;
use App\Entity\Environment;
use App\Entity\Evidence;
use App\Entity\Node;
use App\Entity\Project;
use App\Entity\Quarantine;
use App\Entity\Subscription;
use App\Entity\User;
use App\Entity\Wire;
use App\Event\Events;
use App\Nexusd\Cells;
use App\Nexusd\NexusdClients;
use App\Security\SecuritySettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Ulid;

/**
 * Quarantine of a project, a subscription or a node: network cut and maintenance page, cell frozen, evidence kept (`cell.quarantine`, `node.isolate`), tokens of the
 * scope revoked, a finding with the timeline. Release is never automatic: a clean restore into new cells (`cell.clone` from a backup), a comparison with the frozen state
 * (`cell.compare`), then a decision (a different person at tier professional and up); only then the new cell takes over the routes (`cell.release`).
 */
final class Quarantines
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Cells $cells,
        private readonly NexusdClients $clients,
        private readonly Audit $audit,
        private readonly Events $events,
        private readonly Findings $findings,
        private readonly SecuritySettings $security,
    ) {
    }

    /** @return list<Environment> the environments a quarantine of this scope covers */
    public function environmentsOf(Project|Subscription|Node $scope, ?array $only = null): array
    {
        $projects = match (true) {
            $scope instanceof Project => [$scope],
            $scope instanceof Subscription => $this->em->getRepository(Project::class)->findBy(['subscription' => $scope]),
            default => $this->em->getRepository(Project::class)->findBy(['node' => $scope]),
        };
        $environments = [];
        foreach ($projects as $project) {
            foreach ($this->em->getRepository(Environment::class)->findBy(['project' => $project]) as $environment) {
                in_array($environment->getStatus(), ['pending_deletion', 'deleting', 'provisioning'], true) || ($only !== null && !in_array($environment->getId(), $only, true)) || $environments[] = $environment;
            }
        }

        return $environments;
    }

    /** @param list<string>|null $environmentIds */
    public function start(Project|Subscription|Node $scope, string $reason, bool $memory, ?array $environmentIds, string $startedBy, ?string $ruleId = null): Quarantine
    {
        [$type, $id, $name] = $this->describe($scope);
        $this->active($type, $id) !== null && throw ProblemException::conflict('quarantine.already_active');
        $environments = $this->environmentsOf($scope, $environmentIds);
        $ids = $this->ids($scope);
        $quarantine = new Quarantine($type, $id, $name, $reason, $ruleId === null ? 'manual' : 'rule', $startedBy, $ruleId, $ids['subscriptionId'] ?? null, $ids['customerId'] ?? null, $ids['projectId'] ?? null, $ids['nodeId'] ?? null);
        $quarantine->setEnvironmentIds(array_map(static fn (Environment $e) => $e->getId(), $environments));
        $this->em->persist($quarantine);
        $this->em->flush();

        $evidence = [];
        if ($scope instanceof Node) {
            $result = $this->clients->for($scope)->call('node.isolate', ['evidence' => ['memory' => $memory]], 'q'.$quarantine->getId());
            $scope->setStatus('quarantined');
            foreach ($result['cells'] ?? [] as $cell) {
                $evidence[] = $this->keep($quarantine, $scope, $cell['name'] ?? null, $cell['snapshotId'] ?? null, $cell['memoryDumpRef'] ?? null, $environments);
            }
            $quarantine->step('quarantine.node_isolated');
        } else {
            foreach ($environments as $environment) {
                $result = $this->cells->cell($environment, 'cell.quarantine', ['evidence' => ['memory' => $memory]], 'q'.$quarantine->getId().':'.$environment->getId(), true);
                $evidence[] = $this->keep($quarantine, $environment->getProject()->getNode(), $environment->cellId(), $result['snapshotId'] ?? null, $result['memoryDumpRef'] ?? null, [$environment]);
            }
            $quarantine->step('quarantine.network_cut', true, ['cells' => count($environments)]);
            $quarantine->step('quarantine.frozen', true, ['cells' => count($environments)]);
        }
        foreach ($environments as $environment) {
            $environment->quarantine();
        }
        $scope instanceof Project && $environments !== [] && $scope->setStatus('quarantined');
        $count = array_sum(array_map('count', $evidence));
        $quarantine->step('quarantine.evidence_taken', true, ['count' => $count]);
        $quarantine->step('quarantine.tokens_revoked', true, ['count' => $this->revokeTokens($scope)]);
        $quarantine->step('quarantine.secrets_marked');

        $finding = $this->findings->manual('quarantine', 'critical', $scope instanceof Node ? 'server' : ($scope instanceof Subscription ? 'subscription' : 'project'), $ids, ['name' => $name, 'reason' => $reason], [['source' => 'quarantine:'.$quarantine->getId(), 'time' => Wire::iso(new \DateTimeImmutable()), 'text' => $reason]], $name);
        $finding->attachQuarantine($quarantine->getId());
        $quarantine->attachFinding($finding->getId());
        $quarantine->step('quarantine.finding_created');
        $this->em->flush();

        $this->audit->log('quarantine.started', ['category' => 'security', 'severity' => 'critical', 'actor' => $startedBy === 'system' ? ['type' => 'system', 'id' => 'system'] : ['type' => 'user', 'id' => $startedBy], 'customer_id' => $ids['customerId'] ?? null, 'subscription_id' => $ids['subscriptionId'] ?? null, 'project_id' => $ids['projectId'] ?? null, 'node_id' => $ids['nodeId'] ?? null, 'policy_id' => $ruleId, 'resource' => ['type' => 'quarantine', 'id' => $quarantine->getId()], 'metadata' => ['scope' => $type, 'cells' => count($environments), 'evidence' => $count, 'reason' => $reason]]);
        $this->events->publish('quarantine.started', ['name' => $name, 'scope' => $type, 'reason' => $reason], array_filter($ids + ['quarantineId' => $quarantine->getId()]));

        return $quarantine;
    }

    /**
     * Asks for the release: restores a clean state into new cells (or, `inPlace`, only lifts the lock), compares, and waits for the decision.
     *
     * @throws ProblemException 409 quarantine.not_active|node.baseline_failed, 422 validation.failed
     */
    public function requestRelease(Quarantine $quarantine, User $by, ?string $backupId, bool $inPlace, ?string $comment): Quarantine
    {
        $quarantine->getStatus() === 'active' || throw ProblemException::conflict('quarantine.not_active');
        $release = ['requestedBy' => $by->getId(), 'requestedAt' => Wire::iso(new \DateTimeImmutable()), 'backupId' => $backupId, 'inPlace' => $inPlace, 'replacementCellIds' => [], 'comparison' => null, 'decidedBy' => null, 'decidedAt' => null, 'approved' => null, 'comment' => $comment];
        if ($quarantine->getScopeType() === 'node') {
            $node = $this->em->find(Node::class, $quarantine->getScopeId()) ?? throw ProblemException::notFound('node.not_found');
            $baseline = $this->clients->for($node)->call('node.baseline');
            ($baseline['ok'] ?? false) === true || throw ProblemException::conflict('node.baseline_failed');
        } elseif (!$inPlace) {
            $backupId !== null || throw ProblemException::invalid('backupId', 'required unless inPlace');
            $backup = $this->em->find(Backup::class, $backupId) ?? throw ProblemException::notFound('backup.not_found');
            in_array($backup->getEnvironment()->getId(), $quarantine->getEnvironmentIds(), true) && $backup->isReady() || throw ProblemException::invalid('backupId', 'a ready backup of an environment in quarantine');
            $environment = $backup->getEnvironment();
            $new = 'c-'.strtolower((string) new Ulid());
            $quarantine->setStatus('restoring');
            $this->em->flush();
            $client = $this->cells->client($environment);
            $client->call('cell.clone', ['name' => $new, 'from' => ['cell' => $environment->cellId(), 'snapshotId' => (string) $backup->getNexusdId()], 'limits' => $environment->cellLimits(), 'copyData' => true], 'qr'.$quarantine->getId().':'.$environment->getId());
            $quarantine->step('quarantine.restored', true, ['cell' => $new]);
            $quarantine->setStatus('comparing');
            $compare = $client->call('cell.compare', ['name' => $environment->cellId(), 'other' => $new]);
            $release['replacementCellIds'] = [$new];
            $release['comparison'] = ['added' => (int) ($compare['added'] ?? 0), 'removed' => (int) ($compare['removed'] ?? 0), 'modified' => (int) ($compare['modified'] ?? 0), 'truncated' => (bool) ($compare['truncated'] ?? false)];
            $quarantine->step('quarantine.compared', true, $release['comparison']);
        }
        $quarantine->setRelease($release);
        $quarantine->setStatus('awaiting_approval');
        $this->em->flush();
        $ids = $this->ids($quarantine);
        $this->audit->log('quarantine.release_requested', ['category' => 'security', 'actor' => ['type' => 'user', 'id' => $by->getId()], 'customer_id' => $ids['customerId'] ?? null, 'subscription_id' => $ids['subscriptionId'] ?? null, 'resource' => ['type' => 'quarantine', 'id' => $quarantine->getId()], 'metadata' => ['in_place' => $inPlace, 'backup' => $backupId]]);
        $this->events->publish('quarantine.release_requested', ['name' => (string) $quarantine->getScopeName(), 'scope' => $quarantine->getScopeType()], array_filter($ids + ['quarantineId' => $quarantine->getId()]));

        return $quarantine;
    }

    /** @throws ProblemException 409 quarantine.not_awaiting_approval, 403 quarantine.approver_must_differ */
    public function decide(Quarantine $quarantine, User $by, bool $approve, ?string $comment): Quarantine
    {
        $quarantine->getStatus() === 'awaiting_approval' || throw ProblemException::conflict('quarantine.not_awaiting_approval');
        $release = $quarantine->getRelease() ?? [];
        if (($release['requestedBy'] ?? null) === $by->getId() && $this->tierAtLeastProfessional($quarantine)) {
            throw new ProblemException(403, 'quarantine.approver_must_differ');
        }
        $environments = array_values(array_filter(array_map(fn (string $id) => $this->em->find(Environment::class, $id), $quarantine->getEnvironmentIds())));
        if ($approve) {
            $this->takeOver($quarantine, $environments, $release);
        } else {
            foreach ($release['replacementCellIds'] ?? [] as $cell) {
                try {
                    $environments !== [] && $this->cells->client($environments[0])->call('cell.delete', ['name' => $cell]);
                } catch (\Throwable) {
                    // the discarded copy is marked for deletion where possible; nothing else depends on it
                }
            }
            $quarantine->setStatus('active');
        }
        $release['decidedBy'] = $by->getId();
        $release['decidedAt'] = Wire::iso(new \DateTimeImmutable());
        $release['approved'] = $approve;
        $release['comment'] = $comment;
        $quarantine->setRelease($approve ? $release : null);
        $quarantine->step($approve ? 'quarantine.released' : 'quarantine.release_rejected', true, ['by' => $by->getId()]);
        $this->em->flush();
        $ids = $this->ids($quarantine);
        $this->audit->log($approve ? 'quarantine.released' : 'quarantine.release_rejected', ['category' => 'security', 'actor' => ['type' => 'user', 'id' => $by->getId()], 'customer_id' => $ids['customerId'] ?? null, 'subscription_id' => $ids['subscriptionId'] ?? null, 'resource' => ['type' => 'quarantine', 'id' => $quarantine->getId()], 'metadata' => ['approved' => $approve]]);
        if ($approve) {
            $finding = $quarantine->getFindingId() === null ? null : $this->em->find(\App\Entity\Finding::class, $quarantine->getFindingId());
            $finding !== null && $finding->isOpen() && $this->findings->close($finding, 'remediated', $by->getId());
            $this->events->publish('quarantine.released', ['name' => (string) $quarantine->getScopeName(), 'scope' => $quarantine->getScopeType()], array_filter($ids + ['quarantineId' => $quarantine->getId()]));
        }

        return $quarantine;
    }

    public function active(string $type, string $id): ?Quarantine
    {
        foreach ($this->em->getRepository(Quarantine::class)->findBy(['scopeType' => $type, 'scopeId' => $id]) as $quarantine) {
            if ($quarantine->isHeld()) {
                return $quarantine;
            }
        }

        return null;
    }

    /** @return array{string, string, string} type, id, display name */
    public function describe(Project|Subscription|Node|Quarantine $scope): array
    {
        return match (true) {
            $scope instanceof Project => ['project', $scope->getId(), $scope->getName()],
            $scope instanceof Subscription => ['subscription', $scope->getId(), $scope->getName()],
            $scope instanceof Node => ['node', $scope->getId(), $scope->getName()],
            default => [$scope->getScopeType(), $scope->getScopeId(), (string) $scope->getScopeName()],
        };
    }

    /** @return array<string, string> */
    public function ids(Project|Subscription|Node|Quarantine $scope): array
    {
        return match (true) {
            $scope instanceof Project => ['customerId' => $scope->customerId(), 'subscriptionId' => (string) $scope->subscriptionId(), 'projectId' => $scope->getId()],
            $scope instanceof Subscription => ['customerId' => $scope->customerId(), 'subscriptionId' => $scope->getId()],
            $scope instanceof Node => ['nodeId' => $scope->getId()],
            default => array_filter(['customerId' => $scope->getCustomerId(), 'subscriptionId' => $scope->getSubscriptionId(), 'projectId' => $scope->getProjectId(), 'nodeId' => $scope->getNodeId()]),
        };
    }

    /**
     * @param list<Environment> $environments
     * @param array<string, mixed> $release
     */
    private function takeOver(Quarantine $quarantine, array $environments, array $release): void
    {
        if ($quarantine->getScopeType() === 'node') {
            $node = $this->em->find(Node::class, $quarantine->getScopeId());
            if ($node !== null) {
                $this->clients->for($node)->call('node.release');
                $node->setStatus('online');
            }
        }
        $replacements = $release['replacementCellIds'] ?? [];
        $backup = ($release['backupId'] ?? null) === null ? null : $this->em->find(Backup::class, $release['backupId']);
        foreach ($environments as $environment) {
            $replacement = $backup?->getEnvironment()->getId() === $environment->getId() ? ($replacements[0] ?? null) : null;
            $this->cells->client($environment)->call('cell.release', ['name' => $environment->cellId()] + ($replacement === null ? [] : ['replacement' => $replacement]), 'qx'.$quarantine->getId().':'.$environment->getId());
            $replacement === null || $environment->replaceCell($replacement);
            $environment->releaseQuarantine();
            $project = $environment->getProject();
            $project->getStatus() === 'quarantined' && $project->setStatus('active');
        }
        $quarantine->setStatus('released');
    }

    private function tierAtLeastProfessional(Quarantine $quarantine): bool
    {
        $subscription = $quarantine->getSubscriptionId() === null ? null : $this->em->find(Subscription::class, $quarantine->getSubscriptionId());

        return $subscription !== null && $subscription->getPlan()->getSecurityTier() !== 'standard' || $quarantine->getScopeType() === 'node';
    }

    /** @param list<Environment> $environments @return list<Evidence> */
    private function keep(Quarantine $quarantine, Node $node, ?string $cell, ?string $snapshotId, ?string $memoryRef, array $environments): array
    {
        $environment = null;
        foreach ($environments as $e) {
            $e->cellId() === $cell && $environment = $e;
        }
        $kept = [];
        foreach ([['filesystem_snapshot', $snapshotId], ['memory_dump', $memoryRef]] as [$type, $ref]) {
            if ($ref === null) {
                continue;
            }
            $this->em->persist($item = new Evidence($quarantine->getId(), $type, $node->getId(), $cell, 'sha256:'.hash('sha256', $ref), $environment?->getProject()->subscriptionId(), $environment?->projectId(), $environment?->getId(), $ref));
            $kept[] = $item;
        }

        return $kept;
    }

    /** Personal tokens bound to the scope end; so do the sessions of the people who are members of the subscription only (owners and operators keep theirs) */
    private function revokeTokens(Project|Subscription|Node $scope): int
    {
        if ($scope instanceof Node) {
            return 0;
        }
        $subscriptionId = $scope instanceof Project ? $scope->subscriptionId() : $scope->getId();
        $count = 0;
        foreach ($this->em->getRepository(ApiToken::class)->findBy(['subscriptionId' => $subscriptionId, 'kind' => ApiToken::PERSONAL]) as $token) {
            if ($token->status() === 'active' && (!$scope instanceof Project || $token->getProjectId() === null || $token->getProjectId() === $scope->getId())) {
                $token->revoke();
                ++$count;
            }
        }
        $this->em->flush();

        return $count;
    }
}
