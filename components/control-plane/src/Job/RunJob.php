<?php

declare(strict_types=1);

namespace App\Job;

/** Queue message; the job row holds everything else. */
final readonly class RunJob
{
    public function __construct(public string $jobId)
    {
    }
}
