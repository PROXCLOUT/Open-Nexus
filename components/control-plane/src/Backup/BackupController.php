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
use App\Entity\Backup;
use App\Entity\Environment;
use App\Entity\Job;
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
        $impact = $this->impact->of($backup);

        return $this->planOrJob(
            $request,
            new Plan('backup.restore', ['plan.backup_before', ...RestoreImpact::steps($impact), ['plan.restore_backup', ['at' => Wire::iso($backup->getCreatedAt())]]], true, $impact),
            fn () => $this->job('backup.restore', $user, $backup),
        );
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
