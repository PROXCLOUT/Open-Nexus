<?php

declare(strict_types=1);

namespace App\Update;

use App\Entity\Job;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\Nexusd\NexusdClientInterface;
use App\Nexusd\NexusdClients;
use App\Nexusd\NexusdException;
use App\Node\Nodes;

/** `system.update`: applies a version on the local node (`system.update.apply`). */
final readonly class ApplySystemUpdate implements JobAction
{
    public function __construct(
        private NexusdClients $clients,
        private Nodes $nodes,
        private UpdateRun $run,
    ) {
    }

    public static function types(): array
    {
        return ['system.update'];
    }

    public function run(Job $job): ?array
    {
        $version = $job->getPayload()['version'];
        $client = $this->clients->for($this->nodes->local());

        try {
            $result = $client->call('system.update.apply', ['version' => $version], $job->step('system.update.apply'));
        } catch (NexusdException $e) {
            $result = $this->unsuccessfulStart($e, $client, $version);
        }

        // Image hosts stage the version (reboot needed). Installer hosts only started a run that restarts nexusd and the panel:
        // its outcome is read later from host.info (UpdateRun::finalize), by whichever worker lives then.
        if (($result['rebootRequired'] ?? false) === false && $this->installerRun($client, $version)) {
            $this->run->begin($job, $version, $result['previous'] ?? null);

            return ['phase' => 'waiting', 'version' => $version];
        }

        $this->run->applied($job->getId(), $version, $result['previous'] ?? null, $result['rebootRequired'] ?? false);

        return null;
    }

    public function failed(Job $job): void
    {
        $this->run->failed($job->getId(), $job->getPayload()['version'], $job->getErrorCode());
    }

    /**
     * Only "a run of this very version is already going" is a start (attach); everything else fails the job.
     *
     * @return array<string, mixed> the (unknown) start result
     *
     * @throws JobFailure|NexusdException
     */
    private function unsuccessfulStart(NexusdException $e, NexusdClientInterface $client, string $version): array
    {
        if ($e->errorCode === 'update.unsupported_host' || $e->httpStatus === 404 || $e->isNotImplemented()) { // 404: nexusd without the operation
            throw new JobFailure('update.unsupported_host');
        }
        if ($e->errorCode !== 'update.in_progress') {
            throw $e;
        }

        $running = $this->hostUpdate($client);
        if ($running === null) { // image host: the call timed out, repeating it attaches to the run (same version) or says in_progress again (another)
            throw new JobFailure('update.in_progress', retryable: true);
        }
        if (($running['state'] ?? null) === 'running' && $running['version'] === $version) {
            return [];
        }
        throw new JobFailure('update.in_progress', ['version' => $running['version'] ?? null]);
    }

    /** Installer mode: host.info reports the run. Unreachable right after the start (restart) counts as installer mode. */
    private function installerRun(NexusdClientInterface $client, string $version): bool
    {
        try {
            $info = $client->call('host.info');
        } catch (NexusdException) {
            return true;
        }

        return is_array($info['update'] ?? null) && !(($info['update']['version'] ?? null) === $version && $info['update']['state'] === 'succeeded');
    }

    /** @return array<string, mixed>|null */
    private function hostUpdate(NexusdClientInterface $client): ?array
    {
        try {
            $update = $client->call('host.info')['update'] ?? null;
        } catch (NexusdException) {
            return null;
        }

        return is_array($update) ? $update : null;
    }
}
