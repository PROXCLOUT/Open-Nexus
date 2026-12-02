<?php

declare(strict_types=1);

namespace App\Tests\Support;

use PHPUnit\Framework\TestCase;

/**
 * The control plane must not call a nexusd operation the real nexusd does not have (found on the first real host: `runtime.install` was called by
 * the deploy path, nexusd answered `op.invalid` in 0 ms, the fake of the tests accepted it). The operation names written in `src/` are compared with the
 * operations nexusd registers (`components/nexusd/internal/api/api.go`, the runner table; `ops.Specs` has exactly these, a test in nexusd checks it).
 */
final class NexusdRegistryTest extends TestCase
{
    private const ROOT = __DIR__.'/../../../..';

    /**
     * Operations that are only in the contract so far (docs/feature-status.md: "nur Vertrag"). The control plane calls them, the real nexusd answers
     * `op.invalid`. The list must shrink, never grow: a new call of a missing operation fails the test, and an operation that nexusd gets must leave the list.
     */
    private const CONTRACT_ONLY = ['edge.cert.custom.set', 'package.install', 'package.list', 'package.remove', 'package.resolve'];

    /** @return list<string> op names of the runner table of nexusd */
    private function registered(): array
    {
        $go = file_get_contents(self::ROOT.'/components/nexusd/internal/api/api.go');
        self::assertIsString($go);
        preg_match_all('/^\s*"([a-z_]+(?:\.[a-z_]+)+)":\s+bind\(/m', $go, $m);
        self::assertGreaterThan(100, count($m[1]), 'the runner table of nexusd was not found');

        return array_values(array_unique($m[1]));
    }

    /** @return array<string, string> op name => first file that calls it */
    private function called(): array
    {
        $called = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            // $call('op', ...) (StoreScriptRuns)  ->call('op', ...)  ->call($resource, 'op', ...)  ->cell($resource, 'op', ...)  ->idempotent($resource, 'op', ...)
            preg_match_all('/(?:->(?:call|cell|idempotent)|\$call)\(\s*(?:[^\'",()]+(?:\([^()]*\))?\s*,\s*)?\'([a-z_]+(?:\.[a-z_]+)+)\'/', $source, $m);
            foreach ($m[1] as $op) {
                $called[$op] ??= substr($file->getPathname(), strlen(dirname(__DIR__, 2)) + 1);
            }
        }
        ksort($called);

        return $called;
    }

    public function testEveryOperationTheControlPlaneCallsExistsInNexusd(): void
    {
        $called = $this->called();
        self::assertGreaterThan(40, count($called), 'the calls in src/ were not found');
        $unknown = [];
        foreach (array_diff(array_keys($called), $this->registered(), self::CONTRACT_ONLY) as $op) {
            $unknown[] = $op.' ('.$called[$op].')';
        }

        self::assertSame([], $unknown, 'the control plane calls operations that nexusd does not register');
    }

    public function testTheContractOnlyListIsNotStale(): void
    {
        self::assertSame([], array_values(array_intersect(self::CONTRACT_ONLY, $this->registered())), 'nexusd has these operations now: remove them from CONTRACT_ONLY');
        self::assertSame([], array_values(array_diff(self::CONTRACT_ONLY, array_keys($this->called()))), 'the control plane no longer calls these: remove them from CONTRACT_ONLY');
    }

    public function testTheRegexFindsTheKnownCallShapes(): void
    {
        $called = $this->called();
        foreach (['runtime.install', 'workload.deploy', 'store.script.start', 'store.script.status', 'store.script.cancel', 'cell.clone', 'cell.egress.set', 'database.create'] as $op) {
            self::assertArrayHasKey($op, $called, "{$op} is called in src/ and must be found");
        }
    }
}
