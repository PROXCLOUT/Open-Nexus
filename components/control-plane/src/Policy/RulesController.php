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
use App\Capacity\Capacity;
use App\Entity\PolicyException;
use App\Entity\Project;
use App\Entity\Subscription;
use App\Entity\User;
use App\Job\JobQueue;
use App\Security\Access;
use App\Security\Visibility;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** The security centre: overview, the fixed rule catalog with modes (only tighter), and the exceptions that loosen a rule for a time. */
final class RulesController extends ApiController
{
    public const MAX_EXCEPTION_DAYS = 90;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly Rules $rules,
        private readonly SecurityOverview $overview,
        private readonly JobQueue $jobs,
        private readonly Audit $audit,
    ) {
    }

    #[Op('GET', '/security/overview', 'getSecurityOverview', 'security.read')]
    public function overview(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        [$subscription, $project] = $this->scopeFrom($request);
        $visible = $this->em->createQueryBuilder()->select('s')->from(Subscription::class, 's');
        $subscriptions = Visibility::subscriptions($visible, 's', $user)->getQuery()->getResult();

        return $this->json($this->overview->build($user, $subscriptions, $subscription, $project));
    }

    #[Op('GET', '/security/rules', 'listSecurityRules', 'security.read')]
    public function list(Request $request): JsonResponse
    {
        [$subscription, $project] = $this->scopeFrom($request);
        $items = array_map(fn (string $id) => $this->view($id, $subscription, $project), Rules::ids());
        foreach (['layer' => 'layer', 'mode' => 'effectiveMode'] as $param => $field) {
            if (is_string($value = $request->query->get($param)) && $value !== '') {
                $items = array_values(array_filter($items, static fn (array $r) => $r[$field] === $value));
            }
        }
        $page = Page::from($request);
        $sort = $page->sortField(['id', 'layer'], 'layer');
        $field = ltrim($sort, '-');
        usort($items, static fn (array $a, array $b) => (str_starts_with($sort, '-') ? $b[$field] <=> $a[$field] : $a[$field] <=> $b[$field]) ?: $a['id'] <=> $b['id']);

        return $this->json($page->slice($items, static fn (array $r) => $r['id']));
    }

    #[Op('PUT', '/security/rules/{ruleId}/mode', 'setSecurityRuleMode', 'security.rules.manage')]
    public function setMode(string $ruleId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        Rules::exists($ruleId) || throw ProblemException::notFound('rule.not_found');
        $body = Body::from($request);
        $scope = $body->object('scope');
        $type = $scope['type'] ?? null;
        in_array($type, Rules::LAYERS, true) || throw ProblemException::invalid('scope.type', 'server, subscription or project');
        $mode = $body->string('mode');
        $subscription = $project = null;
        if ($type === 'server') {
            $user->isOperator() || throw new ProblemException(403, 'auth.forbidden', ['capability' => 'security.rules.manage']);
        } elseif ($type === 'subscription') {
            $subscription = $this->access->load(Subscription::class, is_string($scope['id'] ?? null) ? $scope['id'] : throw ProblemException::invalid('scope.id', 'required'));
        } else {
            $project = $this->access->load(Project::class, is_string($scope['id'] ?? null) ? $scope['id'] : throw ProblemException::invalid('scope.id', 'required'));
            $subscription = $project->getSubscription();
        }
        $before = $this->rules->effective($ruleId, $subscription, $project)['mode'];
        $this->rules->tighten($ruleId, $type, $type === 'server' ? '' : ($project?->getId() ?? $subscription?->getId()), $mode, $user->getId(), $subscription, $project);
        $this->audit->log('policy.rule.mode_changed', [
            'category' => 'security', 'policy_id' => $ruleId, 'actor' => ['type' => 'user', 'id' => $user->getId()], 'customer_id' => $subscription?->customerId(), 'subscription_id' => $subscription?->getId(), 'project_id' => $project?->getId(),
            'metadata' => ['scope' => $type, 'previous' => $before, 'mode' => $mode],
        ]);

        return $this->json($this->view($ruleId, $subscription, $project));
    }

    // ---- exceptions

    #[Op('GET', '/system/policy-exceptions', 'listPolicyExceptions', 'security.exceptions.manage')]
    public function listExceptions(Request $request): JsonResponse
    {
        $qb = $this->em->createQueryBuilder()->select('e')->from(PolicyException::class, 'e');
        foreach (['ruleId' => 'e.ruleId', 'scopeType' => 'e.scopeType', 'scopeId' => 'e.scopeId'] as $param => $field) {
            if (is_string($value = $request->query->get($param)) && $value !== '') {
                $qb->andWhere("{$field} = :{$param}")->setParameter($param, $value);
            }
        }
        $status = $request->query->get('status');
        $now = new \DateTimeImmutable();
        match ($status) {
            'active' => $qb->andWhere('e.revokedAt IS NULL AND e.expiresAt > :now')->setParameter('now', $now),
            'expired' => $qb->andWhere('e.revokedAt IS NULL AND e.expiresAt <= :now')->setParameter('now', $now),
            'revoked' => $qb->andWhere('e.revokedAt IS NOT NULL'),
            null, '' => null,
            default => throw ProblemException::invalid('status', 'active, expired or revoked'),
        };

        return $this->json(Page::from($request)->query($qb, 'e', ['e.reason', 'e.ruleId'], ['createdAt' => 'e.createdAt', 'expiresAt' => 'e.expiresAt'], '-createdAt', fn (PolicyException $e) => $e->toArray($this->scopeName($e))));
    }

    #[Op('GET', '/system/policy-exceptions/{exceptionId}', 'getPolicyException', 'security.exceptions.manage')]
    public function getException(string $exceptionId): JsonResponse
    {
        $exception = $this->em->find(PolicyException::class, $exceptionId) ?? throw ProblemException::notFound('exception.not_found');

        return $this->json($exception->toArray($this->scopeName($exception)));
    }

    #[Op('POST', '/system/policy-exceptions', 'createPolicyException', 'security.exceptions.manage')]
    public function createException(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $body = Body::from($request);
        $ruleId = $body->string('ruleId', 1, 60);
        $capacity = $ruleId === Capacity::EXCEPTION_RULE; // not one of the fixed rules: a node can be filled beyond allocatable by exception only (contracts/capacity.md)
        $capacity || Rules::exists($ruleId) || throw ProblemException::notFound('rule.not_found');
        $capacity || Rules::get($ruleId)['exceptionAllowed'] || throw new ProblemException(422, 'exception.not_allowed', ['rule' => $ruleId]);
        $scope = $body->object('scope');
        $type = $scope['type'] ?? null;
        in_array($type, ['server', 'node', 'subscription', 'project', 'environment'], true) || throw ProblemException::invalid('scope.type', 'server, node, subscription, project or environment');
        $scopeId = is_string($scope['id'] ?? null) ? $scope['id'] : null;
        $type !== 'server' && $scopeId === null && throw ProblemException::invalid('scope.id', 'required');
        $reason = $body->string('reason', 20, 2000);
        try {
            $expires = new \DateTimeImmutable($body->string('expiresAt'));
        } catch (\Exception) {
            throw ProblemException::invalid('expiresAt', 'RFC 3339 time');
        }
        $expires > new \DateTimeImmutable() || throw ProblemException::invalid('expiresAt', 'a time in the future');
        $expires > new \DateTimeImmutable('+'.self::MAX_EXCEPTION_DAYS.' days') && throw new ProblemException(422, 'exception.expiry_too_far', ['maxDays' => self::MAX_EXCEPTION_DAYS]);
        $owner = $body->optionalString('ownerUserId', 1, 26) === null ? $user : ($this->em->find(User::class, $body->string('ownerUserId', 1, 26)) ?? throw ProblemException::invalid('ownerUserId', 'an existing user'));
        $name = $this->nameOf($type, $scopeId) ?? throw ProblemException::notFound($type.'.not_found');

        return $this->planOrJob(
            $request,
            new Plan('policy.exception_create', [['plan.exception_create', ['rule' => $ruleId, 'scope' => $name, 'expiresAt' => $expires->format('Y-m-d\TH:i:s\Z')]], 'plan.exception_is_logged'], true),
            fn () => $this->jobs->enqueue('exception.create', $user, $ruleId, ['ruleId' => $ruleId, 'scopeType' => $type, 'scopeId' => $scopeId, 'reason' => $reason, 'ownerUserId' => $owner->getId(), 'expiresAt' => $expires->format(\DATE_ATOM), 'userId' => $user->getId()]),
        );
    }

    #[Op('DELETE', '/system/policy-exceptions/{exceptionId}', 'revokePolicyException', 'security.exceptions.manage')]
    public function revokeException(string $exceptionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $exception = $this->em->find(PolicyException::class, $exceptionId) ?? throw ProblemException::notFound('exception.not_found');
        $exception->isActive() || throw ProblemException::conflict('exception.not_active');

        return $this->planOrJob(
            $request,
            new Plan('policy.exception_revoke', [['plan.exception_revoke', ['rule' => $exception->getRuleId(), 'scope' => $this->scopeName($exception)]], 'plan.exception_rule_restored']),
            fn () => $this->jobs->enqueue('exception.revoke', $user, $exception->getRuleId(), ['exceptionId' => $exception->getId()]),
        );
    }

    // ---- helpers

    /** @return array{Subscription|null, Project|null} */
    private function scopeFrom(Request $request): array
    {
        $project = is_string($id = $request->query->get('projectId')) && $id !== '' ? $this->access->load(Project::class, $id, 'security.read') : null;
        $subscription = $project?->getSubscription();
        if (is_string($id = $request->query->get('subscriptionId')) && $id !== '') {
            $subscription = $this->access->load(Subscription::class, $id, 'security.read');
            $project === null || $project->subscriptionId() === $subscription->getId() || throw ProblemException::invalid('projectId', 'does not belong to the subscription');
        }

        return [$subscription, $project];
    }

    /** @return array<string, mixed> `SecurityRule` */
    private function view(string $id, ?Subscription $subscription, ?Project $project): array
    {
        $rule = Rules::get($id);
        $effective = $this->rules->effective($id, $subscription, $project);
        $active = array_filter($this->em->getRepository(PolicyException::class)->findBy(['ruleId' => $id]), static fn (PolicyException $e) => $e->isActive());

        return [
            'id' => $id,
            'layer' => $rule['layer'],
            'titleKey' => 'security.rule.'.$id.'.title',
            'descriptionKey' => 'security.rule.'.$id.'.description',
            'category' => 'security',
            'kind' => $rule['kind'],
            'enforcedBy' => $rule['enforcedBy'],
            'checkIntervalMinutes' => $rule['checkIntervalMinutes'],
            'defaultMode' => $rule['defaultMode'],
            'allowedModes' => $rule['allowedModes'],
            'effectiveMode' => $effective['mode'],
            'effectiveFrom' => $effective['from'] === 'exception' ? 'default' : $effective['from'],
            'exceptionAllowed' => $rule['exceptionAllowed'],
            'activeExceptions' => count($active),
        ];
    }

    private function nameOf(string $type, ?string $id): ?string
    {
        return match ($type) {
            'server' => 'server',
            'node' => $this->em->find(\App\Entity\Node::class, (string) $id)?->getName(),
            'subscription' => $this->em->find(Subscription::class, (string) $id)?->getName(),
            'project' => $this->em->find(Project::class, (string) $id)?->getName(),
            default => $this->em->find(\App\Entity\Environment::class, (string) $id)?->getName(),
        };
    }

    private function scopeName(PolicyException $e): ?string
    {
        return $this->nameOf($e->getScopeType(), $e->getScopeId());
    }
}
