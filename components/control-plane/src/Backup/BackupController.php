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
use App\Auth\Approvals;
use App\Audit\Audit;
use App\Entity\Backup;
use App\Entity\BackupRun;
use App\Entity\BackupTarget;
use App\Entity\Environment;
use App\Entity\Job;
use App\Entity\Service;
use App\Entity\User;
use App\Entity\Wire;
use App\Job\JobQueue;
use App\Project\Environments;
use App\Security\Access;
use App\Security\Visibility;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class BackupController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly JobQueue $jobs,
        private readonly Approvals $approvals,
        private readonly RestoreImpact $impact,
        private readonly Audit $audit,
    ) {
    }

    #[Op('GET', '/backups', 'listBackups', 'backup.read')]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $qb = Visibility::environments($this->em->createQueryBuilder()->select('b')->from(Backup::class, 'b')->join('b.environment', 'e'), 'e', $user);
        Filters::apply($qb, $request, Filters::scope('e') + ['kind' => 'b.kind', 'consistency' => 'b.consistency', 'serviceId' => 'b.serviceId']);

        return $this->json(Page::from($request)->query($qb, 'b', ['b.label'], ['createdAt' => 'b.createdAt', 'sizeBytes' => 'b.sizeBytes'], '-createdAt', static fn (Backup $b) => $b->toArray()));
    }

    #[Op('POST', '/environments/{environmentId}/backups', 'createBackup', 'backup.manage')]
    public function create(string $environmentId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        Environments::assertUsable($environment);
        $this->em->getRepository(Backup::class)->count(['environment' => $environment, 'status' => 'creating']) > 0 && throw ProblemException::conflict('backup.in_progress');
        $label = Body::from($request)->optionalString('label', 1, 80) ?? 'manual '.date('Y-m-d H:i');

        $backup = new Backup($environment, $label, 'manual');
        $this->em->persist($backup);
        $this->em->flush();

        return $this->accepted($this->job('backup.create', $user, $backup));
    }

    #[Op('GET', '/backups/{backupId}', 'getBackup', 'backup.read')]
    public function show(string $backupId): JsonResponse
    {
        return $this->json($this->access->load(Backup::class, $backupId)->toArray());
    }

    #[Op('DELETE', '/backups/{backupId}', 'deleteBackup', 'backup.manage')]
    public function delete(string $backupId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $backup = $this->access->load(Backup::class, $backupId);
        $backup->getStatus() === 'creating' && throw ProblemException::conflict('backup.in_progress');
        if ($backup->isRestoreProven()) { // the last proven backup is the one thing a restore can rely on
            $others = array_filter($this->em->getRepository(Backup::class)->findBy(['environment' => $backup->getEnvironment()]), static fn (Backup $b) => $b->getId() !== $backup->getId() && $b->isRestoreProven());
            $others === [] && throw ProblemException::conflict('backup.last_verified');
        }

        return $this->planOrJob(
            $request,
            new Plan('backup.delete', [['plan.delete_backup', ['label' => $backup->getLabel()]], 'plan.second_signature'], true),
            fn () => $this->job('backup.delete', $user, $backup, ['approval' => $backup->getNexusdId() === null ? null : $this->approvals->envelope(Body::from($request), $user, 'snapshot.delete', $backup->getEnvironment()->cellId().'/'.$backup->getNexusdId())]),
        );
    }

    #[Op('POST', '/backups/{backupId}/restore', 'restoreBackup', 'backup.manage')]
    public function restore(string $backupId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $backup = $this->access->load(Backup::class, $backupId);
        $backup->isReady() || throw ProblemException::conflict('backup.not_ready');
        Environments::assertUsable($backup->getEnvironment(), true);
        $b = Body::from($request);
        $mode = $b->optionalString('mode', 1, 20) ?? 'in_place';
        in_array($mode, ['in_place', 'new_environment', 'files', 'databases'], true) || throw ProblemException::invalid('mode', 'one of: in_place, new_environment, files, databases');
        $source = $this->source($backup, $b->optionalString('sourceTargetId', 1, 26));
        ($mode === 'files' || $mode === 'databases') && $source === null && throw new ProblemException(422, 'backup.restore_source_required');
        $paths = $mode === 'files' ? $this->paths($b->optionalList('paths', 1, 500)) : [];
        $serviceIds = $mode === 'databases' ? $this->databases($backup, $b->optionalList('serviceIds', 0, 50) ?? []) : [];
        $name = $mode === 'new_environment' ? $b->string('targetEnvironmentName', 2, 60) : null;
        $project = $backup->getEnvironment()->getProject();
        if ($name !== null) {
            $others = $this->em->createQuery('SELECT COUNT(e.id) FROM '.Environment::class." e WHERE e.project = :p AND e.kind <> 'production' AND e.status NOT IN ('pending_deletion', 'deleting')")->setParameter('p', $project)->getSingleScalarResult();
            $others >= $project->effectiveLimits()['maxEnvironmentsPerProject'] && throw ProblemException::conflict('limit.exceeded', ['limit' => 'maxEnvironmentsPerProject', 'max' => $project->effectiveLimits()['maxEnvironmentsPerProject']]);
        }
        $impact = $mode === 'in_place' ? $this->impact->of($backup) : null;
        $at = ['at' => Wire::iso($backup->getCreatedAt())];
        $steps = match ($mode) {
            'new_environment' => [['plan.restore_new_environment', ['name' => (string) $name, 'at' => $at['at']]], 'plan.secrets_not_copied'],
            'files' => ['plan.backup_before', ['plan.restore_files', ['count' => count($paths), 'at' => $at['at']]]],
            'databases' => ['plan.backup_before', ['plan.restore_databases', ['count' => count($serviceIds), 'at' => $at['at']]]],
            default => ['plan.backup_before', ...RestoreImpact::steps($impact), ['plan.restore_backup', $at]],
        };

        return $this->planOrJob(
            $request,
            new Plan('backup.restore', $steps, $mode !== 'new_environment', $impact),
            function () use ($backup, $user, $b, $mode, $source, $paths, $serviceIds, $name, $project) {
                $payload = ['mode' => $mode, 'sourceTargetId' => $source?->getId(), 'paths' => $paths, 'serviceIds' => $serviceIds, 'overwrite' => $b->optionalBool('overwrite') ?? false];
                if ($name !== null) {
                    $environment = new Environment($project, 'staging', $name, null, $backup->getEnvironment()->getId());
                    $this->em->persist($environment);
                    $this->em->flush();
                    $payload['newEnvironmentId'] = $environment->getId();
                }
                $this->audit->recordIds($user->getEmail(), 'backup.restore.requested', $backup->getId(), ['mode' => $mode, 'paths' => count($paths)], $backup->customerId(), $backup->subscriptionId(), $backup->projectId());

                return $this->job('backup.restore', $user, $backup, $payload);
            },
        );
    }

    /** The target a restore reads from: it must hold a restic run of this backup. */
    private function source(Backup $backup, ?string $id): ?BackupTarget
    {
        if ($id === null) {
            return null;
        }
        $target = $this->em->find(BackupTarget::class, $id) ?? throw ProblemException::invalid('sourceTargetId', 'unknown target');
        $this->em->getRepository(BackupRun::class)->count(['backup' => $backup, 'target' => $target, 'status' => 'succeeded']) > 0 || throw ProblemException::conflict('backup.source_not_available');

        return $target;
    }

    /**
     * @param list<mixed>|null $raw
     *
     * @return list<string>
     */
    private function paths(?array $raw): array
    {
        $raw !== null && $raw !== [] || throw ProblemException::invalid('paths', 'at least one path');
        foreach ($raw as $path) {
            is_string($path) && $path !== '' && $path[0] === '/' && strlen($path) <= 1024 && !str_contains($path, '..') && !str_contains($path, "\0") || throw ProblemException::invalid('paths', 'absolute paths without ".."');
        }

        return array_values(array_unique($raw));
    }

    /**
     * @param list<mixed> $ids empty = all databases of the environment
     *
     * @return list<string> service ids
     */
    private function databases(Backup $backup, array $ids): array
    {
        $found = [];
        foreach ($this->em->getRepository(Service::class)->findBy(['environment' => $backup->getEnvironment()]) as $service) {
            $service->isDatabase() && ($ids === [] || in_array($service->getId(), $ids, true)) && $found[] = $service->getId();
        }
        $found === [] && throw ProblemException::invalid('serviceIds', 'no database service');
        $ids !== [] && count($found) !== count(array_unique($ids)) && throw ProblemException::invalid('serviceIds', 'only database services of this environment');

        return $found;
    }

    #[Op('POST', '/backups/{backupId}/restore-test', 'testBackupRestore', 'backup.manage')]
    public function test(string $backupId, #[CurrentUser] User $user): JsonResponse
    {
        $backup = $this->access->load(Backup::class, $backupId);
        $backup->isReady() || throw ProblemException::conflict('backup.not_ready');

        return $this->accepted($this->job('backup.restore_test', $user, $backup));
    }

    /** @param array<string, mixed> $payload */
    private function job(string $type, User $user, Backup $backup, array $payload = []): Job
    {
        return $this->jobs->enqueue($type, $user, $backup->getEnvironment()->cellId(), ['backupId' => $backup->getId()] + $payload, $backup, ['type' => 'backup', 'id' => $backup->getId()]);
    }
}
