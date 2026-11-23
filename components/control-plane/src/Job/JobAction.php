<?php

declare(strict_types=1);

namespace App\Job;

use App\Entity\Job;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Work behind one or more job types (a module's actions grouped in one class, switching on `$job->getType()`).
 * Must be idempotent: Messenger may run it again after a failure.
 */
#[AutoconfigureTag('nexus.job_action')]
interface JobAction
{
    /** @return list<string> job types handled by this class */
    public static function types(): array;

    /**
     * @return array<string, mixed>|null result stored on the job (readable via GET /jobs/{id}); one-time secrets go through Job::setSecrets
     *
     * @throws \App\Nexusd\NexusdException|JobFailure
     */
    public function run(Job $job): ?array;

    /** Called once when the job has failed for good (compensation, notification). */
    public function failed(Job $job): void;
}
