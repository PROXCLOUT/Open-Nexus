<?php

declare(strict_types=1);

namespace App\Job;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/** Lookup of the job action behind a job type, shared by the job handler and the listener that gives lost jobs up. */
final class JobActions
{
    /** @var array<string, JobAction>|null job type => action */
    private ?array $byType = null;

    /** @param iterable<JobAction> $actions */
    public function __construct(
        #[AutowireIterator('nexus.job_action')]
        private readonly iterable $actions,
    ) {
    }

    /** @throws \LogicException no action handles the type */
    public function for(string $type): JobAction
    {
        if ($this->byType === null) {
            // built completely before it is kept: if one action cannot be created, the next job tries again instead of
            // finding a half map ("No action for job type ..." for every type after the broken one, real VPS 2026-12-03)
            $byType = [];
            foreach ($this->actions as $action) {
                foreach ($action::types() as $t) {
                    $byType[$t] = $action;
                }
            }
            $this->byType = $byType;
        }

        return $this->byType[$type] ?? throw new \LogicException("No action for job type '{$type}'");
    }
}
