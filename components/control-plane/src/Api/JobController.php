<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\Job;
use App\Entity\Project;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class JobController extends ApiController
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Access $access)
    {
    }

    #[Route('/jobs', methods: 'GET')]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $projectId = $request->query->get('projectId');
        if (is_string($projectId)) {
            $this->access->load(Project::class, $projectId, 'project.read');
            $ids = [$projectId];
        } else {
            $ids = array_map(static fn (Project $p) => $p->getId(), $user->projects());
        }

        $query = $this->em->createQueryBuilder()->select('j')->from(Job::class, 'j')
            ->where('j.projectId IN (:ids)'.(!is_string($projectId) && $user->isGranted('system.read') ? ' OR j.projectId IS NULL' : ''))
            ->setParameter('ids', $ids ?: [''])
            ->orderBy('j.createdAt', 'DESC')->addOrderBy('j.id', 'DESC')
            ->setMaxResults(100);

        return $this->json(array_map(static fn (Job $j) => $j->toArray(), $query->getQuery()->getResult()));
    }

    #[Route('/jobs/{jobId}', methods: 'GET')]
    public function show(string $jobId, #[CurrentUser] User $user): JsonResponse
    {
        $job = $this->em->find(Job::class, $jobId);
        $project = $job?->getProjectId() === null ? null : $this->em->find(Project::class, $job->getProjectId());
        $visible = $job !== null && $user->isGranted($project === null ? 'system.read' : 'project.read', $project);

        return $visible ? $this->json($job->toArray()) : throw ProblemException::notFound('job.not_found');
    }
}
