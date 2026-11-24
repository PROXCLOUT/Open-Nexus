<?php

declare(strict_types=1);

namespace App\Backup;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Filters;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Backup;
use App\Entity\BackupPolicy;
use App\Entity\BackupRun;
use App\Entity\BackupTarget;
use App\Entity\Environment;
use App\Entity\Project;
use App\Entity\RestoreTestRecord;
use App\Entity\Subscription;
use App\Entity\User;
use App\Job\JobQueue;
use App\Security\Access;
use App\Security\Visibility;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Backup policies (scope, schedule, retention, targets), the run history, restore tests and browsing a backup's files. */
final class BackupPolicyController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly BackupPolicies $policies,
        private readonly BackupTargets $targets,
        private readonly JobQueue $jobs,
        private readonly Audit $audit,
    ) {
    }

    #[Op('GET', '/backup-policies', 'listBackupPolicies', 'backup.read')]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $grants = $user->grants();
        $items = array_values(array_filter(
            $this->em->getRepository(BackupPolicy::class)->findAll(),
            fn (BackupPolicy $p) => $grants->canSee($p)
                && (!is_string($t = $request->query->get('scopeType')) || $p->getScopeType() === $t)
                && (!is_string($i = $request->query->get('scopeId')) || $p->getScopeId() === $i)
                && (!is_string($s = $request->query->get('status')) || $this->policies->status($p) === $s),
        ));
        $page = Page::from($request);
        $sort = $page->sortField(['name', 'nextRunAt', 'lastRunAt'], 'name');
        $field = ltrim($sort, '-');
        $key = static fn (BackupPolicy $p) => match ($field) {
            'nextRunAt' => $p->getNextRunAt()?->getTimestamp() ?? PHP_INT_MAX,
            'lastRunAt' => $p->getLastRunAt()?->getTimestamp() ?? 0,
            default => mb_strtolower($p->getName()),
        };
        usort($items, static fn (BackupPolicy $a, BackupPolicy $b) => str_starts_with($sort, '-') ? $key($b) <=> $key($a) : $key($a) <=> $key($b));
        $env = $page->slice($items, static fn (BackupPolicy $p) => $p->getName());

        return $this->json(['items' => array_map(fn (BackupPolicy $p) => $this->policies->view($p, $user->grants()->operator), $env['items'])] + $env);
    }

    #[Op('POST', '/backup-policies', 'createBackupPolicy', 'backup.manage')]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $b = Body::from($request);
        $scope = $b->object('scope');
        [$type, $scopeId, $customerId, $subscriptionId, $subject] = $this->scope($scope);
        $schedule = $this->policies->schedule($b->object('schedule'));
        $retention = Retention::parse($b->object('retention'));
        $targets = $this->targetsOf($b->optionalList('targetIds', 1, 8) ?? throw ProblemException::invalid('targetIds', 'required'));
        $this->assertRules($targets, $retention, $subject);
        $restoreTest = $this->policies->restoreTest($b->optionalObject('restoreTest'));

        $policy = new BackupPolicy(
            $b->string('name', 1, 80), $type, $scopeId, $customerId, $subscriptionId, $schedule, $retention, array_map(static fn (BackupTarget $t) => $t->getId(), $targets),
            $this->policies->hooks($b->optionalList('consistencyHooks', 0, 20)), $restoreTest, $b->optionalBool('includeDatabases') ?? true, $b->optionalBool('includeMail') ?? false, $b->optionalBool('enabled') ?? true,
        );
        $policy->scheduleNext($this->policies->nextRun($schedule), $this->policies->nextRestoreTest($restoreTest));
        $this->em->persist($policy);
        $this->em->flush();
        $this->audit->recordIds($user->getEmail(), 'backup.policy.created', $policy->getName(), ['backupPolicyId' => $policy->getId(), 'scope' => $type, 'retention' => $retention], $customerId === '' ? null : $customerId, $subscriptionId);

        return $this->json($this->policies->view($policy, $user->grants()->operator), 201);
    }

    /** Must stay before `{backupPolicyId}` */
    #[Op('GET', '/backup-policies/available-targets', 'listAvailableBackupTargets', 'backup.read')]
    public function available(Request $request): JsonResponse
    {
        $qb = $this->em->createQueryBuilder()->select('t')->from(BackupTarget::class, 't');
        $this->access->can('backuptarget.read') || $qb->andWhere('t.customerSelectable = true');

        return $this->json(Page::from($request)->query($qb, 't', ['t.name'], ['name' => 't.name'], 'name', static fn (BackupTarget $t) => [
            'id' => $t->getId(), 'name' => $t->getName(), 'type' => $t->getType(), 'regionKey' => $t->getRegionKey(), 'immutable' => $t->isImmutable(), 'usage' => $t->getUsage(),
        ]));
    }

    #[Op('GET', '/backup-policies/{backupPolicyId}', 'getBackupPolicy', 'backup.read')]
    public function show(string $backupPolicyId, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json($this->policies->view($this->access->load(BackupPolicy::class, $backupPolicyId), $user->grants()->operator));
    }

    #[Op('PATCH', '/backup-policies/{backupPolicyId}', 'updateBackupPolicy', 'backup.manage')]
    public function update(string $backupPolicyId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $policy = $this->access->load(BackupPolicy::class, $backupPolicyId);
        $b = Body::from($request);
        $b->has('scope') && throw ProblemException::invalid('scope', 'cannot be changed');
        $schedule = $b->has('schedule') ? $this->policies->schedule($b->object('schedule')) : $policy->getSchedule();
        $retention = $b->has('retention') ? Retention::parse(array_replace($policy->getRetention(), $b->object('retention'))) : $policy->getRetention();
        if (Retention::reduces($policy->getRetention(), $retention) && !($b->optionalBool('confirmRetentionReduction') ?? false)) {
            throw ProblemException::conflict('backup_policy.retention_reduction_unconfirmed');
        }
        $targets = $b->has('targetIds') ? $this->targetsOf($b->optionalList('targetIds', 1, 8) ?? []) : $this->policies->targets($policy);
        $subject = $policy->getScopeType() === 'system' ? null : $this->policies->subject($policy->getScopeType(), (string) $policy->getScopeId());
        $this->assertRules($targets, $retention, $subject);
        $restoreTest = $b->has('restoreTest') ? $this->policies->restoreTest(array_replace($policy->getRestoreTest(), $b->object('restoreTest'))) : $policy->getRestoreTest();
        $old = $policy->getRetention();
        $policy->change(
            $b->optionalString('name', 1, 80) ?? $policy->getName(), $b->optionalBool('enabled') ?? $policy->isEnabled(), $schedule, $retention, array_map(static fn (BackupTarget $t) => $t->getId(), $targets),
            $b->has('consistencyHooks') ? $this->policies->hooks($b->optionalList('consistencyHooks', 0, 20)) : $policy->getConsistencyHooks(), $restoreTest,
            $b->optionalBool('includeDatabases') ?? $policy->includesDatabases(), $b->optionalBool('includeMail') ?? $policy->includesMail(),
        );
        $policy->scheduleNext($this->policies->nextRun($schedule), $policy->getNextRestoreTestAt() ?? $this->policies->nextRestoreTest($restoreTest));
        $this->em->flush();
        $this->audit->recordIds($user->getEmail(), 'backup.policy.updated', $policy->getName(), ['backupPolicyId' => $policy->getId(), 'retentionFrom' => $old, 'retentionTo' => $retention], $policy->customerId() === '' ? null : $policy->customerId(), $policy->subscriptionId());

        return $this->json($this->policies->view($policy, $user->grants()->operator));
    }

    #[Op('DELETE', '/backup-policies/{backupPolicyId}', 'deleteBackupPolicy', 'backup.manage')]
    public function delete(string $backupPolicyId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $policy = $this->access->load(BackupPolicy::class, $backupPolicyId);
        if ($policy->getLastRestoreTestAt() !== null) { // the last policy with a restore-test proof stays (backups count only after a restore test)
            $others = array_filter($this->em->getRepository(BackupPolicy::class)->findBy(['customerId' => $policy->customerId()]), static fn (BackupPolicy $p) => $p->getId() !== $policy->getId() && $p->getLastRestoreTestAt() !== null);
            $others === [] && throw ProblemException::conflict('backup.last_verified');
        }

        return $this->planOrJob(
            $request,
            new Plan('backup_policy.delete', [['plan.delete_backup_policy', ['name' => $policy->getName()]], 'plan.backups_stay']),
            function () use ($policy, $user) {
                $this->audit->recordIds($user->getEmail(), 'backup.policy.deleted', $policy->getName(), ['backupPolicyId' => $policy->getId()], $policy->customerId() === '' ? null : $policy->customerId(), $policy->subscriptionId());

                return $this->jobs->enqueue('backup_policy.delete', $user, $policy->getName(), ['backupPolicyId' => $policy->getId()], null, ['type' => 'backup_policy', 'id' => $policy->getId()]);
            },
        );
    }

    #[Op('POST', '/backup-policies/{backupPolicyId}/retention-preview', 'previewBackupRetention', 'backup.read')]
    public function preview(string $backupPolicyId, Request $request): JsonResponse
    {
        $policy = $this->access->load(BackupPolicy::class, $backupPolicyId);
        $retention = Retention::parse(Body::from($request)->object('retention'));
        $times = [];
        $first = $policy->getTargetIds()[0] ?? null;
        foreach ($this->em->getRepository(BackupRun::class)->findBy(['policy' => $policy, 'status' => 'succeeded']) as $run) {
            $run->getTarget()->getId() === $first && $times[] = $run->getStartedAt();
        }
        $r = Retention::preview($times, $retention);
        $locked = 0;
        foreach ($this->policies->targets($policy) as $t) {
            if ($t->getObjectLock() !== 'none' && $r['removeBefore'] !== null && $r['removeBefore'] > new \DateTimeImmutable('-'.(int) $t->getLockDays().' days')) {
                $locked = $r['remove'];
            }
        }

        return $this->json(['keep' => $r['keep'], 'remove' => $r['remove'], 'oldestKept' => $r['oldestKept']?->format(DATE_ATOM), 'removeBefore' => $r['removeBefore']?->format(DATE_ATOM), 'lockedByObjectLock' => $locked]);
    }

    #[Op('POST', '/backup-policies/{backupPolicyId}/run', 'runBackupPolicy', 'backup.manage')]
    public function run(string $backupPolicyId, #[CurrentUser] User $user): JsonResponse
    {
        $policy = $this->access->load(BackupPolicy::class, $backupPolicyId);
        $this->running($policy) && throw ProblemException::conflict('backup_policy.run_in_progress');
        $this->audit->recordIds($user->getEmail(), 'backup.policy.run', $policy->getName(), ['backupPolicyId' => $policy->getId()], $policy->customerId() === '' ? null : $policy->customerId(), $policy->subscriptionId());

        return $this->accepted($this->jobs->enqueue('backup_policy.run', $user, $policy->getName(), ['policyId' => $policy->getId(), 'trigger' => 'manual'], null, ['type' => 'backup_policy', 'id' => $policy->getId()]));
    }

    #[Op('POST', '/backup-policies/{backupPolicyId}/restore-test', 'runBackupPolicyRestoreTest', 'backup.manage')]
    public function restoreTest(string $backupPolicyId, #[CurrentUser] User $user): JsonResponse
    {
        $policy = $this->access->load(BackupPolicy::class, $backupPolicyId);
        $this->policies->latestRuns($policy) === [] && throw ProblemException::conflict('backup_policy.no_backup_to_test');

        return $this->accepted($this->jobs->enqueue('backup_policy.restore_test', $user, $policy->getName(), ['policyId' => $policy->getId(), 'trigger' => 'manual'], null, ['type' => 'backup_policy', 'id' => $policy->getId()]));
    }

    #[Op('GET', '/backup-runs', 'listBackupRuns', 'backup.read')]
    public function runs(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $qb = $this->em->createQueryBuilder()->select('r')->from(BackupRun::class, 'r')->join('r.policy', 'p')->join('r.target', 't');
        if (!$user->grants()->operator) {
            $qb->andWhere('p.customerId IN (:vis_c) OR p.subscriptionId IN (:vis_s)')
                ->setParameter('vis_c', array_keys($user->grants()->customers) ?: [''])
                ->setParameter('vis_s', array_keys($user->grants()->subscriptions) ?: ['']);
        }
        Filters::apply($qb, $request, ['policyId' => 'p.id', 'targetId' => 't.id', 'environmentId' => 'IDENTITY(r.environment)', 'subscriptionId' => 'p.subscriptionId', 'status' => 'r.status']);

        return $this->json(Page::from($request)->query($qb, 'r', ['p.name', 't.name'], ['startedAt' => 'r.startedAt', 'sizeBytes' => 'r.sizeBytes', 'durationSeconds' => 'r.durationSeconds'], '-startedAt', static fn (BackupRun $r) => $r->toArray()));
    }

    #[Op('GET', '/backup-runs/{backupRunId}', 'getBackupRun', 'backup.read')]
    public function showRun(string $backupRunId): JsonResponse
    {
        $run = $this->access->load(BackupRun::class, $backupRunId);

        return $this->json($run->toArray());
    }

    #[Op('GET', '/restore-tests', 'listRestoreTests', 'backup.read')]
    public function restoreTests(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $qb = Visibility::environments($this->em->createQueryBuilder()->select('x')->from(RestoreTestRecord::class, 'x')->join('x.backup', 'b')->join('b.environment', 'e'), 'e', $user);
        Filters::apply($qb, $request, ['backupId' => 'b.id', 'policyId' => 'IDENTITY(x.policy)', 'environmentId' => 'e.id', 'subscriptionId' => 'vis_s.id', 'result' => 'x.result']);

        return $this->json(Page::from($request)->query($qb, 'x', ['b.label'], ['startedAt' => 'x.startedAt'], '-startedAt', static fn (RestoreTestRecord $x) => $x->toArray($x->getPolicy()?->getNextRestoreTestAt())));
    }

    #[Op('GET', '/backups/{backupId}/files', 'listBackupFiles', 'backup.manage')]
    public function files(string $backupId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $backup = $this->access->load(Backup::class, $backupId);
        $run = $this->em->getRepository(BackupRun::class)->findOneBy(['backup' => $backup, 'status' => 'succeeded'], ['startedAt' => 'DESC']) ?? throw ProblemException::conflict('backup.no_file_index');
        $path = $request->query->get('path', '/');
        is_string($path) && $path !== '' && $path[0] === '/' && strlen($path) <= 1024 && !str_contains($path, '..') && !str_contains($path, "\0") || throw ProblemException::invalid('path', 'absolute path without ".."');
        $r = $this->targets->call($run->getTarget(), 'backup.restic.ls', ['resticSnapshotId' => (string) $run->getResticSnapshotId(), 'path' => $path, 'limit' => 5000], 'read');
        $this->audit->recordIds($user->getEmail(), 'backup.files.listed', $backup->getId(), ['path' => mb_substr($path, 0, 120)], $backup->customerId(), $backup->subscriptionId());
        $entries = array_map(static fn (array $e) => ['name' => $e['name'], 'type' => $e['type'], 'sizeBytes' => $e['sizeBytes'] ?? null, 'modifiedAt' => $e['modifiedAt'] ?? null], $r['entries'] ?? []);
        $page = Page::from($request);
        $sort = $page->sortField(['name', 'sizeBytes', 'modifiedAt'], 'name');
        $field = ltrim($sort, '-');
        usort($entries, static function (array $a, array $b) use ($sort, $field): int {
            if (($a['type'] === 'dir') !== ($b['type'] === 'dir')) {
                return $a['type'] === 'dir' ? -1 : 1; // folders first
            }
            $c = $a[$field] <=> $b[$field];

            return str_starts_with($sort, '-') ? -$c : $c;
        });

        return $this->json($page->slice($entries, static fn (array $e) => $e['name']));
    }

    private function running(BackupPolicy $policy): bool
    {
        return $this->em->getRepository(BackupRun::class)->count(['policy' => $policy, 'status' => 'running']) > 0;
    }

    /**
     * Checks the scope against what the caller may manage.
     *
     * @param array<string, mixed> $scope
     *
     * @return array{string, ?string, string, ?string, Subscription|Project|Environment|null}
     */
    private function scope(array $scope): array
    {
        $type = $scope['type'] ?? null;
        in_array($type, BackupPolicy::SCOPES, true) || throw ProblemException::invalid('scope.type', 'one of: '.implode(', ', BackupPolicy::SCOPES));
        if ($type === 'system') {
            $this->access->require(null, 'backuptarget.manage'); // the whole server: operators only

            return ['system', null, '', null, null];
        }
        $id = $scope['id'] ?? null;
        is_string($id) && $id !== '' || throw ProblemException::invalid('scope.id', 'required');
        $class = ['subscription' => Subscription::class, 'project' => Project::class, 'environment' => Environment::class][$type];
        $subject = $this->access->load($class, $id, 'backup.manage');

        return [$type, $id, $subject->customerId(), $subject->subscriptionId(), $subject];
    }

    /**
     * @param list<mixed> $ids
     *
     * @return list<BackupTarget>
     */
    private function targetsOf(array $ids): array
    {
        $operator = $this->access->can('backuptarget.manage');
        $out = [];
        foreach (array_unique($ids) as $id) {
            is_string($id) || throw ProblemException::invalid('targetIds', 'strings');
            $t = $this->em->find(BackupTarget::class, $id);
            ($t === null || !$operator && !$t->isCustomerSelectable()) && throw ProblemException::invalid('targetIds', 'unknown or not released for customers: '.$id);
            $out[] = $t;
        }

        return $out;
    }

    /** @param list<BackupTarget> $targets @param array<string, int> $retention */
    private function assertRules(array $targets, array $retention, Subscription|Project|Environment|null $subject): void
    {
        array_filter($targets, static fn (BackupTarget $t) => $t->getType() !== 'local') === [] && throw new ProblemException(422, 'backup_policy.needs_offsite_target');
        if ($subject !== null && !$this->access->can('backuptarget.manage')) { // customers stay within what the plan keeps
            $max = ($subject instanceof Subscription ? $subject : $subject->getSubscription())->effectiveLimits()['backupRetentionDays'];
            Retention::horizonDays($retention) > $max && throw new ProblemException(422, 'backup_policy.retention_exceeds_plan', ['max' => $max]);
        }
    }
}
