<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\Project;
use App\Entity\Snapshot;
use App\Entity\User;
use App\Job\JobQueue;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class SnapshotController extends ApiController
{
    public function __construct(private readonly Access $access, private readonly JobQueue $jobs)
    {
    }

    #[Route('/projects/{projectId}/snapshots', methods: 'GET')]
    public function list(string $projectId): JsonResponse
    {
        $project = $this->access->load(Project::class, $projectId, 'snapshot.read');
        $snapshots = $project->getSnapshots()->toArray();
        usort($snapshots, static fn (Snapshot $a, Snapshot $b) => [$b->getCreatedAt(), $b->getId()] <=> [$a->getCreatedAt(), $a->getId()]);

        return $this->json(array_map(static fn (Snapshot $s) => $s->toArray(), $snapshots));
    }

    #[Route('/projects/{projectId}/snapshots', methods: 'POST')]
    public function create(string $projectId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $project = $this->access->load(Project::class, $projectId, 'snapshot.create');
        $label = Body::from($request)->optionalString('label', 1, 255) ?? 'manual '.date('Y-m-d H:i');

        return $this->accepted($this->jobs->enqueue('snapshot.create', $project, $user->getEmail(), $project->getSlug(), ['label' => $label]));
    }

    #[Route('/snapshots/{snapshotId}/restore', methods: 'POST')]
    public function restore(string $snapshotId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $snapshot = $this->access->load(Snapshot::class, $snapshotId, 'snapshot.restore');
        $project = $snapshot->getProject();
        $plan = new Plan('snapshot.restore', [
            'plan.snapshot_before',
            ['plan.restore_project', ['at' => $snapshot->toArray()['createdAt']]],
        ], destructive: true);

        return $this->planOrJob($request, $plan, fn () => $this->jobs->enqueue(
            'snapshot.restore', $project, $user->getEmail(), $project->getSlug(), ['snapshotId' => $snapshot->getId()],
        ));
    }
}
