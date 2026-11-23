<?php

declare(strict_types=1);

namespace App\Capacity;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\ProblemException;
use App\Entity\Node;
use App\Entity\Project;
use App\Entity\ServicePlan;
use App\Entity\Subscription;
use App\Node\Nodes;
use App\Plan\Limits;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/** Tag `Servers`: capacity of a node and the what-if preview (contracts/capacity.md). */
final class CapacityController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly Capacity $capacity,
        private readonly Nodes $nodes,
    ) {
    }

    #[Op('GET', '/system/nodes/{nodeId}/capacity', 'getNodeCapacity', 'system.read')]
    public function node(string $nodeId): JsonResponse
    {
        return $this->json($this->capacity->node($this->em->find(Node::class, $nodeId) ?? throw ProblemException::notFound('node.not_found')));
    }

    /**
     * The capability is the one of the change itself: `targetNodeId` → `project.move`, `limits`/`planId` on a project → `project.manage`,
     * on a subscription → `subscription.limits` / `subscription.update`, a new project → `project.create`, a new subscription → `subscription.create`.
     */
    #[Op('POST', '/capacity/preview', 'previewCapacity', 'subscription.limits | project.manage | project.move | subscription.create | project.create (je nach change)')]
    public function preview(Request $request): JsonResponse
    {
        $body = Body::from($request);
        $change = $body->object('change');
        $unknown = array_diff(array_keys($change), ['limits', 'planId', 'targetNodeId']);
        $unknown === [] || throw ProblemException::invalid('change.'.reset($unknown), 'unknown');
        $limits = isset($change['limits']) ? (is_array($change['limits']) ? Limits::parseOverrides($change['limits']) : throw ProblemException::invalid('change.limits', 'object')) : null;
        $plan = isset($change['planId']) ? ($this->em->find(ServicePlan::class, (string) $change['planId']) ?? throw ProblemException::notFound('plan.not_found')) : null;
        $target = isset($change['targetNodeId']) ? ($this->em->find(Node::class, (string) $change['targetNodeId']) ?? throw ProblemException::notFound('node.not_found')) : null;
        $subscriptionId = $body->optionalString('subscriptionId', 1, 26);
        $projectId = $body->optionalString('projectId', 1, 26);
        $nodeId = $body->optionalString('nodeId', 1, 26);

        $project = $projectId === null ? null : $this->access->load(Project::class, $projectId, match (true) {
            $target !== null => 'project.move',
            $limits !== null || $plan !== null => 'project.manage',
            default => 'project.manage',
        });
        $subscription = $project?->getSubscription();
        if ($subscriptionId !== null) {
            $capability = $limits !== null ? 'subscription.limits' : ($plan !== null ? 'subscription.update' : 'project.create');
            $subscription = $this->access->load(Subscription::class, $subscriptionId, $capability);
            $project === null || $project->subscriptionId() === $subscription->getId() || throw ProblemException::invalid('projectId', 'does not belong to the subscription');
        }
        if ($subscription === null) {
            $this->access->require(null, $plan !== null ? 'subscription.create' : 'system.read');
        }
        $operator = $this->access->grants()->operator;
        $explicit = $nodeId === null ? null : ($this->em->find(Node::class, $nodeId) ?? throw ProblemException::notFound('node.not_found'));
        $explicit === null || $operator || throw new ProblemException(403, 'auth.forbidden', ['capability' => 'system.read']);

        $node = $explicit ?? $target ?? $project?->getNode() ?? $this->nodes->place();
        $now = null;
        $after = null;
        $exclude = [];
        if ($project !== null) {
            // limits/plan of a project: the project alone; moving: the project leaves its node and arrives on the target
            $exclude = [$project->getId()];
            $now = $project->getNode()->getId() === $node->getId() ? $project->effectiveLimits() : null;
            $projectOverrides = $limits !== null && $subscriptionId === null ? $this->narrowed($subscription, $project, $limits, $plan) : null;
            $after = Capacity::limitsOf($project, $plan?->getLimits(), $subscriptionId !== null ? $limits : null, $projectOverrides);
        } elseif ($subscription !== null && ($limits !== null || $plan !== null)) {
            // limits or plan of a subscription: all its projects on the node
            $mine = array_values(array_filter($this->em->getRepository(Project::class)->findBy(['subscription' => $subscription, 'node' => $node])));
            $exclude = array_map(static fn (Project $p) => $p->getId(), $mine);
            $now = $this->sum(array_map(static fn (Project $p) => $p->effectiveLimits(), $mine));
            $after = $this->sum(array_map(static fn (Project $p) => Capacity::limitsOf($p, $plan?->getLimits(), $limits, null), $mine));
        } elseif ($subscription !== null) {
            $after = Limits::effective($subscription->getPlan()->getLimits(), $subscription->getLimitOverrides()); // a new project at the ceiling
        } elseif ($plan !== null) {
            $after = $plan->getLimits(); // a new subscription: its first project at the ceiling
        }

        return $this->json($this->capacity->preview($node, $now, $after, $operator, $operator && $request->query->getBoolean('breakdown'), $exclude));
    }

    /**
     * Overrides of a project after a change of its own limits: validated against the ceiling like the real change.
     *
     * @param array<string, int|float|null> $limits
     *
     * @return array<string, int|float|null>
     */
    private function narrowed(?Subscription $subscription, Project $project, array $limits, ?ServicePlan $plan): array
    {
        $ceiling = Limits::effective($plan?->getLimits() ?? $subscription->getPlan()->getLimits(), $subscription->getLimitOverrides());
        Limits::narrow($ceiling, $limits);

        return $limits;
    }

    /**
     * @param list<array<string, int|float>> $all
     *
     * @return array<string, int|float>
     */
    private function sum(array $all): array
    {
        $sum = [];
        foreach ($all as $limits) {
            foreach (Capacity::RESOURCES as [$key]) {
                $sum[$key] = ($sum[$key] ?? 0) + ($limits[$key] ?? 0);
            }
        }

        return $sum;
    }
}
