<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\Deployment;
use App\Entity\Project;
use App\Entity\Runtime;
use App\Entity\Site;
use App\Entity\User;
use App\Job\JobQueue;
use App\Nexusd\NexusdClientInterface;
use App\Project\SiteCreator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class SiteController extends ApiController
{
    public function __construct(
        private readonly Access $access,
        private readonly SiteCreator $sites,
        private readonly JobQueue $jobs,
        private readonly NexusdClientInterface $nexusd,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('/projects/{projectId}/sites', methods: 'GET')]
    public function list(string $projectId): JsonResponse
    {
        $project = $this->access->load(Project::class, $projectId, 'site.read');

        return $this->json(array_map(static fn (Site $s) => $s->toArray(), $project->getSites()->toArray()));
    }

    #[Route('/projects/{projectId}/sites', methods: 'POST')]
    public function create(string $projectId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $project = $this->access->load(Project::class, $projectId, 'site.write');
        $body = Body::from($request);
        $gitUrl = $body->optionalString('gitUrl');
        if ($gitUrl !== null && !preg_match('#^(https|ssh)://#i', $gitUrl)) {
            throw ProblemException::invalid('gitUrl', 'scheme');
        }
        $site = $this->sites->create(
            $project,
            $user->getEmail(),
            $body->string('name', 1, 100),
            $body->enum('runtime', Runtime::class),
            $gitUrl,
            $body->optionalString('branch', 1, 100),
        );

        return $this->json($site->toArray(), 201);
    }

    #[Route('/sites/{siteId}', methods: 'GET')]
    public function show(string $siteId): JsonResponse
    {
        return $this->json($this->access->load(Site::class, $siteId, 'site.read')->toArray());
    }

    #[Route('/sites/{siteId}', methods: 'DELETE')]
    public function delete(string $siteId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $site = $this->access->load(Site::class, $siteId, 'site.delete');
        $plan = new Plan('site.delete', [
            ['plan.delete_site', ['name' => $site->getName()]],
        ], destructive: true);

        return $this->planOrJob($request, $plan, fn () => $this->jobs->enqueue(
            'site.delete', $site->getProject(), $user->getEmail(), $site->getName(), ['siteId' => $site->getId()],
        ));
    }

    #[Route('/sites/{siteId}/deployments', methods: 'GET')]
    public function deployments(string $siteId): JsonResponse
    {
        $site = $this->access->load(Site::class, $siteId, 'site.read');

        return $this->json(array_map(static fn (Deployment $d) => $d->toArray(), $site->getDeployments()->toArray()));
    }

    #[Route('/sites/{siteId}/deployments', methods: 'POST')]
    public function deploy(string $siteId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $site = $this->access->load(Site::class, $siteId, 'site.deploy');
        $this->assertIdle($site);

        $deployment = new Deployment($site, Body::from($request)->optionalString('ref'));
        $this->em->persist($deployment);
        $site->setStatus('deploying');
        $this->em->flush();

        return $this->accepted($this->jobs->enqueue(
            'site.deploy', $site->getProject(), $user->getEmail(), $site->getName(), ['deploymentId' => $deployment->getId()],
        ));
    }

    #[Route('/sites/{siteId}/rollback', methods: 'POST')]
    public function rollback(string $siteId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $site = $this->access->load(Site::class, $siteId, 'site.deploy');
        $deploymentId = Body::from($request)->string('deploymentId', 1, 26);
        $deployment = $this->em->find(Deployment::class, $deploymentId);
        if ($deployment === null || $deployment->getSite() !== $site) {
            throw ProblemException::notFound('deployment.not_found');
        }
        if ($site->getCurrentDeploymentId() === $deploymentId) {
            throw new ProblemException(409, 'deployment.is_current', ['id' => $deploymentId]);
        }
        if (array_filter($site->deploymentsAfter($deployment), static fn (Deployment $d) => $d->getSnapshotId() !== null) === []) {
            throw new ProblemException(409, 'deployment.no_snapshot', ['id' => $deploymentId]);
        }
        $this->assertIdle($site);

        $plan = new Plan('site.rollback', [
            'plan.snapshot_before',
            ['plan.rollback_site', ['at' => $deployment->toArray()['finishedAt'], 'revision' => $deployment->toArray()['revision']]],
        ], destructive: true);

        return $this->planOrJob($request, $plan, fn () => $this->jobs->enqueue(
            'site.rollback', $site->getProject(), $user->getEmail(), $site->getName(), ['deploymentId' => $deploymentId],
        ));
    }

    #[Route('/sites/{siteId}/logs', methods: 'GET')]
    public function logs(string $siteId, Request $request): JsonResponse
    {
        $site = $this->access->load(Site::class, $siteId, 'site.logs');
        $lines = min(1000, max(1, $request->query->getInt('lines', 200)));
        $result = $this->nexusd->call('workload.logs', ['cell' => $site->getProject()->getSlug(), 'lines' => $lines]);

        return $this->json($result['lines'] ?? []);
    }

    private function assertIdle(Site $site): void
    {
        foreach ($site->getDeployments() as $deployment) {
            if ($deployment->isActive()) {
                throw new ProblemException(409, 'deployment.in_progress', ['id' => $deployment->getId()]);
            }
        }
    }
}
