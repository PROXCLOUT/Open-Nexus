<?php

declare(strict_types=1);

namespace App\Customer;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\LocaleResolver;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Entity\Customer;
use App\Entity\Domain;
use App\Entity\Job;
use App\Entity\Membership;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Entity\User;
use App\Identity\Members;
use App\Job\JobQueue;
use App\Security\Access;
use App\Security\Visibility;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class CustomerController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly Members $members,
        private readonly JobQueue $jobs,
        private readonly \App\Support\ContentAccess $content,
        private readonly \App\System\SingleOwner $singleOwner,
        private readonly \App\Audit\Audit $audit,
    ) {
    }

    #[Op('GET', '/customers', 'listCustomers', 'customer.read')]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $qb = Visibility::customers($this->em->createQueryBuilder()->select('c')->from(Customer::class, 'c'), 'c', $user);
        if (is_string($status = $request->query->get('status'))) {
            $qb->andWhere('c.status = :status')->setParameter('status', $status);
        }

        return $this->json(Page::from($request)->query($qb, 'c', ['c.name', 'c.contactEmail'], ['name' => 'c.name', 'createdAt' => 'c.createdAt', 'status' => 'c.status'], 'name', $this->view(...)));
    }

    #[Op('POST', '/customers', 'createCustomer', 'customer.create')]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->singleOwner->forbidWhenOn('customer.create');
        $body = Body::from($request);
        $customer = new Customer(
            $body->string('name', 2, 120),
            $this->kind($body) ?? throw ProblemException::invalid('kind', 'required'),
            $body->email('contactEmail'),
            $this->locale($body) ?? 'de',
            $body->optionalString('notes', 0, 5000),
        );
        $this->em->persist($customer);
        $this->em->flush();
        $ownerLink = null;
        if (($owner = $body->optionalObject('owner')) !== null) {
            $ownerLink = $this->members->invite($customer, Body::of($owner + ['role' => 'owner']), $user)['passwordLink'];
        }

        return $this->json($this->view($customer) + ($ownerLink === null ? [] : ['ownerPasswordLink' => $ownerLink]), 201);
    }

    #[Op('GET', '/customers/{customerId}', 'getCustomer', 'customer.read')]
    public function show(string $customerId): JsonResponse
    {
        return $this->json($this->view($this->access->load(Customer::class, $customerId)));
    }

    #[Op('PATCH', '/customers/{customerId}', 'updateCustomer', 'customer.update')]
    public function update(string $customerId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $customer = $this->access->load(Customer::class, $customerId);
        $body = Body::from($request);
        if ($body->has('notes')) {
            $user->operatorCan('customer.notes.manage') || throw new ProblemException(403, 'auth.forbidden', ['capability' => 'customer.notes.manage']); // notes are operator-only
            $customer->setNotes($body->optionalString('notes', 0, 5000));
        }
        $customer->update(array_filter([
            'name' => $body->optionalString('name', 2, 120),
            'kind' => $this->kind($body),
            'contactEmail' => $body->has('contactEmail') ? $body->email('contactEmail') : null,
            'locale' => $this->locale($body),
        ]));
        $this->em->flush();

        return $this->json($this->view($customer));
    }

    #[Op('DELETE', '/customers/{customerId}', 'deleteCustomer', 'customer.delete')]
    public function delete(string $customerId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $customer = $this->access->load(Customer::class, $customerId);
        $this->em->getRepository(Subscription::class)->count(['customer' => $customer]) > 0 && throw ProblemException::conflict('customer.not_empty');

        return $this->planOrJob($request, new Plan('customer.delete', [['plan.delete_customer', ['name' => $customer->getName()]]], true), fn () => $this->job('customer.delete', $user, $customer));
    }

    #[Op('POST', '/customers/{customerId}/suspend', 'suspendCustomer', 'customer.suspend')]
    public function suspend(string $customerId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $customer = $this->access->load(Customer::class, $customerId);
        $customer->isSuspended() && throw ProblemException::conflict('customer.suspended');
        $active = $this->em->getRepository(Subscription::class)->count(['customer' => $customer, 'status' => 'active']);

        return $this->planOrJob(
            $request,
            new Plan('customer.suspend', [['plan.suspend_customer', ['name' => $customer->getName()]], ['plan.stop_all_services', ['count' => $active]]]),
            fn () => $this->job('customer.suspend', $user, $customer),
        );
    }

    #[Op('POST', '/customers/{customerId}/resume', 'resumeCustomer', 'customer.suspend')]
    public function resume(string $customerId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $customer = $this->access->load(Customer::class, $customerId);
        $customer->isSuspended() || throw ProblemException::conflict('customer.not_suspended');

        return $this->planOrJob($request, new Plan('customer.resume', [['plan.resume_customer', ['name' => $customer->getName()]]]), fn () => $this->job('customer.resume', $user, $customer));
    }

    #[Op('GET', '/customers/{customerId}/users', 'listCustomerUsers', 'customer.users.manage')]
    public function users(string $customerId, Request $request): JsonResponse
    {
        return $this->json($this->members->page(Page::from($request), $this->access->load(Customer::class, $customerId)));
    }

    #[Op('POST', '/customers/{customerId}/users', 'inviteCustomerUser', 'customer.users.manage')]
    public function invite(string $customerId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $customer = $this->access->load(Customer::class, $customerId);
        $this->content->members($user, $customer, null, 'inviteCustomerUser');

        $invited = $this->members->invite($customer, Body::from($request), $user);

        return $this->json(Members::view($invited['membership']) + ['passwordLink' => $invited['passwordLink']], 201);
    }

    #[Op('POST', '/customers/{customerId}/users/{userId}/password-link', 'createCustomerUserPasswordLink', 'customer.users.manage')]
    public function passwordLink(string $customerId, string $userId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $customer = $this->access->load(Customer::class, $customerId);
        $this->content->members($user, $customer, null, 'createCustomerUserPasswordLink');
        $membership = $this->members->find($customer, $userId, 'user.not_found');

        return $this->json($this->members->link($membership->getUser(), $user, $customer, Body::from($request)), 201);
    }

    #[Op('GET', '/customers/{customerId}/users/{userId}', 'getCustomerUser', 'customer.users.manage')]
    public function showUser(string $customerId, string $userId): JsonResponse
    {
        $customer = $this->access->load(Customer::class, $customerId);
        $membership = $this->members->find($customer, $userId, 'user.not_found');

        return $this->json(Members::view($membership) + ['security' => $this->members->security($membership->getUser())]);
    }

    #[Op('PATCH', '/customers/{customerId}/users/{userId}', 'updateCustomerUser', 'customer.users.manage')]
    public function updateUser(string $customerId, string $userId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $customer = $this->access->load(Customer::class, $customerId);
        $this->content->members($user, $customer, null, 'updateCustomerUser');
        $membership = $this->members->find($customer, $userId, 'user.not_found');
        $before = $membership->getRole()->value;
        $changed = $this->members->update($membership, Body::from($request), $customer, $user);
        $changed === [] || $this->audit->log('member.updated', [
            'actor' => ['type' => 'user', 'id' => $user->getId()], 'resource' => ['type' => 'user', 'id' => $userId], 'customer_id' => $customer->getId(),
            'metadata' => ['previous_role' => $before, 'new_role' => $membership->getRole()->value, 'status' => $membership->getStatus(), 'name' => $membership->getUser()->getName()],
        ]);

        return $this->json(Members::view($membership));
    }

    #[Op('DELETE', '/customers/{customerId}/users/{userId}', 'removeCustomerUser', 'customer.users.manage')]
    public function removeUser(string $customerId, string $userId): Response
    {
        $customer = $this->access->load(Customer::class, $customerId);
        $this->members->remove($this->members->find($customer, $userId, 'user.not_found'));

        return new Response(status: 204);
    }

    /** @return array<string, mixed> */
    private function view(Customer $customer): array
    {
        $count = fn (string $dql) => (int) $this->em->createQuery($dql)->setParameter('c', $customer)->getSingleScalarResult();
        $summary = [
            'subscriptions' => $count('SELECT COUNT(s.id) FROM '.Subscription::class.' s WHERE s.customer = :c'),
            'services' => $count('SELECT COUNT(x.id) FROM '.Service::class.' x JOIN x.environment e JOIN e.project p JOIN p.subscription s WHERE s.customer = :c'),
            'domains' => $count('SELECT COUNT(d.id) FROM '.Domain::class.' d JOIN d.environment e JOIN e.project p JOIN p.subscription s WHERE s.customer = :c'),
            'users' => $count('SELECT COUNT(m.id) FROM '.Membership::class.' m WHERE m.customer = :c AND m.subscription IS NULL'),
        ];

        return $customer->toArray($summary, $this->access->permissions($customer, ['customer.', 'subscription.create', 'ai.']), $this->access->user()->isOperator());
    }

    private function kind(Body $body): ?string
    {
        $kind = $body->optionalString('kind');

        return $kind === null || in_array($kind, Customer::KINDS, true) ? $kind : throw ProblemException::invalid('kind', 'one of: '.implode(', ', Customer::KINDS));
    }

    private function locale(Body $body): ?string
    {
        $locale = $body->optionalString('locale');

        return $locale === null || in_array($locale, LocaleResolver::LOCALES, true) ? $locale : throw ProblemException::invalid('locale', 'one of: '.implode(', ', LocaleResolver::LOCALES));
    }

    private function job(string $type, User $user, Customer $customer): Job
    {
        return $this->jobs->enqueue($type, $user, $customer->getName(), ['customerId' => $customer->getId()], $customer, ['type' => 'customer', 'id' => $customer->getId()]);
    }
}
