<?php

declare(strict_types=1);

namespace App\Job\Action;

use App\Entity\Job;
use App\Entity\Project;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;

abstract class AbstractAction implements JobAction
{
    public function __construct(protected EntityManagerInterface $em)
    {
    }

    public function failed(Job $job): void
    {
    }

    /** The job's project; waits (retry) until its cell is provisioned. */
    protected function readyProject(Job $job): Project
    {
        $project = $this->project($job);
        $project->isReady() || throw JobFailure::notReady();

        return $project;
    }

    protected function project(Job $job): Project
    {
        return $this->em->find(Project::class, (string) $job->getProjectId())
            ?? throw new JobFailure('project.not_found');
    }

    /** Deterministic nexusd requestId: a retried job repeats the call under the same id (max 64 chars). */
    protected static function requestId(Job $job, string $step): string
    {
        return $job->getId().':'.$step;
    }

    /**
     * Runs a nexusd call and treats "already gone" (404) or "already there" (409) as success.
     *
     * @return array<string, mixed> the result, empty when it was already done
     */
    protected static function idempotent(\Closure $call): array
    {
        try {
            return $call();
        } catch (NexusdException $e) {
            if (!in_array($e->httpStatus, [404, 409], true)) {
                throw $e;
            }

            return [];
        }
    }
}
