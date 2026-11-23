<?php

declare(strict_types=1);

namespace App\Backup;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Entity\Backup;
use App\Entity\Job;
use App\Entity\Subscription;
use App\Entity\User;
use App\Entity\Wire;
use App\Job\JobQueue;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class BackupController extends ApiController
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Access $access, private readonly JobQueue $jobs)
    {
    }

    #[Op('GET', '/subscriptions/{subscriptionId}/backups', 'listBackups', 'backup.read')]
    public function list(string $subscriptionId, Request $request): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $qb = $this->em->createQueryBuilder()->select('b')->from(Backup::class, 'b')->where('b.subscription = :s')->setParameter('s', $subscription);
        if (is_string($kind = $request->query->get('kind'))) {
            $qb->andWhere('b.kind = :kind')->setParameter('kind', $kind);
        }

        return $this->json(Page::from($request)->query($qb, 'b', ['b.label'], ['createdAt' => 'b.createdAt', 'sizeBytes' => 'b.sizeBytes'], '-createdAt', static fn (Backup $b) => $b->toArray()));
    }

    #[Op('POST', '/subscriptions/{subscriptionId}/backups', 'createBackup', 'backup.manage')]
    public function create(string $subscriptionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $subscription->isActive() || $subscription->isSuspended() || throw ProblemException::conflict('subscription.not_ready');
        $this->em->getRepository(Backup::class)->count(['subscription' => $subscription, 'status' => 'creating']) > 0 && throw ProblemException::conflict('backup.in_progress');
        $label = Body::from($request)->optionalString('label', 1, 80) ?? 'manual '.date('Y-m-d H:i');

        $backup = new Backup($subscription, $label, 'manual');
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
            $others = array_filter($this->em->getRepository(Backup::class)->findBy(['subscription' => $backup->getSubscription()]), static fn (Backup $b) => $b->getId() !== $backup->getId() && $b->isRestoreProven());
            $others === [] && throw ProblemException::conflict('backup.last_verified');
        }

        return $this->planOrJob($request, new Plan('backup.delete', [['plan.delete_backup', ['label' => $backup->getLabel()]]], true), fn () => $this->job('backup.delete', $user, $backup));
    }

    #[Op('POST', '/backups/{backupId}/restore', 'restoreBackup', 'backup.manage')]
    public function restore(string $backupId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $backup = $this->access->load(Backup::class, $backupId);
        $backup->isReady() || throw ProblemException::conflict('backup.not_ready');
        $backup->getSubscription()->isActive() || $backup->getSubscription()->isSuspended() || throw ProblemException::conflict('subscription.not_ready');

        return $this->planOrJob(
            $request,
            new Plan('backup.restore', ['plan.backup_before', ['plan.restore_backup', ['at' => Wire::iso($backup->getCreatedAt())]]], true),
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

    private function job(string $type, User $user, Backup $backup): Job
    {
        return $this->jobs->enqueue($type, $user, $backup->getSubscription()->getSlug(), ['backupId' => $backup->getId()], $backup, ['type' => 'backup', 'id' => $backup->getId()]);
    }
}
