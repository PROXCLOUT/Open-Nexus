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
use App\Entity\BackupPolicy;
use App\Entity\BackupRun;
use App\Entity\BackupTarget;
use App\Entity\Customer;
use App\Entity\User;
use App\Entity\Wire;
use App\Job\JobQueue;
use App\Nexusd\NexusdException;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Backup targets (operator): create with rights check and repository init, test, repository state and check, storage overview. */
final class BackupTargetController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly BackupTargets $targets,
        private readonly JobQueue $jobs,
        private readonly Audit $audit,
        private readonly BackupPolicies $policies,
    ) {
    }

    #[Op('GET', '/system/backup-targets', 'listBackupTargets', 'backuptarget.read')]
    public function list(Request $request): JsonResponse
    {
        $qb = $this->em->createQueryBuilder()->select('t')->from(BackupTarget::class, 't');
        Filters::apply($qb, $request, ['type' => 't.type', 'status' => 't.status']);
        $used = $this->usage();

        return $this->json(Page::from($request)->query($qb, 't', ['t.name'], ['name' => 't.name', 'createdAt' => 't.createdAt'], 'name', fn (BackupTarget $t) => $this->targets->view($t, $used[$t->getId()] ?? 0)));
    }

    #[Op('POST', '/system/backup-targets', 'createBackupTarget', 'backuptarget.manage')]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $b = Body::from($request);
        $type = $b->string('type', 2, 20);
        $config = $this->targets->config($type, $b->optionalObject('config') ?? throw ProblemException::invalid('config', 'required'));
        $credentials = $this->targets->credentials($type, $b->optionalObject('credentials') ?? throw ProblemException::invalid('credentials', 'required'), true);
        $o = $this->options($b, $type, $credentials, null);
        $passphrase = BackupTargets::newPassphrase();

        $target = new BackupTarget($b->string('name', 1, 80), $type, $config, $this->targets->seal($credentials), $this->targets->sealPassphrase($passphrase), $o['objectLock'], $o['lockDays'], $o['retentionExecutor'], $o['limits'], $o['customerSelectable'], $o['usage'], $o['regionKey'], $o['monthlyCostEstimate'], $o['acknowledgeDeleteRisk']);
        $this->targets->test($target); // rights check first: an unreachable target is never stored
        $target->getStatus() === 'unreachable' && throw new ProblemException(502, 'backup_target.unreachable');
        try {
            $this->targets->call($target, 'backup.restic.init', [], 'write', 'bt-init-'.$target->getId());
        } catch (NexusdException $e) {
            throw $e->errorCode === 'backup.repository_exists' ? ProblemException::conflict('backup.repository_exists') : $e;
        }
        $this->em->persist($target);
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'backup.target.created', $target->getName(), ['backupTargetId' => $target->getId(), 'type' => $type, 'objectLock' => $o['objectLock'], 'status' => $target->getStatus()]);

        return $this->json($this->targets->view($target, 0, $passphrase), 201);
    }

    #[Op('GET', '/system/backup-targets/{backupTargetId}', 'getBackupTarget', 'backuptarget.read')]
    public function show(string $backupTargetId): JsonResponse
    {
        $target = $this->access->load(BackupTarget::class, $backupTargetId);

        return $this->json($this->targets->view($target, $this->usage()[$target->getId()] ?? 0));
    }

    #[Op('PATCH', '/system/backup-targets/{backupTargetId}', 'updateBackupTarget', 'backuptarget.manage')]
    public function update(string $backupTargetId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $target = $this->access->load(BackupTarget::class, $backupTargetId);
        $b = Body::from($request);
        $type = $target->getType();
        $given = $b->optionalString('type', 2, 20);
        $given === null || $given === $type || throw ProblemException::invalid('type', 'cannot be changed');

        $config = $b->has('config') ? $this->targets->config($type, array_replace($target->getConfig(), $b->object('config'))) : $target->getConfig();
        $stored = $this->targets->credentialsOf($target);
        $new = $b->has('credentials') ? $this->targets->credentials($type, $b->object('credentials'), false) : [];
        $merged = array_replace($stored, $new);
        $o = $this->options($b, $type, $merged, $target);
        $target->change($b->optionalString('name', 1, 80) ?? $target->getName(), $config, $o['objectLock'], $o['lockDays'], $o['retentionExecutor'], $o['limits'], $o['customerSelectable'], $o['usage'], $o['regionKey'], $o['monthlyCostEstimate'], $o['acknowledgeDeleteRisk']);
        if ($new !== []) {
            $target->replaceCredentials($this->targets->seal($merged));
        }
        if ($new !== [] || $b->has('config') || $b->has('acknowledgeDeleteRisk')) {
            $this->targets->test($target); // the rights are checked again after every change of the connection or the credentials
        }
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'backup.target.updated', $target->getName(), ['backupTargetId' => $target->getId(), 'credentialClasses' => array_keys($new), 'status' => $target->getStatus()]);

        return $this->json($this->targets->view($target, $this->usage()[$target->getId()] ?? 0));
    }

    #[Op('DELETE', '/system/backup-targets/{backupTargetId}', 'deleteBackupTarget', 'backuptarget.manage')]
    public function delete(string $backupTargetId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $target = $this->access->load(BackupTarget::class, $backupTargetId);
        ($this->usage()[$target->getId()] ?? 0) > 0 && throw ProblemException::conflict('backup_target.in_use');

        return $this->planOrJob(
            $request,
            new Plan('backup_target.delete', [['plan.delete_backup_target', ['name' => $target->getName()]], 'plan.backup_target_data_stays']),
            function () use ($target, $user) {
                $this->audit->record($user->getEmail(), 'backup.target.deleted', $target->getName(), ['backupTargetId' => $target->getId(), 'type' => $target->getType()]);

                return $this->jobs->enqueue('backup_target.delete', $user, $target->getName(), ['backupTargetId' => $target->getId()], null, ['type' => 'backup_target', 'id' => $target->getId()]);
            },
        );
    }

    #[Op('POST', '/system/backup-targets/{backupTargetId}/test', 'testBackupTarget', 'backuptarget.manage')]
    public function test(string $backupTargetId, #[CurrentUser] User $user): JsonResponse
    {
        $target = $this->access->load(BackupTarget::class, $backupTargetId);
        $result = $this->targets->test($target);
        $this->audit->record($user->getEmail(), 'backup.target.tested', $target->getName(), ['backupTargetId' => $target->getId(), 'status' => $target->getStatus(), 'capabilities' => $target->getCapabilities()]);

        return $this->json($result);
    }

    #[Op('GET', '/system/backup-targets/{backupTargetId}/repository', 'getResticRepository', 'backuptarget.read')]
    public function repository(string $backupTargetId): JsonResponse
    {
        $target = $this->access->load(BackupTarget::class, $backupTargetId);
        $r = $this->targets->call($target, 'backup.restic.status', [], 'read');
        $target->recordUsage(isset($r['storedBytes']) ? (int) $r['storedBytes'] : null, isset($r['snapshotCount']) ? (int) $r['snapshotCount'] : null);
        $this->em->flush();

        return $this->json([
            'targetId' => $target->getId(),
            'snapshotCount' => (int) ($r['snapshotCount'] ?? 0),
            'rawBytes' => (int) ($r['rawBytes'] ?? 0),
            'storedBytes' => (int) ($r['storedBytes'] ?? 0),
            'lastBackupAt' => $r['lastBackupAt'] ?? null,
            'lastCheckAt' => Wire::iso($target->getLastCheckAt()),
            'lastCheckResult' => $target->getLastCheckResult(),
            'locks' => (int) ($r['locks'] ?? 0),
            'objectLock' => $target->getCapabilities()['objectLock'],
            'passwordRotatedAt' => null,
        ]);
    }

    #[Op('POST', '/system/backup-targets/{backupTargetId}/repository/check', 'checkResticRepository', 'backuptarget.manage')]
    public function check(string $backupTargetId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $target = $this->access->load(BackupTarget::class, $backupTargetId);
        $b = Body::from($request);
        $readData = $b->optionalString('readData', 1, 10) ?? 'none';
        in_array($readData, ['none', 'subset', 'all'], true) || throw ProblemException::invalid('readData', 'none, subset or all');
        $subset = $b->optionalInt('subsetPercent', 1, 100) ?? 5;
        $this->audit->record($user->getEmail(), 'backup.repository.checked', $target->getName(), ['backupTargetId' => $target->getId(), 'readData' => $readData]);

        return $this->accepted($this->jobs->enqueue('backup_target.check', $user, $target->getName(), ['backupTargetId' => $target->getId(), 'readData' => $readData, 'subsetPercent' => $readData === 'subset' ? $subset : 0], null, ['type' => 'backup_target', 'id' => $target->getId()]));
    }

    #[Op('GET', '/storage/overview', 'getStorageOverview', 'backuptarget.read')]
    public function overview(Request $request): JsonResponse
    {
        $group = $request->query->get('groupBy', 'target');
        in_array($group, ['target', 'customer', 'project'], true) || throw ProblemException::invalid('groupBy', 'target, customer or project');
        $since = new \DateTimeImmutable('-30 days');
        $failures = [];
        $latest = [];
        foreach ($this->em->getRepository(BackupRun::class)->findBy([], ['startedAt' => 'DESC']) as $run) {
            $tid = $run->getTarget()->getId();
            if ($run->getStatus() === 'failed' && $run->getStartedAt() >= $since) {
                $failures[$tid] = ($failures[$tid] ?? 0) + 1;
            }
            $key = $run->getPolicy()->getId().'/'.$tid.'/'.($run->getEnvironment()?->getId() ?? '');
            if ($run->getStatus() === 'succeeded' && !isset($latest[$key])) {
                $latest[$key] = $run;
            }
        }
        $rows = [];
        if ($group === 'target') {
            foreach ($this->em->getRepository(BackupTarget::class)->findAll() as $t) {
                is_string($only = $request->query->get('targetId')) && $only !== $t->getId() && $only !== '' ? null : $rows[] = [
                    'groupType' => 'target', 'id' => $t->getId(), 'name' => $t->getName(), 'usedBytes' => (int) $t->getUsedBytes(), 'snapshotCount' => (int) $t->getSnapshotCount(),
                    'lastSuccessAt' => Wire::iso($t->getLastSuccessAt()), 'lastCheckAt' => Wire::iso($t->getLastCheckAt()), 'failures' => $failures[$t->getId()] ?? 0,
                    'status' => ($failures[$t->getId()] ?? 0) > 0 && $t->getStatus() === 'ok' ? 'failing' : $t->getStatus(), 'rule321' => null,
                ];
            }
        } else {
            $sums = [];
            foreach ($latest as $run) {
                if ($group === 'customer') {
                    $id = $run->getPolicy()->customerId();
                    $name = $id === '' ? '-' : ($this->em->find(Customer::class, $id)?->getName() ?? $id);
                } else {
                    $project = $run->getEnvironment()?->getProject();
                    $id = $project?->getId() ?? '';
                    $name = $project?->getName() ?? '-';
                }
                $s = &$sums[$id];
                $s ??= ['name' => $name, 'bytes' => 0, 'count' => 0, 'last' => null];
                $s['bytes'] += (int) $run->getTotalBytes();
                ++$s['count'];
                $s['last'] = max($s['last'], $run->getStartedAt());
                unset($s);
            }
            foreach ($sums as $id => $s) {
                is_string($only = $request->query->get('customerId')) && $group === 'customer' && $only !== (string) $id ? null : $rows[] = [
                    'groupType' => $group, 'id' => (string) $id, 'name' => $s['name'], 'usedBytes' => $s['bytes'], 'snapshotCount' => $s['count'], 'lastSuccessAt' => Wire::iso($s['last']), 'lastCheckAt' => null, 'failures' => 0, 'status' => 'ok', 'rule321' => null,
                ];
            }
        }
        if ($request->query->getBoolean('failingOnly')) {
            $rows = array_values(array_filter($rows, static fn (array $r) => $r['failures'] > 0 || in_array($r['status'], ['unreachable', 'degraded', 'failing'], true)));
        }
        $page = Page::from($request);
        $sort = $page->sortField(['usedBytes', 'lastSuccessAt', 'failures'], '-usedBytes');
        $field = ltrim($sort, '-');
        usort($rows, static fn (array $a, array $b) => str_starts_with($sort, '-') ? ($b[$field] <=> $a[$field]) : ($a[$field] <=> $b[$field]));
        $violations = 0;
        foreach ($this->em->getRepository(BackupPolicy::class)->findAll() as $policy) {
            $this->policies->rule321($policy)['satisfied'] || ++$violations;
        }

        return $this->json($page->slice($rows, static fn (array $r) => $r['name']) + ['totals' => [
            'usedBytes' => array_sum(array_column($rows, 'usedBytes')),
            'targets' => $this->em->getRepository(BackupTarget::class)->count([]),
            'failingTargets' => count(array_filter($rows, static fn (array $r) => $r['failures'] > 0 || $r['status'] === 'unreachable')),
            'policiesViolatingRule321' => $violations,
        ]]);
    }

    /** @return array<string, int> target id => number of policies that use it */
    private function usage(): array
    {
        $count = [];
        foreach ($this->em->getRepository(BackupPolicy::class)->findAll() as $policy) {
            foreach ($policy->getTargetIds() as $id) {
                $count[$id] = ($count[$id] ?? 0) + 1;
            }
        }

        return $count;
    }

    /**
     * The settings every create and update validates the same way; on update missing fields keep their stored value.
     *
     * @param array<string, array<string, string>> $credentials
     *
     * @return array<string, mixed>
     */
    private function options(Body $b, string $type, array $credentials, ?BackupTarget $current): array
    {
        $lock = $b->optionalString('objectLock', 1, 20) ?? $current?->getObjectLock() ?? 'none';
        in_array($lock, ['none', 'governance', 'compliance'], true) || throw ProblemException::invalid('objectLock', 'none, governance or compliance');
        $days = $b->has('lockDays') ? $b->optionalInt('lockDays', 1, 3650) : $current?->getLockDays();
        $lock !== 'none' && $days === null && throw ProblemException::invalid('lockDays', 'required with an object lock');
        $current !== null && $days !== null && $current->getLockDays() !== null && $days < $current->getLockDays() && throw new ProblemException(422, 'backup_target.lock_shorten');
        $executor = $b->optionalString('retentionExecutor', 1, 20) ?? $current?->getRetentionExecutor() ?? 'target_lifecycle';
        in_array($executor, ['target_lifecycle', 'restic_forget'], true) || throw ProblemException::invalid('retentionExecutor', 'target_lifecycle or restic_forget');
        $executor === 'restic_forget' && !isset($credentials['maintenance']) && throw ProblemException::invalid('credentials.maintenance', 'required for restic_forget');
        $usage = $b->optionalString('usage', 1, 20) ?? $current?->getUsage() ?? ($type === 'rclone' ? 'additional' : 'primary');
        in_array($usage, ['primary', 'additional'], true) || throw ProblemException::invalid('usage', 'primary or additional');
        $type === 'rclone' && $usage !== 'additional' && throw ProblemException::invalid('usage', 'rclone targets are additional only');
        $limits = $b->has('limits') ? $this->limits($b->object('limits')) : ($current?->getLimits() ?? []);
        $cost = $b->has('monthlyCostEstimate') ? $b->optionalObject('monthlyCostEstimate') : $current?->getMonthlyCostEstimate();

        return [
            'objectLock' => $lock, 'lockDays' => $lock === 'none' ? null : $days, 'retentionExecutor' => $executor, 'limits' => $limits, 'usage' => $usage, 'monthlyCostEstimate' => $cost,
            'customerSelectable' => $b->optionalBool('customerSelectable') ?? $current?->isCustomerSelectable() ?? false,
            'regionKey' => $b->has('regionKey') ? $b->optionalString('regionKey', 1, 200) : $current?->getRegionKey(),
            'acknowledgeDeleteRisk' => $b->optionalBool('acknowledgeDeleteRisk') ?? $current?->hasAcknowledgedDeleteRisk() ?? false,
        ];
    }

    /**
     * @param array<string, mixed> $raw
     *
     * @return array<string, int|null>
     */
    private function limits(array $raw): array
    {
        $out = [];
        foreach ($raw as $key => $value) {
            in_array($key, ['uploadKbps', 'downloadKbps', 'connections'], true) || throw ProblemException::invalid("limits.{$key}", 'unknown field');
            $value === null || (is_int($value) && $value >= ($key === 'connections' ? 1 : 64) && $value <= ($key === 'connections' ? 32 : 100000000)) || throw ProblemException::invalid("limits.{$key}", 'out of range');
            $out[$key] = $value;
        }

        return $out;
    }
}
