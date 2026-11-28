<?php

declare(strict_types=1);

namespace App\Job;

use App\Api\ApiController;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Diagnosis\Diagnoser;
use App\Entity\Job;
use App\Entity\User;
use App\Security\Secrets;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class JobController extends ApiController
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Secrets $secrets, private readonly JobLog $log)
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
            fn (Job $j) => $j->toArray([], $this->diagnosis($j)),
        ));
    }

    #[Op('GET', '/jobs/{jobId}', 'getJob')]
    public function show(string $jobId, #[CurrentUser] User $user): JsonResponse
    {
        $job = $this->visible($jobId, $user);

        // One-time secrets: only the initiating user, only the first read
        $secrets = [];
        if ($job->getSecrets() !== null && $job->isFinished() && $job->getActorUserId() === $user->getId()) { // not before the job has ended: a poll while it runs must not use the secret up
            $secrets = json_decode($this->secrets->decrypt($job->getSecrets()), true, flags: JSON_THROW_ON_ERROR);
            $job->setSecrets(null);
            $this->em->flush();
        }

        return $this->json($job->toArray($secrets, $this->diagnosis($job)));
    }

    /** The step-by-step log of a job (also while it runs); `?format=text` downloads it as plain text. */
    #[Op('GET', '/jobs/{jobId}/log', 'getJobLog')]
    public function log(string $jobId, Request $request, #[CurrentUser] User $user): Response
    {
        $job = $this->visible($jobId, $user);
        if ($request->query->get('format') === 'text') {
            return new Response($this->log->text($job), 200, ['Content-Type' => 'text/plain; charset=utf-8', 'Content-Disposition' => 'attachment; filename="job-'.$job->getId().'.log"', 'Cache-Control' => 'no-store']);
        }

        return $this->json($this->log->read($job));
    }

    private function visible(string $jobId, User $user): Job
    {
        $job = $this->em->find(Job::class, $jobId);
        $grants = $user->grants();
        $visible = $job !== null && ($grants->operator
            || $job->getCustomerId() !== null && isset($grants->customers[$job->getCustomerId()])
            || $job->getSubscriptionId() !== null && isset($grants->subscriptions[$job->getSubscriptionId()]));
        $visible || throw ProblemException::notFound('job.not_found');

        return $job;
    }

    /** Cause, evidence and next step of a failed job (N13); the call of the next step names the resources of the job. @return array<string, mixed>|null */
    private function diagnosis(Job $job): ?array
    {
        if ($job->getStatus() !== 'failed' || $job->getErrorCode() === null) {
            return null;
        }
        $payload = $job->getPayload();
        $context = array_filter(array_intersect_key($payload, array_flip(['serviceId', 'environmentId', 'domainId'])), 'is_string');
        $deployment = null;
        if (isset($payload['deploymentId']) && ($deployment = $this->em->find(\App\Entity\Deployment::class, $payload['deploymentId'])) !== null) {
            $context += ['serviceId' => $deployment->getService()->getId(), 'environmentId' => $deployment->getService()->getEnvironment()->getId(), 'deploymentId' => (string) $deployment->getService()->getCurrentDeploymentId()];
        }

        return $deployment?->getDiagnosis() ?? Diagnoser::diagnose($job->getErrorCode(), $job->getErrorParams(), [], $context);
    }
}
