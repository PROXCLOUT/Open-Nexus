<?php

declare(strict_types=1);

namespace App\Ai;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\AiAssignment;
use App\Entity\Customer;
use App\Entity\Subscription;
use App\Entity\User;
use App\Job\JobQueue;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Which models a customer (or one of its subscriptions) may use: models, default model, monthly token quota, purposes. Operators change, customers read. */
final class AssignmentController extends ApiController
{
    public const PURPOSES = ['assistant', 'automations', 'api'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly Entitlements $entitlements,
        private readonly JobQueue $jobs,
        private readonly Audit $audit,
    ) {
    }

    #[Op('GET', '/customers/{customerId}/ai-assignments', 'listAiAssignments', 'ai.use')]
    public function list(string $customerId, Request $request): JsonResponse
    {
        $this->customer($customerId);
        $all = $this->em->getRepository(AiAssignment::class)->findBy(['customerId' => $customerId], ['createdAt' => 'ASC']);
        $visible = array_values(array_filter($all, fn (AiAssignment $a) => $this->access->grants()->canSee($a)));

        return $this->json(Page::from($request)->slice(array_map($this->view(...), $visible), static fn (array $a) => implode(' ', array_column($a['models'], 'displayName'))));
    }

    #[Op('POST', '/customers/{customerId}/ai-assignments', 'createAiAssignment', 'ai.assign')]
    public function create(string $customerId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $customer = $this->customer($customerId);
        $b = Body::from($request);
        $subscriptionId = $b->optionalString('subscriptionId', 1, 26);
        $subscriptionId === null || $this->subscription($customer, $subscriptionId);
        $this->em->getRepository(AiAssignment::class)->findOneBy(['customerId' => $customerId, 'subscriptionId' => $subscriptionId]) === null || throw ProblemException::conflict('ai.assignment_exists');
        [$models, $default, $quota, $purposes] = $this->fields($b);
        $assignment = new AiAssignment($customerId, $subscriptionId, $models, $default, $quota, $purposes);
        $this->em->persist($assignment);
        $this->em->flush();
        $this->audit->recordIds($user->getEmail(), 'ai.assignment_created', $assignment->getId(), ['models' => count($models), 'quota' => $quota, 'purposes' => $purposes], $customerId, $subscriptionId);

        return $this->json($this->view($assignment), 201);
    }

    #[Op('GET', '/customers/{customerId}/ai-assignments/{assignmentId}', 'getAiAssignment', 'ai.use')]
    public function show(string $customerId, string $assignmentId): JsonResponse
    {
        $this->customer($customerId);
        $assignment = $this->find($customerId, $assignmentId);
        $this->access->grants()->canSee($assignment) || throw ProblemException::notFound('aiassignment.not_found');

        return $this->json($this->view($assignment));
    }

    #[Op('PUT', '/customers/{customerId}/ai-assignments/{assignmentId}', 'updateAiAssignment', 'ai.assign')]
    public function update(string $customerId, string $assignmentId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->customer($customerId);
        $assignment = $this->find($customerId, $assignmentId);
        $b = Body::from($request);
        $b->has('subscriptionId') && $b->optionalString('subscriptionId', 1, 26) !== $assignment->subscriptionId() && throw ProblemException::invalid('subscriptionId', 'immutable');
        [$models, $default, $quota, $purposes] = $this->fields($b);
        $assignment->replace($models, $default, $quota, $purposes);
        // a consent only covers the providers it named: new external providers need a new one, none left means nothing to consent to
        $external = $this->entitlements->externalProviderIds($assignment);
        if ($assignment->getConsent() !== null && ($external === [] || array_diff($external, $assignment->getConsent()['providerIds'] ?? []) !== [])) {
            $assignment->setConsent(null);
        }
        $this->em->flush();
        $this->audit->recordIds($user->getEmail(), 'ai.assignment_updated', $assignment->getId(), ['models' => count($models), 'quota' => $quota, 'purposes' => $purposes], $customerId, $assignment->subscriptionId());

        return $this->json($this->view($assignment));
    }

    #[Op('DELETE', '/customers/{customerId}/ai-assignments/{assignmentId}', 'deleteAiAssignment', 'ai.assign')]
    public function delete(string $customerId, string $assignmentId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $customer = $this->customer($customerId);
        $assignment = $this->find($customerId, $assignmentId);

        return $this->planOrJob(
            $request,
            new Plan('ai.assignment.delete', [['plan.delete_ai_assignment', ['scope' => $assignment->subscriptionId() === null ? $customer->getName() : ($this->em->find(Subscription::class, $assignment->subscriptionId())?->getName() ?? $customer->getName())]]], true),
            fn () => $this->jobs->enqueue('ai.assignment_delete', $user, $customer->getName(), ['assignmentId' => $assignment->getId()], $assignment, ['type' => 'ai_assignment', 'id' => $assignment->getId()]),
        );
    }

    private function customer(string $id): Customer
    {
        return $this->access->load(Customer::class, $id);
    }

    private function find(string $customerId, string $id): AiAssignment
    {
        $assignment = $this->em->find(AiAssignment::class, $id);

        return $assignment !== null && $assignment->customerId() === $customerId ? $assignment : throw ProblemException::notFound('aiassignment.not_found');
    }

    private function subscription(Customer $customer, string $id): Subscription
    {
        $subscription = $this->em->find(Subscription::class, $id);

        return $subscription !== null && $subscription->customerId() === $customer->getId() ? $subscription : throw ProblemException::notFound('subscription.not_found');
    }

    /** @return array<string, mixed> */
    private function view(AiAssignment $assignment): array
    {
        return $assignment->toArray(array_map(static fn ($m) => $m->ref(), $this->entitlements->models($assignment)));
    }

    /** @return array{list<string>, string, int|null, list<string>} models, default model, quota, purposes */
    private function fields(Body $b): array
    {
        $ids = $b->optionalList('modelIds', 1, 50) ?? throw ProblemException::invalid('modelIds', 'required');
        foreach ($ids as $id) {
            is_string($id) && $this->em->find(\App\Entity\AiModel::class, $id) !== null || throw ProblemException::invalid('modelIds', 'known model ids');
        }
        $ids = array_values(array_unique($ids));
        $default = $b->string('defaultModelId', 1, 26);
        in_array($default, $ids, true) || throw ProblemException::invalid('defaultModelId', 'one of modelIds');
        $purposes = $b->optionalList('purposes', 1, 3) ?? throw ProblemException::invalid('purposes', 'required');
        foreach ($purposes as $purpose) {
            is_string($purpose) && in_array($purpose, self::PURPOSES, true) || throw ProblemException::invalid('purposes', 'one of: '.implode(', ', self::PURPOSES));
        }

        return [$ids, $default, $b->optionalInt('monthlyTokenQuota', 0, PHP_INT_MAX), array_values(array_unique($purposes))];
    }
}
