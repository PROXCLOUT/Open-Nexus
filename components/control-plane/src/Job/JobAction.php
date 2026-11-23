<?php

declare(strict_types=1);

namespace App\Job;

use App\Entity\Job;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Work behind one job type. Register with #[AsTaggedItem(index: 'job.type')].
 * Must be idempotent: Messenger may run it again after a failure.
 */
#[AutoconfigureTag('nexus.job_action')]
interface JobAction
{
    /** @throws \App\Nexusd\NexusdException|JobFailure */
    public function run(Job $job): void;

    /** Called once when the job has failed for good (compensation, notification). */
    public function failed(Job $job): void;
}
