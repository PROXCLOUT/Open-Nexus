<?php

declare(strict_types=1);

namespace App\Monitoring;

/**
 * The network seam of monitoring: one check of a target. The real implementation (`NetworkProbe`) talks to the network; tests use a double.
 * An implementation never returns or keeps anything of the target's answer except the numbers and the error key of `ProbeResult`.
 */
interface Probe
{
    /**
     * @param array<string, mixed> $spec         the `MonitorSpec`
     * @param bool                 $allowPrivate platform monitors of operators may reach private addresses (nodes); customer monitors never
     */
    public function run(string $type, array $spec, bool $allowPrivate): ProbeResult;
}
