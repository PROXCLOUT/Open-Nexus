<?php

declare(strict_types=1);

namespace App\Stack;

use App\Entity\Job;
use App\Entity\Stack;
use App\Entity\StackRevision;
use App\Job\JobAction;
use App\Job\JobFailure;
use Doctrine\ORM\EntityManagerInterface;

/** Job types of a stack (ADR-0030): inspect the ref, deploy a revision (also a rollback), start/stop/restart, delete, route the domains again. */
final readonly class StackJobs implements JobAction
{
    public function __construct(private EntityManagerInterface $em, private StackRunner $runner)
    {
    }

    public static function types(): array
    {
        return ['stacks.inspect', 'stacks.deploy', 'stacks.control', 'stacks.delete', 'stacks.route'];
    }

    public function run(Job $job): ?array
    {
        $stack = $this->em->find(Stack::class, (string) ($job->getPayload()['stackId'] ?? '')) ?? throw new JobFailure('stack.not_found');
        $stack->getEnvironment()->getStatus() === 'provisioning' && throw JobFailure::notReady();
        $p = $job->getPayload();

        return match ($job->getType()) {
            'stacks.inspect' => $this->runner->inspect($stack, $job, isset($p['ref']) ? (string) $p['ref'] : null),
            'stacks.deploy' => $this->runner->deploy($stack, $this->revision($p) ?? throw new JobFailure('stack.revision_not_found'), $job),
            'stacks.control' => $this->runner->control($stack, (string) $p['action'], isset($p['composeService']) ? (string) $p['composeService'] : null, $job),
            'stacks.delete' => $this->runner->delete($stack, (bool) ($p['purgeData'] ?? false), $job),
            default => $this->runner->route($stack, $job),
        };
    }

    public function failed(Job $job): void
    {
        $stack = $this->em->find(Stack::class, (string) ($job->getPayload()['stackId'] ?? ''));
        if ($stack === null) {
            return;
        }
        match ($job->getType()) {
            'stacks.deploy' => $this->runner->failed($stack, $this->revision($job->getPayload()), $job),
            'stacks.delete' => $this->deleteFailed($stack),
            'stacks.inspect' => $this->inspectFailed($stack, $job),
            default => null,
        };
    }

    /** @param array<string, mixed> $payload */
    private function revision(array $payload): ?StackRevision
    {
        return isset($payload['revisionId']) ? $this->em->find(StackRevision::class, (string) $payload['revisionId']) : null;
    }

    /** A stack whose removal failed is not "deleting" for ever: it is back as it was, the operator can try again. */
    private function deleteFailed(Stack $stack): void
    {
        $stack->setStatus($stack->getCurrentRevisionId() === null ? 'draft' : 'online');
        $this->em->flush();
    }

    /** What the check found out is kept (the panel shows the reason next to the button); the earlier good inspection stays. */
    private function inspectFailed(Stack $stack, Job $job): void
    {
        $stack->setDiagnosis(['code' => $job->getErrorCode() ?? 'internal.error', 'params' => $job->getErrorParams(), 'during' => 'inspect']);
        $this->em->flush();
    }
}
