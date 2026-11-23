<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\Isolation;
use App\Entity\Project;
use App\Entity\User;
use App\Job\JobQueue;
use App\Project\ProjectCreator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class ProjectController extends ApiController
{
    public function __construct(
        private readonly Access $access,
        private readonly ProjectCreator $creator,
        private readonly JobQueue $jobs,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('/projects', methods: 'GET')]
    public function list(#[CurrentUser] User $user): JsonResponse
    {
        return $this->json(array_map(
            static fn (Project $p) => $p->toArray($user->roleIn($p)),
            $user->projects(),
        ));
    }

    #[Route('/projects', methods: 'POST')]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $body = Body::from($request);
        $project = $this->creator->create(
            $user,
            $body->string('name', 2, 60),
            $body->optionalEnum('isolation', Isolation::class) ?? Isolation::Standard,
        );

        return $this->json($project->toArray($user->roleIn($project)), 201);
    }

    #[Route('/projects/{id}', methods: 'GET')]
    public function show(string $id, #[CurrentUser] User $user): JsonResponse
    {
        $project = $this->access->load(Project::class, $id, 'project.read');

        return $this->json($project->toArray($user->roleIn($project)));
    }

    #[Route('/projects/{id}', methods: 'DELETE')]
    public function delete(string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $project = $this->access->load(Project::class, $id, 'project.delete');
        $plan = new Plan('project.delete', [
            ['plan.delete_project', ['name' => $project->getName()]],
        ], destructive: true);

        return $this->planOrJob($request, $plan, function () use ($project, $user) {
            $project->setStatus('deleting');
            $this->em->flush();

            return $this->jobs->enqueue('project.delete', $project, $user->getEmail(), $project->getSlug());
        });
    }
}
