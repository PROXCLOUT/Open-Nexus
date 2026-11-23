<?php

declare(strict_types=1);

namespace App\Job;

use App\Api\ApiController;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Entity\Job;
use App\Entity\User;
use App\Security\Secrets;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class JobController extends ApiController
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Secrets $secrets)
    {
    }

    #[Op('GET', '/jobs', 'listJobs')]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $qb = $this->em->createQueryBuilder()->select('j')->from(Job::class, 'j');
        $grants = $user->grants();
        if (!$grants->operator) {
            $qb->andWhere('j.customerId IN (:vc) OR j.subscriptionId IN (:vs)')
                ->setParameter('vc', array_keys($grants->customers) ?: [''])
                ->setParameter('vs', array_keys($grants->subscriptions) ?: ['']);
        }
        foreach (['subscriptionId', 'customerId', 'status'] as $filter) {
            if (is_string($value = $request->query->get($filter))) {
                $qb->andWhere("j.{$filter} = :{$filter}")->setParameter($filter, $value);
            }
        }
        if (is_string($type = $request->query->get('type'))) {
            str_ends_with($type, '*')
                ? $qb->andWhere('j.type LIKE :type')->setParameter('type', substr($type, 0, -1).'%')
                : $qb->andWhere('j.type = :type')->setParameter('type', $type);
        }

        return $this->json(Page::from($request)->query(
            $qb, 'j', ['j.type', 'j.target'],
            ['createdAt' => 'j.createdAt', 'status' => 'j.status', 'type' => 'j.type'], '-createdAt',
            static fn (Job $j) => $j->toArray(),
        ));
    }

    #[Op('GET', '/jobs/{jobId}', 'getJob')]
    public function show(string $jobId, #[CurrentUser] User $user): JsonResponse
    {
        $job = $this->em->find(Job::class, $jobId);
        $grants = $user->grants();
        $visible = $job !== null && ($grants->operator
            || $job->getCustomerId() !== null && isset($grants->customers[$job->getCustomerId()])
            || $job->getSubscriptionId() !== null && isset($grants->subscriptions[$job->getSubscriptionId()]));
        $visible || throw ProblemException::notFound('job.not_found');

        // One-time secrets: only the initiating user, only the first read
        $secrets = [];
        if ($job->getSecrets() !== null && $job->getActorUserId() === $user->getId()) {
            $secrets = json_decode($this->secrets->decrypt($job->getSecrets()), true, flags: JSON_THROW_ON_ERROR);
            $job->setSecrets(null);
            $this->em->flush();
        }

        return $this->json($job->toArray($secrets));
    }
}
