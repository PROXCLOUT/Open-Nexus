<?php

declare(strict_types=1);

namespace App\Policy;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Entity\Evidence;
use App\Entity\Node;
use App\Entity\Project;
use App\Entity\Quarantine;
use App\Entity\Subscription;
use App\Entity\User;
use App\Job\JobQueue;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Quarantine of projects, subscriptions and nodes (plan, then confirm), the release with comparison and decision, and the evidence list (metadata only). */
final class QuarantineController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly Quarantines $quarantines,
        private readonly JobQueue $jobs,
    ) {
    }

    #[Op('POST', '/projects/{projectId}/quarantine', 'quarantineProject', 'security.quarantine')]
    public function quarantineProject(string $projectId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->start($this->access->load(Project::class, $projectId), $request, $user);
    }

    #[Op('POST', '/subscriptions/{subscriptionId}/quarantine', 'quarantineSubscription', 'security.quarantine')]
    public function quarantineSubscription(string $subscriptionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->start($this->access->load(Subscription::class, $subscriptionId), $request, $user);
    }

    #[Op('POST', '/system/nodes/{nodeId}/quarantine', 'quarantineNode', 'security.quarantine')]
    public function quarantineNode(string $nodeId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->start($this->access->load(Node::class, $nodeId), $request, $user);
    }

    #[Op('POST', '/projects/{projectId}/quarantine/release', 'releaseProjectQuarantine', 'security.quarantine.release')]
    public function releaseProject(string $projectId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->release($this->access->load(Project::class, $projectId), $request, $user);
    }

    #[Op('POST', '/subscriptions/{subscriptionId}/quarantine/release', 'releaseSubscriptionQuarantine', 'security.quarantine.release')]
    public function releaseSubscription(string $subscriptionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->release($this->access->load(Subscription::class, $subscriptionId), $request, $user);
    }

    #[Op('POST', '/system/nodes/{nodeId}/quarantine/release', 'releaseNodeQuarantine', 'security.quarantine.release')]
    public function releaseNode(string $nodeId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->release($this->access->load(Node::class, $nodeId), $request, $user);
    }

    #[Op('GET', '/security/quarantines', 'listQuarantines', 'security.read')]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $items = array_filter($this->em->getRepository(Quarantine::class)->findAll(), fn (Quarantine $q) => $this->visible($q, $user));
        foreach (['status' => 'getStatus', 'scopeType' => 'getScopeType', 'subscriptionId' => 'getSubscriptionId', 'projectId' => 'getProjectId', 'nodeId' => 'getNodeId'] as $param => $getter) {
            if (is_string($value = $request->query->get($param)) && $value !== '') {
                $items = array_filter($items, static fn (Quarantine $q) => $q->{$getter}() === $value);
            }
        }
        $page = Page::from($request);
        $sort = $page->sortField(['startedAt'], '-startedAt');
        $items = array_values($items);
        usort($items, static fn (Quarantine $a, Quarantine $b) => str_starts_with($sort, '-') ? $b->toArray(0)['startedAt'] <=> $a->toArray(0)['startedAt'] : $a->toArray(0)['startedAt'] <=> $b->toArray(0)['startedAt']);

        return $this->json($page->slice(array_map(fn (Quarantine $q) => $this->view($q, $user), $items), static fn (array $q) => (string) ($q['scope']['name'] ?? '')));
    }

    #[Op('GET', '/security/quarantines/{quarantineId}', 'getQuarantine', 'security.read')]
    public function show(string $quarantineId, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json($this->view($this->load($quarantineId, $user), $user));
    }

    #[Op('POST', '/security/quarantines/{quarantineId}/decision', 'decideQuarantineRelease', 'security.quarantine.release')]
    public function decide(string $quarantineId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $quarantine = $this->load($quarantineId, $user);
        $body = Body::from($request);
        $approve = $body->optionalBool('approve') ?? throw ProblemException::invalid('approve', 'required');
        $this->quarantines->decide($quarantine, $user, $approve, $body->optionalString('comment', 1, 1000));

        return $this->json($this->view($quarantine, $user));
    }

    #[Op('GET', '/security/evidence', 'listEvidence', 'security.evidence.read')]
    public function evidence(Request $request): JsonResponse
    {
        $qb = $this->em->createQueryBuilder()->select('e')->from(Evidence::class, 'e');
        foreach (['quarantineId' => 'e.quarantineId', 'findingId' => 'e.findingId', 'subscriptionId' => 'e.subscriptionId', 'projectId' => 'e.projectId', 'type' => 'e.type'] as $param => $field) {
            if (is_string($value = $request->query->get($param)) && $value !== '') {
                $qb->andWhere("{$field} = :{$param}")->setParameter($param, $value);
            }
        }

        return $this->json(Page::from($request)->query($qb, 'e', ['e.type', 'e.cellId'], ['createdAt' => 'e.createdAt'], '-createdAt', static fn (Evidence $e) => $e->toArray()));
    }

    private function start(Project|Subscription|Node $scope, Request $request, User $user): JsonResponse
    {
        [$type, $id, $name] = $this->quarantines->describe($scope);
        $this->quarantines->active($type, $id) === null || throw ProblemException::conflict('quarantine.already_active');
        $body = Body::from($request);
        $reason = $body->string('reason', 5, 1000);
        $environmentIds = $scope instanceof Project ? $body->optionalList('environmentIds', 0, 50) : null;
        $evidence = $body->optionalObject('evidence') ?? [];
        $memory = ($evidence['memory'] ?? true) === true;
        $cells = count($this->quarantines->environmentsOf($scope, $environmentIds));

        return $this->planOrJob(
            $request,
            new Plan('quarantine.start', [
                ['plan.quarantine_network', ['name' => $name]], ['plan.quarantine_freeze', ['cells' => $cells]], $memory ? 'plan.quarantine_evidence_memory' : 'plan.quarantine_evidence',
                'plan.quarantine_tokens', 'plan.quarantine_secrets', 'plan.quarantine_finding',
            ], true),
            fn () => $this->jobs->enqueue('quarantine.start', $user, $name, ['scopeType' => $type, 'scopeId' => $id, 'reason' => $reason, 'memory' => $memory, 'environmentIds' => $environmentIds, 'userId' => $user->getId()], $scope instanceof Node ? null : $scope),
        );
    }

    private function release(Project|Subscription|Node $scope, Request $request, User $user): JsonResponse
    {
        [$type, $id, $name] = $this->quarantines->describe($scope);
        $quarantine = $this->quarantines->active($type, $id) ?? throw ProblemException::notFound('quarantine.not_found');
        $quarantine->getStatus() === 'active' || throw ProblemException::conflict('quarantine.not_active');
        $body = Body::from($request);
        $inPlace = $body->optionalBool('inPlace') ?? false;
        $backupId = $body->optionalString('backupId', 1, 26);
        $inPlace || $scope instanceof Node || $backupId !== null || throw ProblemException::invalid('backupId', 'required unless inPlace');
        $comment = $body->optionalString('comment', 1, 1000);

        return $this->planOrJob(
            $request,
            new Plan('quarantine.release', $scope instanceof Node
                ? [['plan.quarantine_release_baseline', ['name' => $name]], 'plan.quarantine_release_approval']
                : [$inPlace ? ['plan.quarantine_release_in_place', ['name' => $name]] : ['plan.quarantine_release_restore', ['name' => $name]], 'plan.quarantine_release_compare', 'plan.quarantine_release_approval']),
            fn () => $this->jobs->enqueue('quarantine.release', $user, $name, ['quarantineId' => $quarantine->getId(), 'backupId' => $backupId, 'inPlace' => $inPlace, 'comment' => $comment, 'userId' => $user->getId()], $scope instanceof Node ? null : $scope),
        );
    }

    private function load(string $id, User $user): Quarantine
    {
        $quarantine = $this->em->find(Quarantine::class, $id);

        return $quarantine !== null && $this->visible($quarantine, $user) ? $quarantine : throw ProblemException::notFound('quarantine.not_found');
    }

    private function visible(Quarantine $quarantine, User $user): bool
    {
        if ($user->isOperator()) {
            return true;
        }
        $subscription = $quarantine->getSubscriptionId() === null ? null : $this->em->find(Subscription::class, $quarantine->getSubscriptionId());

        return $subscription !== null && $user->grants()->canSee($subscription);
    }

    /** @return array<string, mixed> */
    private function view(Quarantine $quarantine, User $user): array
    {
        return $quarantine->toArray($this->em->getRepository(Evidence::class)->count(['quarantineId' => $quarantine->getId()]), !$user->operatorCan('security.evidence.read'));
    }
}
