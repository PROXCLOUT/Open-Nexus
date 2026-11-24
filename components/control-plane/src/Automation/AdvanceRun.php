<?php

declare(strict_types=1);

namespace App\Automation;

/** "Continue this run": sent when a run starts, a delay has passed, a retry is due or an approval was decided. */
final readonly class AdvanceRun
{
    public function __construct(public string $runId)
    {
    }
}
