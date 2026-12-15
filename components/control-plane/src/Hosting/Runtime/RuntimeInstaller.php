<?php

declare(strict_types=1);

namespace App\Hosting\Runtime;

use App\Entity\Job;
use App\Entity\Service;
use App\Job\JobLog;
use App\Nexusd\Cells;

/** Hangs the PHP or Node.js runtime from the node store into the cell before a deployment (`runtime.install`); other services have nothing to install. */
final readonly class RuntimeInstaller
{
    public function __construct(private Cells $cells, private JobLog $log)
    {
    }

    /** @return array<string, mixed>|null the result of `runtime.install`, null when the service has no managed runtime */
    public function install(Service $service, Job $job): ?array
    {
        $spec = $service->getSpec();
        [$kind, $settings] = match (true) {
            $service->getKind() === 'website' && isset($spec['php']) && !RuntimeSpecs::isDefaultPhp($spec['php'], $spec['runtime']) => ['php', ['engine' => $spec['php']['engine'], 'workerMode' => $spec['php']['workerMode'], 'extensions' => $spec['php']['extensions']] + RuntimeSpecs::phpPayload($spec['php'])['settings']],
            $service->getKind() === 'app' && ($spec['runtime'] ?? 'container') === 'node' && !in_array($spec['source']['type'] ?? '', ['upload', 'stack'], true) => ['node', array_diff_key(RuntimeSpecs::nodePayload($spec['node']), ['version' => 1])],
            default => [null, []],
        };
        if ($kind === null) {
            return null;
        }
        $version = $kind === 'php' ? $spec['php']['version'] : $spec['node']['version'];

        return $this->log->step($job, 'runtime_install', 'runtime.install', $kind.' '.$version, fn () => $this->cells->call($service, 'runtime.install', ['kind' => $kind, 'version' => $version, 'settings' => $settings], $job->step('runtime.install')));
    }
}
