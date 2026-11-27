<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Ai\Net\AiTargetGuard;
use App\Ai\Runtime\AiRuntime;
use App\Ai\Runtime\FakeAiRuntimeDriver;
use App\Ai\Runtime\NexusdAiRuntimeDriver;
use App\System\Settings\SettingsEngine;

/** The local AI runtime lives in the platform cell p-ai and is driven through nexusd (ADR-0026); tests never start Ollama. */
final class AiRuntimeTest extends AiTestCase
{
    private function enable(bool $on, array $more = []): void
    {
        $settings = static::getContainer()->get(SettingsEngine::class);
        $settings->patch('ai', (int) $settings->read('ai')['version'], ['enabled' => $on] + $more);
    }

    private function reset(): FakeAiRuntimeDriver
    {
        $driver = static::getContainer()->get(FakeAiRuntimeDriver::class);
        $driver->set(false, []);
        $driver->calls = [];
        static::getContainer()->get(AiRuntime::class)->setStatus('absent');

        return $driver;
    }

    public function testRuntimeIsOffByDefaultInFreshSettings(): void
    {
        $this->enable(false);
        $this->reset();

        $section = $this->api('GET', '/system/settings/ai', $this->operator);
        self::assertFalse($section['enabled']);
        self::assertSame(2560, $section['memoryMB']);
        self::assertSame(12, $section['diskGB']);

        $runtime = $this->api('GET', '/system/ai/runtime', $this->operator);
        self::assertFalse($runtime['enabled']);
        self::assertSame('absent', $runtime['status']);
        self::assertFalse($runtime['reachable']);
        self::assertNull($runtime['address']);
    }

    public function testInstallRequiresEnabledSwitch(): void
    {
        $this->enable(false);
        $this->reset();

        $this->api('POST', '/system/ai/runtime', $this->operator, ['action' => 'install']);
        $this->assertProblem(409, 'ai.runtime_disabled');
    }

    public function testInstallAndRemoveViaJobs(): void
    {
        $this->enable(true, ['memoryMB' => 3000, 'cpu' => 1.5, 'keepAlive' => '90s']);
        $driver = $this->reset();

        $job = $this->api('POST', '/system/ai/runtime', $this->operator, ['action' => 'install']);
        self::assertSame(202, $this->statusCode());
        self::assertSame('ai.runtime_install', $job['type']);
        // the settings reach nexusd as limits: whole cores, minutes
        self::assertSame(['memoryMB' => 3000, 'diskGB' => 12, 'cpus' => 2, 'keepAliveMinutes' => 2], $driver->limits);
        $runtime = $this->api('GET', '/system/ai/runtime', $this->operator);
        self::assertSame('ready', $runtime['status']);
        self::assertTrue($runtime['reachable']);
        self::assertSame(FakeAiRuntimeDriver::ADDRESS, $runtime['address']);
        self::assertSame('0.40.18', $runtime['version']);
        self::assertSame(3000, $runtime['memoryLimitMB']);
        self::assertStringContainsString('ai.runtime_install', $this->auditDump());
        // the install sets up the local provider (ollama without URL) exactly once
        $local = array_values(array_filter($this->api('GET', '/system/ai/providers', $this->operator)['items'], static fn (array $p) => $p['type'] === 'ollama'));
        self::assertCount(1, $local);
        self::assertNull($local[0]['baseUrl'] ?? null);
        self::assertTrue($local[0]['enabled']);
        $this->api('POST', '/system/ai/runtime', $this->operator, ['action' => 'install']);
        self::assertCount(1, array_filter($this->api('GET', '/system/ai/providers', $this->operator)['items'], static fn (array $p) => $p['type'] === 'ollama'));

        $plan = $this->api('POST', '/system/ai/runtime', $this->operator, ['action' => 'remove']);
        self::assertSame(200, $this->statusCode());
        self::assertSame('ai.runtime.remove', $plan['action']);
        self::assertNotContains('set:off', $driver->calls);
        $job = $this->api('POST', '/system/ai/runtime', $this->operator, ['action' => 'remove', 'confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame('ai.runtime_remove', $job['type']);
        self::assertContains('set:off', $driver->calls);
        $runtime = $this->api('GET', '/system/ai/runtime', $this->operator);
        self::assertSame('absent', $runtime['status']);
        self::assertFalse($runtime['reachable']);
    }

    public function testFailedInstallShowsTheNexusdErrorCode(): void
    {
        $this->enable(true);
        $driver = $this->reset();
        $driver->failWith = 'ai.checksum_mismatch';

        $this->api('POST', '/system/ai/runtime', $this->operator, ['action' => 'install']);
        self::assertSame(202, $this->statusCode()); // the job failed, the request was accepted
        $runtime = $this->api('GET', '/system/ai/runtime', $this->operator);
        self::assertSame('error', $runtime['status']);
        self::assertSame('ai.checksum_mismatch', $runtime['error']);
    }

    public function testOllamaWithoutUrlResolvesToTheAddressOfPAi(): void
    {
        $this->enable(true);
        $this->reset();
        self::assertSame('', static::getContainer()->get(AiTargetGuard::class)->cellUrl());

        $this->api('POST', '/system/ai/runtime', $this->operator, ['action' => 'install']);
        self::assertSame('http://10.77.0.8:11434', static::getContainer()->get(AiTargetGuard::class)->cellUrl());
        // the cell address is allowed as a target without any operator list; other private addresses stay forbidden
        self::assertSame('10.77.0.8', static::getContainer()->get(AiTargetGuard::class)->check('http://10.77.0.8:11434')['host']);
        $this->expectException(\App\Ai\Net\UnsafeTarget::class);
        static::getContainer()->get(AiTargetGuard::class)->check('http://192.168.5.9:11434');
    }

    public function testLocalPullIsBlockedWhenRuntimeDisabled(): void
    {
        $this->enable(false);
        $this->reset();

        $ollama = $this->provider('ollama');
        $this->api('POST', "/system/ai/providers/{$ollama['id']}/pull", $this->operator, ['model' => 'llama3.2:1b']);
        $this->assertProblem(409, 'ai.runtime_disabled');
    }

    public function testLocalPullIsBlockedUntilTheRuntimeIsReady(): void
    {
        $this->enable(true);
        $this->reset();

        $ollama = $this->provider('ollama');
        $this->api('POST', "/system/ai/providers/{$ollama['id']}/pull", $this->operator, ['model' => 'llama3.2:1b']);
        $this->assertProblem(409, 'ai.runtime_not_ready');
    }

    public function testModelNamesAreCheckedStrictly(): void
    {
        $ollama = $this->provider('ollama');
        foreach (['LLAMA', 'a b', 'evil.example/x', 'x;id', '-rf', 'a/b/c'] as $bad) {
            $this->api('POST', "/system/ai/providers/{$ollama['id']}/pull", $this->operator, ['model' => $bad]);
            self::assertSame(422, $this->statusCode(), $bad);
        }
    }

    public function testNexusdDriverSpeaksTheAiOperations(): void
    {
        $driver = static::getContainer()->get(NexusdAiRuntimeDriver::class);
        $limits = ['memoryMB' => 2560, 'diskGB' => 12, 'cpus' => 2, 'keepAliveMinutes' => 5];

        self::assertSame('ready', $driver->set(true, $limits)['state']);
        self::assertSame('10.77.0.8', $driver->status()['address']);
        $driver->pull('llama3.2:1b');
        self::assertSame([['name' => 'llama3.2:1b', 'state' => 'ready', 'sizeBytes' => 1300000000, 'loaded' => false]], $driver->models());
        $driver->delete('llama3.2:1b');
        self::assertSame([], $driver->models());
        try {
            $driver->delete('llama3.2:1b');
            self::fail('an unknown model is an error');
        } catch (\App\Ai\Runtime\AiRuntimeException $e) {
            self::assertSame('ai.model_not_found', $e->errorCode);
        }
        $driver->set(false, $limits);
        try {
            $driver->models();
            self::fail('no runtime, no models');
        } catch (\App\Ai\Runtime\AiRuntimeException $e) {
            self::assertSame('ai.runtime_not_ready', $e->errorCode);
        }
        $calls = array_values(array_filter($this->nexusd->log, static fn (string $op) => str_starts_with($op, 'ai.')));
        self::assertSame(['ai.runtime.set', 'ai.runtime.status', 'ai.model.pull', 'ai.model.list', 'ai.model.delete', 'ai.model.list', 'ai.model.delete', 'ai.runtime.set', 'ai.model.list'], $calls);
    }
}
