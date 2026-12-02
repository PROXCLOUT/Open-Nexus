<?php

declare(strict_types=1);

namespace App\Job;

use App\Entity\Job;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The step-by-step log of a job (test run of a store template, install and update of an extension, stack install): every step with status,
 * start and end time and duration; a failing nexusd call with op name, error code and nexusd's own message; a script step with the output
 * nexusd returned. It is saved after every change, so a second request can read it while the job runs, and it stays on the job after a failure.
 *
 * Nothing secret gets in: the values handed in as `$secrets` and the usual credential shapes (`https://user:pass@`, tokens) are replaced by `***`
 * before anything is stored, the message and the output are bounded, the whole log has a fixed size (the oldest outputs shrink first).
 */
final readonly class JobLog
{
    public const MAX_ENTRIES = 60;
    public const MAX_BYTES = 393216;
    public const MAX_MESSAGE = 600;
    /** Output of one script run: what nexusd returns at most (`StoreScripts::MAX_OUTPUT`). */
    public const MAX_OUTPUT = 65536;
    /** What an older step keeps of its output when the log as a whole gets too big. */
    private const SHRUNK_OUTPUT = 4096;

    public function __construct(private EntityManagerInterface $em)
    {
    }

    /**
     * Runs `$fn` as a logged step: the entry shows as `running` (with its start time) while `$fn` works and is closed as `ok` or `failed`.
     * A script step hands its run over through `$run` (result => `{phase, exitCode, stdout, stderr, truncated, timedOut}` or null); an exit code
     * other than 0 marks the step as `failed`, but does not throw.
     *
     * @template T
     *
     * @param \Closure(): T                         $fn
     * @param list<string>                          $secrets values that must never show up
     * @param (\Closure(T): (array<string, mixed>|null))|null $run
     *
     * @return T
     */
    public function step(Job $job, string $step, ?string $op, ?string $detail, \Closure $fn, array $secrets = [], ?\Closure $run = null): mixed
    {
        $index = $this->open($job, $step, $op, $detail, $secrets);
        $started = hrtime(true);
        try {
            $result = $fn();
        } catch (NexusdException $e) {
            $this->close($job, $index, 'failed', $started, ['code' => $e->publicCode(), 'httpStatus' => $e->httpStatus, 'message' => self::scrub($e->getMessage(), $secrets)], null, $secrets);

            throw $e;
        } catch (JobFailure $e) {
            // the readable reason (e.g. the last lines of a failed store script) goes into the step, so a parent job's log says what broke
            $reason = is_string($e->params['output'] ?? null) ? trim($e->params['output']) : '';
            $this->close($job, $index, 'failed', $started, ['code' => $e->errorCode, 'httpStatus' => 0, 'message' => self::scrub($reason, $secrets, 2000)], null, $secrets);

            throw $e;
        } catch (\Throwable $e) {
            $this->close($job, $index, 'failed', $started, ['code' => 'internal.error', 'httpStatus' => 0, 'message' => self::scrub($e->getMessage(), $secrets)], null, $secrets);

            throw $e;
        }
        $output = $run === null ? null : $run($result);
        $this->close($job, $index, $output !== null && (int) ($output['exitCode'] ?? 0) !== 0 ? 'failed' : 'ok', $started, null, $output, $secrets);

        return $result;
    }

    /**
     * Copies the failed script runs of a child job (stdout/stderr tails, exit code) into the parent's log, so the log of a stack
     * install shows the output of the step that broke and not only "child job failed" (found on the real host with KIWI).
     */
    public function adoptFailedRuns(Job $parent, Job $child): void
    {
        foreach (($child->getLog()['entries'] ?? []) as $entry) {
            if (($entry['status'] ?? null) === 'failed' && is_array($entry['run'] ?? null)) {
                $this->append($parent, ['step' => (string) $entry['step'], 'status' => 'failed', 'op' => $entry['op'] ?? null, 'detail' => 'child job '.$child->getId().(isset($entry['detail']) ? ' · '.$entry['detail'] : ''), 'startedAt' => $entry['startedAt'] ?? null, 'finishedAt' => $entry['finishedAt'] ?? null, 'durationMs' => $entry['durationMs'] ?? null, 'error' => $entry['error'] ?? null, 'run' => $entry['run']]);
            }
        }
    }

    /**
     * Progress of the step that is running now (a script that takes minutes): `$note` is appended to its detail, replacing an earlier note
     * ("… · läuft seit 2 min"). The log is saved, so a second request sees it while the job runs.
     *
     * @param list<string> $secrets
     */
    public function progress(Job $job, string $note, array $secrets = []): void
    {
        $log = $job->getLog();
        foreach (array_reverse(array_keys($log['entries'] ?? [])) as $i) {
            if (($log['entries'][$i]['status'] ?? null) !== 'running') {
                continue;
            }
            $base = preg_replace('/(?: · |^)läuft seit \d+ (?:s|min)$/u', '', (string) ($log['entries'][$i]['detail'] ?? '')) ?? '';
            $log['entries'][$i]['detail'] = self::scrub(($base === '' ? '' : $base.' · ').$note, $secrets, 300);
            $this->save($job, $log);

            return;
        }
    }

    /** A step that did not happen (nothing to do, or an earlier step ended the run). */
    public function skip(Job $job, string $step, ?string $detail = null): void
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $this->append($job, ['step' => $step, 'status' => 'skipped', 'op' => null, 'detail' => $detail, 'startedAt' => $now, 'finishedAt' => $now, 'durationMs' => 0, 'error' => null, 'run' => null]);
    }

    /** @return array{jobId: string, status: string, truncated: bool, entries: list<array<string, mixed>>} `JobLog` */
    public function read(Job $job): array
    {
        $log = $job->getLog() ?? [];

        return ['jobId' => $job->getId(), 'status' => $job->getStatus(), 'truncated' => (bool) ($log['truncated'] ?? false), 'entries' => $log['entries'] ?? []];
    }

    /** The log as plain text (download, copy). */
    public function text(Job $job): string
    {
        $log = $this->read($job);
        $out = ["Job {$job->getId()} ({$job->getType()}) — {$log['status']}"];
        $out[] = str_repeat('=', 60);
        foreach ($log['entries'] as $e) {
            $attempt = (int) ($e['attempt'] ?? 1) > 1 ? ' (attempt '.$e['attempt'].')' : '';
            $out[] = sprintf('[%s] %-7s %s%s%s%s', $e['startedAt'], strtoupper((string) $e['status']), $e['step'], $e['op'] !== null ? ' ('.$e['op'].')' : '', isset($e['durationMs']) && $e['status'] !== 'running' ? ' '.self::seconds((int) $e['durationMs']) : '', $attempt);
            $e['detail'] === null || $out[] = '    '.$e['detail'];
            if (($e['error'] ?? null) !== null) {
                $out[] = '    error: '.$e['error']['code'].($e['error']['httpStatus'] > 0 ? ' (HTTP '.$e['error']['httpStatus'].')' : '').($e['error']['message'] !== '' && $e['error']['message'] !== $e['error']['code'] ? ' — '.$e['error']['message'] : '');
            }
            if (($e['run'] ?? null) !== null) {
                $r = $e['run'];
                $out[] = '    exit code '.$r['exitCode'].($r['timedOut'] ? ', timed out' : '').($r['truncated'] ? ', output truncated' : '');
                foreach (['stdout', 'stderr'] as $stream) {
                    if (($r[$stream] ?? '') !== '') {
                        $out[] = "    --- {$stream} ---";
                        $out[] = rtrim($r[$stream]);
                    }
                }
            }
        }
        $log['truncated'] && $out[] = '(log truncated: older entries were left out)';

        return implode("\n", $out)."\n";
    }

    /** @return array<string, mixed>|null the last step that failed with an error (a failing nexusd call or job failure), not a script that exited with an error */
    public function lastFailure(Job $job): ?array
    {
        foreach (array_reverse($job->getLog()['entries'] ?? []) as $e) {
            if ($e['status'] === 'failed' && ($e['error'] ?? null) !== null) {
                return $e;
            }
        }

        return null;
    }

    /** The last lines of the last script output in the log (stderr first, else stdout): evidence for the error state of a failed test run. */
    public function lastOutput(Job $job, int $max = 400): string
    {
        foreach (array_reverse($job->getLog()['entries'] ?? []) as $e) {
            $run = $e['run'] ?? null;
            if ($run !== null) {
                $text = trim((string) ($run['stderr'] !== '' ? $run['stderr'] : $run['stdout']));

                return $text === '' ? '' : mb_substr($text, -$max);
            }
        }

        return '';
    }

    /** @param list<string> $secrets */
    public static function scrub(string $text, array $secrets = [], int $max = self::MAX_MESSAGE): string
    {
        foreach ($secrets as $secret) {
            strlen($secret) >= 3 && $text = str_replace($secret, '***', $text);
        }
        $text = preg_replace(
            ['~(?<=://)[^/\s:@]+:[^/\s@]+@~', '~\b(?:gh[pousr]_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,}|glpat-[A-Za-z0-9_-]{16,})~', '~(?i)\b(bearer)\s+[A-Za-z0-9._\~+/=-]{12,}~'],
            ['***@', '***', '$1 ***'],
            $text,
        ) ?? $text;

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max).' …' : $text;
    }

    private static function seconds(int $ms): string
    {
        return $ms < 1000 ? $ms.' ms' : number_format($ms / 1000, 1, '.', '').' s';
    }

    /** @param list<string> $secrets */
    private function open(Job $job, string $step, ?string $op, ?string $detail, array $secrets): int
    {
        return $this->append($job, ['step' => $step, 'status' => 'running', 'op' => $op, 'detail' => $detail === null ? null : self::scrub($detail, $secrets, 300), 'startedAt' => gmdate('Y-m-d\TH:i:s\Z'), 'finishedAt' => null, 'durationMs' => null, 'error' => null, 'run' => null]);
    }

    /**
     * @param array<string, mixed>|null $entry
     *
     * @return int index of the entry
     */
    private function append(Job $job, array $entry): int
    {
        $log = $job->getLog() ?? ['entries' => [], 'truncated' => false];
        $entry = ['seq' => ($log['seq'] ?? 0) + 1, 'attempt' => max(1, $job->getAttempts())] + $entry;
        $log['seq'] = $entry['seq'];
        $log['entries'][] = $entry;
        if (count($log['entries']) > self::MAX_ENTRIES) {
            $log['entries'] = array_slice($log['entries'], -self::MAX_ENTRIES);
            $log['truncated'] = true;
        }
        $this->save($job, $log);

        return count($log['entries']) - 1;
    }

    /**
     * @param array<string, mixed>|null $error
     * @param array<string, mixed>|null $run
     * @param list<string>              $secrets
     */
    private function close(Job $job, int $index, string $status, int $started, ?array $error, ?array $run, array $secrets): void
    {
        $log = $job->getLog() ?? ['entries' => []];
        if (!isset($log['entries'][$index])) {
            return;
        }
        $entry = &$log['entries'][$index];
        // the live note "läuft seit …" belongs to a running step; the finished step shows its duration instead
        isset($entry['detail']) && $entry['detail'] = preg_replace('/(?: · |^)läuft seit \d+ (?:s|min)$/u', '', (string) $entry['detail']) ?? $entry['detail'];
        $entry['status'] = $status;
        $entry['finishedAt'] = gmdate('Y-m-d\TH:i:s\Z');
        $entry['durationMs'] = (int) round((hrtime(true) - $started) / 1_000_000);
        $entry['error'] = $error;
        if ($run !== null) {
            $entry['run'] = [
                'phase' => (string) ($run['phase'] ?? ''), 'exitCode' => (int) ($run['exitCode'] ?? 0),
                'stdout' => self::tail((string) ($run['stdout'] ?? ''), $secrets), 'stderr' => self::tail((string) ($run['stderr'] ?? ''), $secrets),
                'truncated' => (bool) ($run['truncated'] ?? false), 'timedOut' => (bool) ($run['timedOut'] ?? false), 'durationMs' => (int) ($run['durationMs'] ?? 0),
            ];
        }
        unset($entry);
        $this->save($job, $log);
    }

    /** @param list<string> $secrets */
    private static function tail(string $text, array $secrets): string
    {
        foreach ($secrets as $secret) {
            strlen($secret) >= 3 && $text = str_replace($secret, '***', $text);
        }
        $text = self::scrub($text, [], PHP_INT_MAX);

        return strlen($text) > self::MAX_OUTPUT ? mb_strcut($text, strlen($text) - self::MAX_OUTPUT) : $text;
    }

    /** @param array<string, mixed> $log */
    private function save(Job $job, array $log): void
    {
        // bounded size: the outputs of the older steps shrink first, the newest step keeps everything
        $last = count($log['entries']) - 1;
        for ($i = 0; $i < $last && strlen(json_encode($log, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '') > self::MAX_BYTES; ++$i) {
            foreach (['stdout', 'stderr'] as $stream) {
                if (isset($log['entries'][$i]['run'][$stream]) && strlen($log['entries'][$i]['run'][$stream]) > self::SHRUNK_OUTPUT) {
                    $log['entries'][$i]['run'][$stream] = mb_strcut($log['entries'][$i]['run'][$stream], strlen($log['entries'][$i]['run'][$stream]) - self::SHRUNK_OUTPUT);
                    $log['entries'][$i]['run']['truncated'] = true;
                }
            }
        }
        $job->setLog($log);
        $this->em->flush();
    }
}
