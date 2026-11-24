<?php

declare(strict_types=1);

namespace App\Policy;

use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\ApiToken;
use App\Entity\Environment;
use App\Entity\ExtensionInstallation;
use App\Entity\Finding;
use App\Entity\Node;
use App\Entity\PolicyException;
use App\Entity\Project;
use App\Entity\Quarantine;
use App\Entity\Subscription;
use App\Entity\User;
use App\Entity\Wire;
use App\Event\Events;
use App\Entity\Job;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\Nexusd\Cells;
use App\Project\CellLifecycle;
use Doctrine\ORM\EntityManagerInterface;

/** Job types of the security centre: quarantine (start, release request), exceptions (create, revoke), guided remediation of a finding. */
final readonly class SecurityJobs implements JobAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private Quarantines $quarantines,
        private Rules $rules,
        private Findings $findings,
        private ChecksRunner $runner,
        private Events $events,
        private Audit $audit,
        private CellLifecycle $lifecycle,
        private Cells $cells,
        private \App\Vulnerability\Matcher $matcher,
    ) {
    }

    public static function types(): array
    {
        return ['quarantine.start', 'quarantine.release', 'exception.create', 'exception.revoke', 'finding.remediate'];
    }

    public function run(Job $job): ?array
    {
        $p = $job->getPayload();

        try {
            return match ($job->getType()) {
                'quarantine.start' => $this->startQuarantine($p),
                'quarantine.release' => $this->requestRelease($p),
                'exception.create' => $this->createException($p),
                'exception.revoke' => $this->revokeException($p),
                default => $this->remediate($p),
            };
        } catch (ProblemException $e) { // a rule of the domain said no: the job ends with that code, no retry
            throw new JobFailure($e->errorCode, $e->params);
        }
    }

    public function failed(Job $job): void
    {
    }

    /** @param array<string, mixed> $p @return array<string, mixed> */
    private function startQuarantine(array $p): array
    {
        $scope = match ($p['scopeType']) {
            'project' => $this->em->find(Project::class, $p['scopeId']),
            'subscription' => $this->em->find(Subscription::class, $p['scopeId']),
            default => $this->em->find(Node::class, $p['scopeId']),
        } ?? throw new JobFailure($p['scopeType'].'.not_found');
        $quarantine = $this->quarantines->start($scope, $p['reason'], (bool) $p['memory'], $p['environmentIds'] ?? null, (string) $p['userId']);

        return ['quarantineId' => $quarantine->getId()];
    }

    /** @param array<string, mixed> $p @return array<string, mixed> */
    private function requestRelease(array $p): array
    {
        $quarantine = $this->em->find(Quarantine::class, $p['quarantineId']) ?? throw new JobFailure('quarantine.not_found');
        $user = $this->em->find(User::class, $p['userId']) ?? throw new JobFailure('user.not_found');
        $this->quarantines->requestRelease($quarantine, $user, $p['backupId'] ?? null, (bool) ($p['inPlace'] ?? false), $p['comment'] ?? null);

        return ['quarantineId' => $quarantine->getId(), 'status' => $quarantine->getStatus()];
    }

    /** @param array<string, mixed> $p @return array<string, mixed> */
    private function createException(array $p): array
    {
        $owner = $this->em->find(User::class, $p['ownerUserId']) ?? throw new JobFailure('user.not_found');
        $exception = new PolicyException($p['ruleId'], $p['scopeType'], $p['scopeId'], $p['reason'], $owner, (string) $p['userId'], new \DateTimeImmutable($p['expiresAt']));
        $exception->forCve(is_string($p['cveId'] ?? null) ? $p['cveId'] : null);
        $this->em->persist($exception);
        $this->em->flush();
        [$subscription, $project] = $this->scopeOf($p['scopeType'], $p['scopeId']);
        $this->audit->log('policy.exception_created', [
            'category' => 'security', 'policy_id' => $p['ruleId'], 'actor' => ['type' => 'user', 'id' => (string) $p['userId']], 'customer_id' => $subscription?->customerId(), 'subscription_id' => $subscription?->getId(), 'project_id' => $project?->getId(),
            'resource' => ['type' => 'policy_exception', 'id' => $exception->getId()], 'metadata' => ['rule' => $p['ruleId'], 'scope' => $p['scopeType'], 'expires_at' => $p['expiresAt'], 'owner' => $owner->getId(), 'reason' => $p['reason']],
        ]);
        $this->events->publish('policy.exception_created', ['rule' => $p['ruleId'], 'scope' => $project?->getName() ?? $subscription?->getName() ?? 'server', 'expiresAt' => $exception->getExpiresAt()->format('Y-m-d\TH:i:s\Z')], array_filter(['exceptionId' => $exception->getId(), 'customerId' => $subscription?->customerId(), 'subscriptionId' => $subscription?->getId()]));
        Rules::exists($p['ruleId']) && $this->runner->runAll([$p['ruleId']]); // `capacity.allocatable` is no detective rule
        $exception->getCveId() === null || $this->matcher->run(); // the findings of the accepted vulnerability become `accepted` at once

        return ['exceptionId' => $exception->getId()];
    }

    /** @param array<string, mixed> $p @return array<string, mixed> */
    private function revokeException(array $p): array
    {
        $exception = $this->em->find(PolicyException::class, $p['exceptionId']) ?? throw new JobFailure('exception.not_found');
        $exception->revoke();
        $this->em->flush();
        $this->audit->log('policy.exception_revoked', ['category' => 'security', 'policy_id' => $exception->getRuleId(), 'resource' => ['type' => 'policy_exception', 'id' => $exception->getId()], 'metadata' => ['rule' => $exception->getRuleId()]]);
        Rules::exists($exception->getRuleId()) && $this->runner->runAll([$exception->getRuleId()]); // the rule is back: violations become findings at once
        $exception->getCveId() === null || $this->matcher->run(); // an accepted vulnerability is due again

        return ['exceptionId' => $exception->getId()];
    }

    /** @param array<string, mixed> $p @return array<string, mixed> */
    private function remediate(array $p): array
    {
        $finding = $this->em->find(Finding::class, $p['findingId']) ?? throw new JobFailure('finding.not_found');
        $scope = $finding->getScope();
        $subscription = isset($scope['subscriptionId']) ? $this->em->find(Subscription::class, $scope['subscriptionId']) : null;
        $project = isset($scope['projectId']) ? $this->em->find(Project::class, $scope['projectId']) : null;
        match ($p['actionId']) {
            'egress.tighten' => $this->tightenEgress($project),
            'cell.quarantine' => $project === null ? throw new JobFailure('finding.action_invalid') : $this->quarantines->start($project, 'finding '.($finding->getRuleId() ?? ''), true, null, (string) $p['userId'], $finding->getRuleId()),
            'session.revoke' => $this->revokeSessions($subscription),
            'token.rotate' => $this->revokeTokens($subscription),
            'extension.disable' => $this->disableExtensions($project),
            default => throw new JobFailure('finding.action_invalid'),
        };
        $this->audit->log('finding.remediated', ['category' => 'security', 'policy_id' => $finding->getRuleId(), 'actor' => ['type' => 'user', 'id' => (string) $p['userId']], 'customer_id' => $scope['customerId'] ?? null, 'subscription_id' => $scope['subscriptionId'] ?? null, 'project_id' => $scope['projectId'] ?? null, 'resource' => ['type' => 'finding', 'id' => $finding->getId()], 'metadata' => ['action' => $p['actionId']]]);
        $this->findings->close($finding, 'remediated', (string) $p['userId']);

        return ['findingId' => $finding->getId(), 'action' => $p['actionId']];
    }

    private function tightenEgress(?Project $project): void
    {
        $project !== null || throw new JobFailure('finding.action_invalid');
        $project->setEgress('strict', [], 'finding');
        $this->em->flush();
        foreach ($this->em->getRepository(Environment::class)->findBy(['project' => $project]) as $environment) {
            $environment->isActive() && $this->cells->cell($environment, 'cell.egress.set', ['mode' => 'strict', 'allow' => []], null, true);
        }
    }

    private function revokeSessions(?Subscription $subscription): void
    {
        $subscription !== null || throw new JobFailure('finding.action_invalid');
        foreach ($this->members($subscription) as $user) {
            foreach ($this->em->getRepository(ApiToken::class)->findBy(['user' => $user, 'kind' => ApiToken::SESSION]) as $session) {
                $session->revoke();
            }
        }
        $this->em->flush();
    }

    private function revokeTokens(?Subscription $subscription): void
    {
        $subscription !== null || throw new JobFailure('finding.action_invalid');
        foreach ($this->em->getRepository(ApiToken::class)->findBy(['subscriptionId' => $subscription->getId(), 'kind' => ApiToken::PERSONAL]) as $token) {
            $token->revoke();
        }
        $this->em->flush();
    }

    private function disableExtensions(?Project $project): void
    {
        $project !== null || throw new JobFailure('finding.action_invalid');
        foreach ($this->em->getRepository(ExtensionInstallation::class)->findBy(['project' => $project]) as $installation) {
            $installation->getDigest() === '' && $installation->setStatus('disabled');
        }
        $this->em->flush();
    }

    /** @return list<User> */
    private function members(Subscription $subscription): array
    {
        $users = [];
        foreach ($this->em->getRepository(User::class)->findAll() as $user) {
            if (!$user->isOperator() && $this->rulesMember($user, $subscription)) {
                $users[] = $user;
            }
        }

        return $users;
    }

    private function rulesMember(User $user, Subscription $subscription): bool
    {
        foreach ($user->getMemberships() as $m) {
            if ($m->isActive() && ($m->getSubscription()?->getId() === $subscription->getId() || $m->getCustomer()?->getId() === $subscription->customerId())) {
                return true;
            }
        }

        return false;
    }

    /** @return array{Subscription|null, Project|null} */
    private function scopeOf(string $type, ?string $id): array
    {
        $project = $type === 'project' ? $this->em->find(Project::class, (string) $id) : null;
        $subscription = $project?->getSubscription() ?? ($type === 'subscription' ? $this->em->find(Subscription::class, (string) $id) : null);

        return [$subscription, $project];
    }
}
