<?php

declare(strict_types=1);

namespace App\Hosting\Cron;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\CronJob;
use App\Entity\CronRun;
use App\Entity\Environment;
use App\Entity\Service;
use App\Entity\User;
use App\Hosting\AccessGate;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Cron jobs of an environment. The command runs inside the cell as the project user: nexusd writes the crontab of the cell
 * (`cron.set`), the cron daemon of the cell executes it. Nothing runs on the host.
 */
final class CronController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly AccessGate $gate,
        private readonly CronService $cron,
        private readonly Audit $audit,
    ) {
    }

    #[Op('GET', '/environments/{environmentId}/cron-jobs', 'listCronJobs', 'cron.read')]
    public function list(string $environmentId, Request $request): JsonResponse
    {
        $environment = $this->environment($environmentId);
        $qb = $this->em->createQueryBuilder()->select('j')->from(CronJob::class, 'j')->where('j.environment = :e')->setParameter('e', $environment);

        return $this->json(Page::from($request)->query($qb, 'j', ['j.name', 'j.command'], ['name' => 'j.name', 'createdAt' => 'j.createdAt'], 'name', static fn (CronJob $j) => $j->toArray()));
    }

    #[Op('POST', '/environments/{environmentId}/cron-jobs', 'createCronJob', 'cron.manage')]
    public function create(string $environmentId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $environment = $this->environment($environmentId);
        $max = (int) ($environment->getSubscription()->effectiveLimits()['maxCronJobs'] ?? 10);
        $this->em->getRepository(CronJob::class)->count(['environment' => $environment]) >= $max && throw ProblemException::conflict('limit.exceeded', ['limit' => 'maxCronJobs', 'max' => $max]);
        $job = new CronJob($environment, 'x', '* * * * *', 'x');
        $this->fill($job, $environment, Body::from($request));
        $this->em->persist($job);
        $this->em->flush();
        $this->cron->sync($environment);
        $this->audit->record($user->getEmail(), 'cron.created', $environment->cellId(), ['environmentId' => $environment->getId(), 'jobId' => $job->getId()], $environment->getSubscription());

        return $this->json($job->toArray(), 201);
    }

    #[Op('PUT', '/environments/{environmentId}/cron-jobs/{cronJobId}', 'updateCronJob', 'cron.manage')]
    public function update(string $environmentId, string $cronJobId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $environment = $this->environment($environmentId);
        $job = $this->job($environment, $cronJobId);
        $this->fill($job, $environment, Body::from($request));
        $this->em->flush();
        $this->cron->sync($environment);
        $this->audit->record($user->getEmail(), 'cron.updated', $environment->cellId(), ['environmentId' => $environment->getId(), 'jobId' => $job->getId()], $environment->getSubscription());

        return $this->json($job->toArray());
    }

    #[Op('DELETE', '/environments/{environmentId}/cron-jobs/{cronJobId}', 'deleteCronJob', 'cron.manage')]
    public function delete(string $environmentId, string $cronJobId, #[CurrentUser] User $user): Response
    {
        $environment = $this->environment($environmentId);
        $job = $this->job($environment, $cronJobId);
        $this->em->remove($job);
        $this->em->flush();
        $this->cron->sync($environment);
        $this->audit->record($user->getEmail(), 'cron.deleted', $environment->cellId(), ['environmentId' => $environment->getId(), 'jobId' => $cronJobId], $environment->getSubscription());

        return new Response(status: 204);
    }

    #[Op('POST', '/environments/{environmentId}/cron-jobs/{cronJobId}/run', 'runCronJob', 'cron.manage')]
    public function run(string $environmentId, string $cronJobId, #[CurrentUser] User $user): JsonResponse
    {
        $environment = $this->environment($environmentId);
        $job = $this->job($environment, $cronJobId);
        $run = $this->cron->run($job, 'manual');
        $this->audit->record($user->getEmail(), 'cron.run', $environment->cellId(), ['environmentId' => $environment->getId(), 'jobId' => $job->getId(), 'exitCode' => $run->getExitCode()], $environment->getSubscription());

        return $this->json($run->toArray());
    }

    #[Op('GET', '/environments/{environmentId}/cron-jobs/{cronJobId}/runs', 'listCronJobRuns', 'cron.read')]
    public function runs(string $environmentId, string $cronJobId, Request $request): JsonResponse
    {
        $job = $this->job($this->environment($environmentId), $cronJobId);
        $qb = $this->em->createQueryBuilder()->select('r')->from(CronRun::class, 'r')->where('r.job = :j')->setParameter('j', $job);

        return $this->json(Page::from($request)->query($qb, 'r', [], ['startedAt' => 'r.startedAt'], '-startedAt', static fn (CronRun $r) => $r->toArray()));
    }

    private function environment(string $environmentId): Environment
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        $this->gate->require($environment, 'cron');

        return $environment;
    }

    private function job(Environment $environment, string $cronJobId): CronJob
    {
        $job = $this->em->find(CronJob::class, $cronJobId);

        return $job !== null && $job->getEnvironment()->getId() === $environment->getId() ? $job : throw ProblemException::notFound('cronjob.not_found');
    }

    private function fill(CronJob $job, Environment $environment, Body $b): void
    {
        $schedule = preg_replace('/\s+/', ' ', trim($b->string('schedule', 1, 200))) ?? '';
        CronSchedule::parse($schedule);
        $command = $b->string('command', 1, 2000);
        preg_match('/[\x00-\x1f\x7f]/', $command) === 1 && throw ProblemException::invalid('command', 'single line without control characters');
        $timezone = $b->optionalString('timezone', 1, 64) ?? 'Europe/Berlin';
        in_array($timezone, \DateTimeZone::listIdentifiers(), true) || throw ProblemException::invalid('timezone', 'IANA time zone');
        $serviceId = $b->has('serviceId') ? $b->optionalString('serviceId', 1, 26) : null;
        if ($serviceId !== null) {
            $service = $this->em->find(Service::class, $serviceId);
            $service !== null && $service->getEnvironment()->getId() === $environment->getId() && !$service->isDatabase() || throw ProblemException::notFound('service.not_found');
        }
        $timeout = $b->optionalInt('timeoutSeconds', 1, 3600) ?? 300;
        $job->replace($b->string('name', 2, 60), $schedule, $command, $timezone, $serviceId, $b->optionalBool('enabled') ?? true, $b->optionalBool('notifyOnFailure') ?? false, $timeout);
    }
}
