<?php

declare(strict_types=1);

namespace App\Help;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Filters;
use App\Api\LocaleResolver;
use App\Security\Visibility;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Entity\HelpRequest;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Entity\User;
use App\Event\Events;
use Doctrine\ORM\EntityManagerInterface;
use App\Security\Access;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class HelpRequestController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly HelpContextCollector $context,
        private readonly LocaleResolver $locales,
        private readonly Events $events,
    ) {
    }

    #[Op('GET', '/subscriptions/{subscriptionId}/help-requests', 'listHelpRequests', 'help.read')]
    public function list(string $subscriptionId, Request $request): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $qb = $this->em->createQueryBuilder()->select('h')->from(HelpRequest::class, 'h')->where('h.subscription = :s')->setParameter('s', $subscription);

        return $this->json($this->page($request, $qb, static fn (HelpRequest $h) => $h->toArray()));
    }

    #[Op('GET', '/help-requests', 'listAllHelpRequests', 'help.read')]
    public function listAll(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $qb = Visibility::subscriptions($this->em->createQueryBuilder()->select('h')->from(HelpRequest::class, 'h')->join('h.subscription', 's'), 's', $user);
        Filters::apply($qb, $request, ['customerId' => 'IDENTITY(s.customer)', 'subscriptionId' => 's.id']);

        return $this->json($this->page($request, $qb, static fn (HelpRequest $h) => $h->toArray()));
    }

    #[Op('POST', '/subscriptions/{subscriptionId}/help-requests', 'createHelpRequest', 'help.create')]
    public function create(string $subscriptionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $body = Body::from($request);
        $subject = $body->string('subject', 1, 120);
        $message = $body->string('message', 1, 5000);
        $service = null;
        if ($body->optionalString('serviceId', 1, 26) !== null) {
            $service = $this->em->find(Service::class, $body->string('serviceId', 1, 26));
            $service?->subscriptionId() === $subscription->getId() || throw ProblemException::invalid('serviceId', 'a service of this subscription');
        }

        $help = new HelpRequest($subscription, $service?->getId(), $user->getEmail(), $subject, $message, $this->context->collect($subscription, $service, $request->headers->get('User-Agent'), $this->locales->resolve($request)));
        $this->em->persist($help);
        $this->em->flush();
        $this->events->publish(
            'help.request_created',
            ['subject' => $subject, 'subscription' => $subscription->getName(), 'customer' => $subscription->getCustomer()->getName()],
            ['customerId' => $subscription->customerId(), 'subscriptionId' => $subscription->getId()],
            'help.request_created:'.$help->getId(),
        );

        return $this->json($help->toArray(), 201);
    }

    #[Op('GET', '/system/help-requests', 'listSystemHelpRequests', 'help.manage')]
    public function listSystem(Request $request): JsonResponse
    {
        $qb = $this->em->createQueryBuilder()->select('h')->from(HelpRequest::class, 'h')->join('h.subscription', 's');
        foreach (['customerId' => 'IDENTITY(s.customer)', 'subscriptionId' => 's.id'] as $filter => $field) {
            if (is_string($value = $request->query->get($filter))) {
                $qb->andWhere("{$field} = :{$filter}")->setParameter($filter, $value);
            }
        }

        return $this->json($this->page($request, $qb, static fn (HelpRequest $h) => $h->toOperatorArray()));
    }

    #[Op('PATCH', '/system/help-requests/{helpRequestId}', 'updateHelpRequest', 'help.manage')]
    public function update(string $helpRequestId, Request $request): JsonResponse
    {
        $help = $this->access->load(HelpRequest::class, $helpRequestId);
        $body = Body::from($request);
        $status = $body->string('status');
        in_array($status, HelpRequest::STATUSES, true) || throw ProblemException::invalid('status', 'one of: '.implode(', ', HelpRequest::STATUSES));

        if ($help->update($status, $body->optionalString('reply', 1, 5000))) {
            $this->em->flush();
            $this->events->publish(
                'help.request_updated',
                ['subject' => $help->getSubject(), 'status' => $help->getStatus()],
                ['customerId' => $help->customerId(), 'subscriptionId' => $help->getSubscription()->getId()],
                'help.request_updated:'.$help->getId().':'.bin2hex(random_bytes(4)),
            );
        }

        return $this->json($help->toOperatorArray());
    }

    /** @param \Closure(HelpRequest): array<string, mixed> $map */
    private function page(Request $request, \Doctrine\ORM\QueryBuilder $qb, \Closure $map): array
    {
        if (is_string($status = $request->query->get('status'))) {
            $qb->andWhere('h.status = :status')->setParameter('status', $status);
        }

        return Page::from($request)->query($qb, 'h', ['h.subject', 'h.message'], ['createdAt' => 'h.createdAt', 'status' => 'h.status'], '-createdAt', $map);
    }
}
