<?php

declare(strict_types=1);

namespace App\Policy;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Finding;
use App\Entity\Subscription;
use App\Entity\User;
use App\Job\JobQueue;
use App\Security\Access;
use App\Security\Visibility;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Findings: list and filter, acknowledge, resolve, guided remediation (plan, then confirm). Customers see their own, in simple words, without internal evidence. */
final class FindingsController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly Findings $findings,
        private readonly JobQueue $jobs,
        private readonly Audit $audit,
    ) {
    }

    #[Op('GET', '/security/findings', 'listSecurityFindings', 'security.read')]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $items = array_filter($this->em->getRepository(Finding::class)->findAll(), fn (Finding $f) => $this->visible($f, $user));
        foreach (['layer' => 'layer', 'severity' => 'severity', 'status' => 'status', 'ruleId' => 'ruleId'] as $param => $field) {
            if (is_string($value = $request->query->get($param)) && $value !== '') {
                $items = array_filter($items, static fn (Finding $f) => $f->toArray()[$field] === $value);
            }
        }
        foreach (['customerId', 'subscriptionId', 'projectId', 'environmentId', 'nodeId'] as $param) {
            if (is_string($value = $request->query->get($param)) && $value !== '') {
                $items = array_filter($items, static fn (Finding $f) => ($f->getScope()[$param] ?? null) === $value);
            }
        }
        if (($exploited = $request->query->get('exploited')) !== null && $exploited !== '') {
            $items = array_filter($items, static fn (Finding $f) => $f->isExploited() === filter_var($exploited, FILTER_VALIDATE_BOOL));
        }
        $page = Page::from($request);
        $sort = $page->sortField(['severity', 'lastSeenAt', 'dueAt', 'createdAt'], '-lastSeenAt');
        $field = ltrim($sort, '-');
        $rank = ['critical' => 3, 'warning' => 2, 'info' => 1];
        $key = static fn (Finding $f) => $field === 'severity' ? $rank[$f->getSeverity()] : (string) $f->toArray()[$field];
        $items = array_values($items);
        usort($items, static fn (Finding $a, Finding $b) => str_starts_with($sort, '-') ? $key($b) <=> $key($a) : $key($a) <=> $key($b));
        $simple = !$user->isOperator();

        return $this->json($page->slice(array_map(fn (Finding $f) => $this->view($f, $simple), $items), static fn (array $f) => (string) ($f['ruleId'] ?? '').' '.json_encode($f['params'])));
    }

    #[Op('GET', '/security/findings/{findingId}', 'getSecurityFinding', 'security.read')]
    public function show(string $findingId, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json($this->view($this->load($findingId, $user), !$user->isOperator()));
    }

    #[Op('POST', '/security/findings/{findingId}/acknowledge', 'acknowledgeFinding', 'security.manage')]
    public function acknowledge(string $findingId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $finding = $this->load($findingId, $user, true);
        $finding->getStatus() === 'open' || throw ProblemException::conflict('finding.not_open');
        $finding->acknowledge($user->getId());
        $this->em->flush();
        $this->log('finding.acknowledged', $finding, $user, ['note' => Body::from($request)->optionalString('note', 1, 1000)]);

        return $this->json($this->view($finding, !$user->isOperator()));
    }

    #[Op('POST', '/security/findings/{findingId}/resolve', 'resolveFinding', 'security.manage')]
    public function resolve(string $findingId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $finding = $this->load($findingId, $user, true);
        $finding->isOpen() || throw ProblemException::conflict('finding.already_resolved');
        $note = Body::from($request)->string('note', 3, 1000);
        $this->findings->close($finding, 'manual', $user->getId());
        $this->log('finding.resolved_manually', $finding, $user, ['note' => $note]);

        return $this->json($this->view($finding, !$user->isOperator()));
    }

    #[Op('POST', '/security/findings/{findingId}/remediate', 'remediateFinding', 'security.manage')]
    public function remediate(string $findingId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $finding = $this->load($findingId, $user, true);
        $actionId = Body::from($request)->string('actionId', 1, 60);
        $action = null;
        foreach ($finding->getActions() as $candidate) {
            $candidate['id'] === $actionId && $action = $candidate;
        }
        ($action === null || !$finding->isOpen()) && throw ProblemException::conflict('finding.action_invalid');
        $action['id'] === 'cell.quarantine' && !$user->operatorCan('security.quarantine') && throw new ProblemException(403, 'auth.forbidden', ['capability' => 'security.quarantine']);

        return $this->planOrJob(
            $request,
            new Plan('finding.remediate', [['plan.finding_'.str_replace('.', '_', $actionId), ['rule' => (string) $finding->getRuleId()]]], (bool) $action['destructive']),
            fn () => $this->jobs->enqueue('finding.remediate', $user, (string) $finding->getRuleId(), ['findingId' => $finding->getId(), 'actionId' => $actionId, 'userId' => $user->getId()], null, ['type' => 'finding', 'id' => $finding->getId()]),
        );
    }

    private function load(string $id, User $user, bool $write = false): Finding
    {
        $finding = $this->em->find(Finding::class, $id);
        ($finding === null || !$this->visible($finding, $user)) && throw ProblemException::notFound('finding.not_found');
        if ($write) {
            $subscriptionId = $finding->getScope()['subscriptionId'] ?? null;
            if ($finding->getLayer() === 'server' || $subscriptionId === null) {
                $user->isOperator() || throw new ProblemException(403, 'auth.forbidden', ['capability' => 'security.manage']);
            } else {
                $this->access->require($this->em->find(Subscription::class, $subscriptionId), 'security.manage');
            }
        }

        return $finding;
    }

    private function visible(Finding $finding, User $user): bool
    {
        if ($user->isOperator()) {
            return true;
        }
        $subscriptionId = $finding->getScope()['subscriptionId'] ?? null;
        if ($finding->getLayer() === 'server' || $subscriptionId === null) {
            return false;
        }
        $subscription = $this->em->find(Subscription::class, $subscriptionId);

        return $subscription !== null && $user->grants()->canSee($subscription);
    }

    /** @return array<string, mixed> */
    private function view(Finding $finding, bool $simple): array
    {
        return $finding->toArray($simple) + ['permissions' => []];
    }

    /** @param array<string, mixed> $metadata */
    private function log(string $action, Finding $finding, User $user, array $metadata): void
    {
        $scope = $finding->getScope();
        $this->audit->log($action, ['category' => 'security', 'policy_id' => $finding->getRuleId(), 'actor' => ['type' => 'user', 'id' => $user->getId()], 'customer_id' => $scope['customerId'] ?? null, 'subscription_id' => $scope['subscriptionId'] ?? null, 'project_id' => $scope['projectId'] ?? null, 'resource' => ['type' => 'finding', 'id' => $finding->getId()], 'metadata' => $metadata]);
    }
}
