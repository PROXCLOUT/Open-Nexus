<?php

declare(strict_types=1);

namespace App\Automation;

use App\Entity\Approval;
use App\Entity\Automation;
use App\Entity\AutomationRun;
use App\Entity\Job;
use App\Job\JobAction;
use App\Job\JobFailure;
use Doctrine\ORM\EntityManagerInterface;

/** `automation.run` (a manual start or a retry: the run goes through the queue like every other action) and `automation.delete`. Both are idempotent. */
final readonly class AutomationJobs implements JobAction
{
    public function __construct(private EntityManagerInterface $em, private Engine $engine)
    {
    }

    public static function types(): array
    {
        return ['automation.run', 'automation.delete'];
    }

    public function run(Job $job): ?array
    {
        $p = $job->getPayload();

        return $job->getType() === 'automation.run' ? $this->start((string) $p['runId']) : $this->delete((string) $p['automationId']);
    }

    public function failed(Job $job): void
    {
    }

    /** @return array<string, mixed> */
    private function start(string $runId): array
    {
        $run = $this->em->find(AutomationRun::class, $runId) ?? throw new JobFailure('automationrun.not_found');
        $this->engine->advance($runId); // a failing step fails the run, not the job: the run record tells why
        $this->em->refresh($run);

        return ['runId' => $runId, 'status' => $run->getStatus()];
    }

    private function delete(string $automationId): ?array
    {
        $automation = $this->em->find(Automation::class, $automationId);
        if ($automation === null) {
            return null;
        }
        foreach ($this->em->getRepository(Approval::class)->findBy(['automationId' => $automationId]) as $approval) {
            $approval->isPending() && $approval->decide(Approval::REJECTED, 'system', 'automation_deleted');
        }
        $this->em->flush(); // the rejections first
        $this->em->createQuery('DELETE '.AutomationRun::class.' r WHERE r.automationId = :a')->setParameter('a', $automationId)->execute();
        $this->em->remove($automation);
        $this->em->flush();

        return null;
    }
}
