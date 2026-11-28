<?php

declare(strict_types=1);

namespace App\Tests\Job;

use App\Entity\Job;
use App\Job\JobFailure;
use App\Job\JobLog;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/** The step log of a job: bounded, never with a secret, kept when a step fails. */
final class JobLogTest extends TestCase
{
    private function log(): JobLog
    {
        return new JobLog($this->createStub(EntityManagerInterface::class));
    }

    private function job(): Job
    {
        return new Job('store.item_test_run', null, null, [], 'user', null, 'target');
    }

    public function testASuccessfulStepHasTimesAndDuration(): void
    {
        $job = $this->job();
        $result = $this->log()->step($job, 'clone', 'cell.clone', 'c-1', static fn () => ['ok' => true]);
        self::assertSame(['ok' => true], $result);
        $entry = $job->getLog()['entries'][0];
        self::assertSame(['clone', 'ok', 'cell.clone', 'c-1'], [$entry['step'], $entry['status'], $entry['op'], $entry['detail']]);
        self::assertNotNull($entry['startedAt']);
        self::assertNotNull($entry['finishedAt']);
        self::assertIsInt($entry['durationMs']);
        self::assertNull($entry['error']);
    }

    public function testAFailingNexusdCallKeepsOpCodeAndTheScrubbedMessage(): void
    {
        $job = $this->job();
        try {
            $this->log()->step($job, 'egress', 'cell.egress.set', null, static function (): never {
                throw new NexusdException('op.invalid', 400, 'rejected: hunter22 at https://bob:pw123@git.example.org/x.git and ghp_abcdefghijklmnopqrstuvwxyz0123456789');
            }, ['hunter22']);
            self::fail('the exception goes on');
        } catch (NexusdException) {
        }
        $entry = $job->getLog()['entries'][0];
        self::assertSame(['failed', 'op.invalid', 400], [$entry['status'], $entry['error']['code'], $entry['error']['httpStatus']]);
        $json = json_encode($job->getLog());
        foreach (['hunter22', 'pw123', 'ghp_abcdefghijklmnopqrstuvwxyz0123456789'] as $secret) {
            self::assertStringNotContainsString($secret, $json);
        }
        self::assertStringContainsString('https://***@git.example.org/x.git', $entry['error']['message']);
        self::assertSame($entry, $this->log()->lastFailure($job));
    }

    public function testJobFailuresAreLoggedToo(): void
    {
        $job = $this->job();
        try {
            $this->log()->step($job, 'backup', null, null, static fn () => throw new JobFailure('environment.not_found'));
        } catch (JobFailure) {
        }
        self::assertSame('environment.not_found', $job->getLog()['entries'][0]['error']['code']);
    }

    public function testScriptOutputIsRedactedAgainAndANonZeroExitMarksTheStepFailed(): void
    {
        $job = $this->job();
        $this->log()->step($job, 'script_install', 'store.script.run', null, static fn () => ['phase' => 'install', 'exitCode' => 2, 'stdout' => "step 1\npassword=Sup3rSecret!\n", 'stderr' => "fatal: auth with Sup3rSecret! failed\n", 'truncated' => false, 'timedOut' => false, 'durationMs' => 5], ['Sup3rSecret!'], static fn (array $r) => $r);
        $entry = $job->getLog()['entries'][0];
        self::assertSame('failed', $entry['status']);
        self::assertSame(2, $entry['run']['exitCode']);
        self::assertStringNotContainsString('Sup3rSecret', json_encode($entry));
        self::assertStringContainsString('password=***', $entry['run']['stdout']);
        self::assertSame('fatal: auth with *** failed', $this->log()->lastOutput($job));
        $text = $this->log()->text($job);
        self::assertStringContainsString('script_install (store.script.run)', $text);
        self::assertStringNotContainsString('Sup3rSecret', $text);
    }

    public function testTheLogHasAFixedSizeAndKeepsTheNewestStepWhole(): void
    {
        $job = $this->job();
        $log = $this->log();
        $big = str_repeat("line of output\n", 4500); // ~64 KiB
        for ($i = 0; $i < 10; ++$i) {
            $log->step($job, 'script_install', 'store.script.run', null, static fn () => ['exitCode' => 0, 'stdout' => $big, 'stderr' => ''], [], static fn (array $r) => $r);
        }
        $stored = $job->getLog();
        self::assertLessThanOrEqual(JobLog::MAX_BYTES, strlen(json_encode($stored)));
        self::assertGreaterThan(60000, strlen($stored['entries'][9]['run']['stdout']), 'the newest output is whole');
        self::assertLessThanOrEqual(4096, strlen($stored['entries'][0]['run']['stdout']), 'older outputs shrank');

        for ($i = 0; $i < JobLog::MAX_ENTRIES + 5; ++$i) {
            $log->skip($job, 'cleanup');
        }
        self::assertCount(JobLog::MAX_ENTRIES, $job->getLog()['entries']);
        self::assertTrue($job->getLog()['truncated']);
    }
}
