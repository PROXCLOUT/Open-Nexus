<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Entity\Job;
use App\Entity\Monitor;
use App\Job\JobAction;
use App\Job\JobFailure;
use Doctrine\ORM\EntityManagerInterface;

/** `monitor.run`: the immediate check of `POST /monitors/{id}/run` at the builtin location (agents report on their own schedule). */
final readonly class MonitorJobs implements JobAction
{
    public function __construct(private EntityManagerInterface $em, private MonitorRunner $runner)
    {
    }

    public static function types(): array
    {
        return ['monitor.run'];
    }

    public function run(Job $job): ?array
    {
        $monitor = $this->em->find(Monitor::class, $job->getPayload()['monitorId']) ?? throw new JobFailure('monitor.not_found');
        $result = $this->runner->check($monitor, time(), true);

        return ['ok' => $result->ok, 'responseMs' => $result->responseMs, 'statusCode' => $result->statusCode, 'errorKey' => $result->errorKey];
    }

    public function failed(Job $job): void
    {
    }
}
