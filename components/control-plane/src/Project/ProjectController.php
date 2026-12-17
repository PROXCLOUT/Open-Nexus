<?php

declare(strict_types=1);

namespace App\Project;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Filters;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Auth\Approvals;
use App\Capacity\Capacity;
use App\Entity\Environment;
use App\Entity\Isolation;
use App\Entity\Job;
use App\Entity\Node;
use App\Entity\Project;
use App\Entity\Subscription;
use App\Entity\User;
use App\Job\JobQueue;
use App\Nexusd\NexusdException;
use App\Node\Nodes;
use App\Plan\Limits;
use App\Security\Access;
use App\Security\PurgeNow;
use App\Security\Visibility;
use App\Subscription\Usage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Projects: the isolation boundary with a node, limits narrower than the subscription's, a deletion with grace period, moving. */
final class ProjectController extends ApiController
{
    /** Capability families shown in `permissions` of a project */
    public const PERMISSION_PREFIXES = ['project.', 'extension.', 'service.', 'domain.', 'backup.'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly Projects $projects,
        private readonly Usage $usage,
        private readonly JobQueue $jobs,
        private readonly CellLifecycle $lifecycle,
        private readonly Audit $audit,
        private readonly Approvals $approvals,
        private readonly PurgeNowPlan $purgePlan,
        private readonly Capacity $capacity,
        private readonly Nodes $nodes,
        private readonly \App\System\SingleOwner $singleOwner,
        private readonly \App\Domain\ServerDomains $serverDomains,
    ) {
    }

    #[Op('GET', '/projects', 'listProjects', 'project.read')]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json($this->page($request, Visibility::projects($this->query(), 'p', $user)));
    }

    #[Op('GET', '/subscriptions/{subscriptionId}/projects', 'listSubscriptionProjects', 'project.read')]
    public function listForSubscription(string $subscriptionId, Request $request): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);

        return $this->json($this->page($request, $this->query()->join('p.subscription', 'vis_s')->andWhere('p.subscription = :sub')->setParameter('sub', $subscription)));
    }

    #[Op('POST', '/subscriptions/{subscriptionId}/projects', 'createProject', 'project.create')]
    public function create(string $subscriptionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->createIn($this->access->load(Subscription::class, $subscriptionId), $request, $user, false);
    }

    /** Single-owner mode: the project goes straight into the internal subscription of the owner (no subscription to pick). */
    #[Op('POST', '/projects', 'createOwnerProject', 'project.create')]
    public function createOwned(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->singleOwner->subscription($user);

        return $this->createIn($this->access->load(Subscription::class, $subscription->getId()), $request, $user, true);
    }

    private function createIn(Subscription $subscription, Request $request, User $user, bool $owned): JsonResponse
    {
        $body = Body::from($request);
        $node = null;
        if ($body->has('nodeId')) {
            $this->access->require(null, 'subscription.limits'); // placement is the operator's decision
            $node = $this->em->find(Node::class, $body->string('nodeId', 1, 26)) ?? throw ProblemException::notFound('node.not_found');
        }

        $overrides = Limits::parseOverrides($body->optionalObject('limitOverrides') ?? []);
        $owned && $overrides = $this->singleOwner->defaultOverrides($overrides);
        $this->capacity->assertRoom([['node' => $node ?? $this->nodes->place(), 'before' => null, 'after' => $this->limitsOfNew($subscription, $overrides), 'subscription' => $subscription]]);

        return $this->accepted($this->projects->create(
            $subscription,
            $body->string('name', 2, 60),
            $body->optionalString('slug', 2, 41),
            $node,
            $body->optionalEnum('isolation', Isolation::class),
            $overrides,
            $user,
        ));
    }

    #[Op('GET', '/projects/{projectId}', 'getProject', 'project.read')]
    public function show(string $projectId): JsonResponse
    {
        return $this->json($this->view($this->access->load(Project::class, $projectId)));
    }

    #[Op('PATCH', '/projects/{projectId}', 'updateProject', 'project.manage')]
    public function update(string $projectId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $project = $this->access->load(Project::class, $projectId);
        $project->isPendingDeletion() && throw ProblemException::conflict('project.not_ready');
        $body = Body::from($request);
        $slug = $body->optionalString('slug', 2, 41) ?? $project->getSlug();
        if ($slug !== $project->getSlug()) {
            preg_match(Projects::SLUG_PATTERN, $slug) === 1 || throw ProblemException::invalid('slug', Projects::SLUG_PATTERN);
            $this->serverDomains->assertSlugAllowed($slug);
            $this->em->getRepository(Project::class)->findOneBy(['subscription' => $project->getSubscription(), 'slug' => $slug]) !== null && throw ProblemException::conflict('project.exists');
        }
        $overrides = $body->has('limitOverrides') ? Limits::parseOverrides($body->object('limitOverrides')) : $project->getLimitOverrides();
        Limits::narrow($project->getSubscription()->effectiveLimits(), $overrides);

        $limitsChanged = $overrides != $project->getLimitOverrides();
        $limitsChanged && $this->capacity->assertRoom([['node' => $project->getNode(), 'before' => $project->effectiveLimits(), 'after' => Capacity::limitsOf($project, null, null, $overrides), 'project' => $project, 'subscription' => $project->getSubscription()]]);
        $project->update($body->optionalString('name', 2, 60) ?? $project->getName(), $slug, $body->optionalEnum('isolation', Isolation::class) ?? $project->getIsolation(), $overrides);
        $this->audit->record($user->getEmail(), 'project.update', $project->getSlug(), ['projectId' => $project->getId()], $project->getSubscription());
        $this->em->flush();
        $limitsChanged && $this->jobs->enqueue('project.apply_limits', $user, $project->getSlug(), ['projectId' => $project->getId()], $project, ['type' => 'project', 'id' => $project->getId()]);

        return $this->json($this->view($project));
    }

    #[Op('DELETE', '/projects/{projectId}', 'deleteProject', 'project.delete')]
    public function delete(string $projectId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $project = $this->access->load(Project::class, $projectId);
        $project->isPendingDeletion() && throw ProblemException::conflict('project.not_ready');
        in_array($project->getStatus(), ['provisioning', 'deleting'], true) && throw ProblemException::conflict('project.not_ready');
        $services = $this->em->createQuery('SELECT COUNT(s.id) FROM '.\App\Entity\Service::class.' s JOIN s.environment e WHERE e.project = :p')->setParameter('p', $project)->getSingleScalarResult();
        $purgeAfter = (new \DateTimeImmutable('+'.Project::GRACE_DAYS.' days'))->format('Y-m-d\TH:i:s\Z');

        return $this->planOrJob(
            $request,
            new Plan('project.delete', [['plan.delete_project', ['name' => $project->getName()]], ['plan.stop_all_services', ['count' => (int) $services]], ['plan.mark_deleted', ['purgeAfter' => $purgeAfter]]], true),
            fn () => $this->job('project.delete', $user, $project),
        );
    }

    #[Op('POST', '/projects/{projectId}/undelete', 'undeleteProject', 'project.delete')]
    public function undelete(string $projectId, #[CurrentUser] User $user): JsonResponse
    {
        $project = $this->access->load(Project::class, $projectId);
        $project->isPendingDeletion() || throw ProblemException::conflict('project.not_pending_deletion');
        $project->getSubscription()->getStatus() === 'deleting' && throw ProblemException::conflict('subscription.not_ready');
        $this->lifecycle->undelete($project);
        $this->audit->record($user->getEmail(), 'project.undelete', $project->getSlug(), ['projectId' => $project->getId()], $project->getSubscription());
        $this->em->flush();

        return $this->json($this->view($project));
    }

    #[Op('POST', '/projects/{projectId}/purge', 'purgeProject', 'project.delete')]
    public function purge(string $projectId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $project = $this->access->load(Project::class, $projectId);
        $project->isPendingDeletion() || throw ProblemException::conflict('project.not_pending_deletion');
        ($project->getPurgeAfter() ?? new \DateTimeImmutable()) > new \DateTimeImmutable() && throw ProblemException::conflict('project.grace_period_active');
        $cells = count($this->lifecycle->environments($project, ['pending_deletion']));

        return $this->planOrJob(
            $request,
            new Plan('project.purge', [['plan.purge_project', ['name' => $project->getName()]], $cells > 1 ? ['plan.second_signature_per_cell', ['cells' => $cells]] : 'plan.second_signature'], true),
            fn () => $this->job('project.purge', $user, $project, ['approvals' => $this->approvals->forCells(Body::from($request), $user, array_map(static fn (Environment $e) => $e->cellId(), $this->lifecycle->environments($project, ['pending_deletion'])))]),
        );
    }

    /** "Endgültig löschen" (operator, `system.purge`): every cell of the project goes at once, without the retention period; one second signature per cell over `cell.purge_now`. */
    #[Op('POST', '/projects/{projectId}/purge-now', 'purgeProjectNow', PurgeNow::CAPABILITY)]
    public function purgeNow(string $projectId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $project = $this->access->load(Project::class, $projectId);
        in_array($project->getStatus(), ['provisioning', 'deleting'], true) && throw ProblemException::conflict('project.not_ready');
        $body = Body::from($request);
        $reason = PurgeNow::reason($body);
        PurgeNow::assertName($body, $project->getName());

        return $this->planOrJob(
            $request,
            new Plan('project.purge_now', $this->purgePlan->steps([$project], $reason, 'project', $project->getName()), true),
            fn () => $this->job('project.purge_now', $user, $project, ['reason' => $reason, 'approvals' => $this->approvals->forCells($body, $user, array_map(static fn (Environment $e) => $e->cellId(), $this->purgePlan->cells($project)), 'cell.purge_now')]),
        );
    }

    #[Op('POST', '/projects/{projectId}/move', 'moveProject', 'project.move')]
    public function move(string $projectId, Request $request, #[CurrentUser] User $user, Nodes $nodes): JsonResponse
    {
        $project = $this->access->load(Project::class, $projectId);
        $target = $this->em->find(Node::class, Body::from($request)->string('nodeId', 1, 26)) ?? throw ProblemException::notFound('node.not_found');
        $target->getId() === $project->getNode()->getId() && throw ProblemException::conflict('project.same_node');
        $project->isActive() || $project->isSuspended() || throw ProblemException::conflict('project.not_ready');
        $nodes->assertPlaceable($target);
        $changes = [['node' => $target, 'before' => null, 'after' => $project->effectiveLimits(), 'project' => $project, 'subscription' => $project->getSubscription()]];
        $this->capacity->assertRoom($changes);

        return $this->planOrJob(
            $request,
            new Plan('project.move', ['plan.backup_before', ['plan.move_project', ['name' => $project->getName(), 'from' => $project->getNode()->getName(), 'to' => $target->getName()]], 'plan.downtime_short', ...$this->capacity->planSteps($changes)]),
            fn () => $this->job('project.move', $user, $project, ['nodeId' => $target->getId(), 'fromNodeId' => $project->getNode()->getId()]),
        );
    }

    #[Op('GET', '/projects/{projectId}/egress', 'getProjectEgress', 'project.read')]
    public function egress(string $projectId): JsonResponse
    {
        return $this->json(Egress::view($this->access->load(Project::class, $projectId)));
    }

    #[Op('PUT', '/projects/{projectId}/egress', 'setProjectEgress', 'project.manage')]
    public function setEgress(string $projectId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $project = $this->access->load(Project::class, $projectId);
        $rule = Egress::parse(Body::from($request), false);
        Egress::assertNarrower($rule['mode'], $rule['allow'], null);
        $project->setEgress($rule['mode'], $rule['allow'], $user->getEmail());
        $this->audit->record($user->getEmail(), 'project.egress', $project->getSlug(), ['projectId' => $project->getId(), 'mode' => $rule['mode']], $project->getSubscription());
        $this->applyEgress($project);
        $this->em->flush();

        return $this->json(Egress::view($project));
    }

    /** Puts the effective rule on every live cell of the project that does not carry an own rule. */
    private function applyEgress(Project $project): void
    {
        foreach ($this->lifecycle->environments($project, ['active', 'suspended', 'stopped']) as $environment) {
            $environment->getEgress() === null && $this->tryApply($environment);
        }
    }

    private function tryApply(Environment $environment): void
    {
        try {
            $this->lifecycle->applyEgress($environment);
        } catch (NexusdException $e) {
            throw new ProblemException($e->httpStatus === 400 ? 422 : 503, $e->httpStatus === 400 ? $e->errorCode : 'nexusd.unavailable');
        }
    }

    /** @param array<string, mixed> $payload */
    private function job(string $type, User $user, Project $project, array $payload = []): Job
    {
        return $this->jobs->enqueue($type, $user, $project->getSlug(), ['projectId' => $project->getId()] + $payload, $project, ['type' => 'project', 'id' => $project->getId()]);
    }

    /** @return array<string, mixed> */
    private function view(Project $project): array
    {
        return $project->toArray($this->usage->forApi($project), $this->access->permissions($project, self::PERMISSION_PREFIXES), $this->usage->environmentCount($project));
    }

    private function query(): \Doctrine\ORM\QueryBuilder
    {
        return $this->em->createQueryBuilder()->select('p')->from(Project::class, 'p');
    }

    /** @return array{items: list<mixed>, total: int, page: int, perPage: int} */
    private function page(Request $request, \Doctrine\ORM\QueryBuilder $qb): array
    {
        Filters::apply($qb, $request, ['customerId' => 'IDENTITY(vis_s.customer)', 'subscriptionId' => 'vis_s.id', 'nodeId' => 'IDENTITY(p.node)', 'status' => 'p.status']);

        return Page::from($request)->query($qb, 'p', ['p.name', 'p.slug'], ['name' => 'p.name', 'createdAt' => 'p.createdAt', 'status' => 'p.status'], 'name', $this->view(...));
    }

    /**
     * What a new project of the subscription holds: the ceiling, narrowed by its own overrides.
     *
     * @param array<string, int|float|null> $overrides
     *
     * @return array<string, int|float>
     */
    private function limitsOfNew(Subscription $subscription, array $overrides): array
    {
        $effective = Limits::effective($subscription->effectiveLimits(), $overrides);
        $out = [];
        foreach (Capacity::RESOURCES as [$key]) {
            $out[$key] = $effective[$key];
        }

        return $out;
    }
}
