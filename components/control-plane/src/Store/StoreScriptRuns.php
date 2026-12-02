<?php

declare(strict_types=1);

namespace App\Store;

use App\Entity\Environment;
use App\Entity\Job;
use App\Entity\Service;
use App\Job\JobFailure;
use App\Job\JobLog;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Runs one store script in a cell as a DETACHED run (nexusd `store.script.start`, then `store.script.status` until it is over). A script
 * (composer install + npm build) can take 30 minutes, longer than one nexusd operation may last (140 s: real host, KIWI), so the job
 * polls. The run id is derived from the job and the step, so a retried job (worker killed, nexusd restarted) ATTACHES to the run that
 * is going or has finished instead of starting the installer a second time.
 *
 * The result has the shape of the old `store.script.run` answer (`exitCode`, `stdout`, `stderr`, `truncated`, `timedOut`, `durationMs`,
 * `scriptPath`), so the callers keep their logic. A run nexusd lost (process gone without an exit code: cell restarted) is a
 * `JobFailure('store.script_lost')`; it is not retried, because a retry would attach to the same lost run.
 */
final readonly class StoreScriptRuns
{
    /** Seconds the control plane waits beyond `timeoutSeconds` for a run that nexusd does not end (a stuck run is cancelled). */
    public const MARGIN_SECONDS = 90;
    /** Failed polls in a row (nexusd restarting, network) before the job gives up and lets the retry attach again. */
    private const MAX_POLL_FAILURES = 30;

    public function __construct(
        private JobLog $log,
        private Cells $cells,
        #[Autowire('%env(int:NEXUS_STORE_POLL_SECONDS)%')]
        private int $pollSeconds = 4,
    ) {
    }

    /**
     * The `$call` for the cell of an environment or service: `store.script.start` takes the service like `store.script.run` did, status and cancel
     * name the run in the cell only (no `service`).
     *
     * @return \Closure(string, array<string, mixed>, string): array<string, mixed>
     */
    public function via(Environment|Service $resource): \Closure
    {
        return fn (string $op, array $args, string $requestId): array => $op === 'store.script.start'
            ? $this->cells->call($resource, $op, $args, $requestId)
            : $this->cells->client($resource)->call($op, ['cell' => $this->cells->name($resource)] + $args, $requestId);
    }

    /**
     * The `$call` for an explicit cell of an environment's node (test run: the cell is a copy, not the environment's own).
     *
     * @return \Closure(string, array<string, mixed>, string): array<string, mixed>
     */
    public function viaCell(Environment $environment, string $cell): \Closure
    {
        return fn (string $op, array $args, string $requestId): array => $this->cells->client($environment)->call($op, ['cell' => $cell] + $args, $requestId);
    }

    /** Deterministic run id (`^[a-z0-9][a-z0-9-]{7,63}$`) of a step of a job. */
    public static function runId(Job $job, string $stepKey): string
    {
        return 'r'.substr(hash('sha256', $job->getId().'|'.$stepKey), 0, 40);
    }

    /**
     * @param array<string, mixed>                                         $args    the arguments of `store.script.run` (with `cell`, without `runId`)
     * @param \Closure(string, array<string, mixed>, string): array<string, mixed> $call (op, args, requestId) => result: sends the op to the cell's node
     *
     * @return array<string, mixed>
     *
     * @throws NexusdException
     * @throws JobFailure
     */
    public function execute(Job $job, string $stepKey, array $args, \Closure $call): array
    {
        $runId = self::runId($job, $stepKey);
        $call('store.script.start', $args + ['runId' => $runId], $job->step($stepKey.':start'));

        $env = (array) ($args['env'] ?? []);
        $secretKeys = array_values((array) ($args['secretKeys'] ?? []));
        $secrets = array_intersect_key($env, array_flip($secretKeys));
        $status = ['runId' => $runId, 'env' => $secrets === [] ? new \stdClass() : $secrets, 'secretKeys' => $secretKeys];
        $limit = (int) ($args['timeoutSeconds'] ?? 0) + self::MARGIN_SECONDS;
        $secretValues = array_values(array_map('strval', $secrets));
        $started = time();
        $failures = 0;
        $shown = '';
        while (true) {
            try {
                $result = $call('store.script.status', $status, bin2hex(random_bytes(16)));
                $failures = 0;
            } catch (NexusdException $e) {
                if (!$e->isRetryable() || ++$failures > self::MAX_POLL_FAILURES) {
                    throw $e;
                }
                $this->pause($this->pollSeconds);

                continue;
            }
            if (($result['state'] ?? 'running') === 'finished') {
                break;
            }
            $elapsed = max(time() - $started, intdiv((int) ($result['durationMs'] ?? 0), 1000));
            if ($elapsed > $limit) { // nexusd's own `timeout` did not end it: stop it and report what a timeout reports
                try {
                    $call('store.script.cancel', ['runId' => $runId], $job->step($stepKey.':cancel'));
                } catch (NexusdException) {
                }

                return ['exitCode' => 124, 'timedOut' => true] + $result + ['stdout' => '', 'stderr' => '', 'truncated' => false];
            }
            $text = self::since($elapsed);
            if ($text !== $shown) {
                $this->log->progress($job, $text, $secretValues);
                $shown = $text;
            }
            $this->pause($elapsed < 60 ? $this->pollSeconds : $this->pollSeconds * 3);
        }
        if (($result['error'] ?? '') !== '') {
            throw new JobFailure((string) $result['error'], ['phase' => (string) ($args['phase'] ?? '')]);
        }

        return $result;
    }

    /** "läuft seit 40 s" / "läuft seit 2 min": what the job log shows while the script runs. */
    public static function since(int $seconds): string
    {
        return $seconds < 60 ? 'läuft seit '.(intdiv($seconds, 10) * 10).' s' : 'läuft seit '.intdiv($seconds, 60).' min';
    }

    private function pause(int $seconds): void
    {
        $seconds > 0 && sleep($seconds);
    }
}
