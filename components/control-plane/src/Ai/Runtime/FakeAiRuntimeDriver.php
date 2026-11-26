<?php

declare(strict_types=1);

namespace App\Ai\Runtime;

/** In-memory driver for tests: nothing is installed, no cell is touched, Ollama is never started. */
final class FakeAiRuntimeDriver implements AiRuntimeDriver
{
    public const ADDRESS = '10.77.0.8';

    private bool $installed = false;
    /** @var array<string, mixed> */
    public array $limits = [];
    /** @var array<string, string> name => state */
    public array $models = [];
    /** @var list<string> */
    public array $calls = [];
    public ?string $failWith = null;

    public function set(bool $enabled, array $limits): array
    {
        $this->calls[] = 'set:'.($enabled ? 'on' : 'off');
        $this->failWith === null || throw new AiRuntimeException($this->failWith);
        $this->installed = $enabled;
        $this->limits = $limits;
        $enabled || $this->models = [];

        return $this->status();
    }

    public function status(): array
    {
        return [
            'state' => $this->installed ? 'ready' : 'absent', 'version' => $this->installed ? '0.40.18' : '', 'address' => $this->installed ? self::ADDRESS : '',
            'port' => 11434, 'limits' => $this->limits, 'memoryUsedMB' => 0, 'diskUsedGB' => 0.0, 'loadedModels' => [],
        ];
    }

    public function pull(string $name): void
    {
        $this->calls[] = 'pull:'.$name;
        $this->installed || throw new AiRuntimeException('ai.runtime_not_ready');
        $this->models[$name] = 'ready';
    }

    public function delete(string $name): void
    {
        $this->calls[] = 'delete:'.$name;
        $this->installed || throw new AiRuntimeException('ai.runtime_not_ready');
        isset($this->models[$name]) || throw new AiRuntimeException('ai.model_not_found');
        unset($this->models[$name]);
    }

    public function models(): array
    {
        $this->installed || throw new AiRuntimeException('ai.runtime_not_ready');

        return array_values(array_map(static fn (string $n, string $s) => ['name' => $n, 'state' => $s], array_keys($this->models), $this->models));
    }

    /** Test helper: pretends the runtime is already up (existing KI tests). */
    public function markInstalled(): void
    {
        $this->installed = true;
    }
}
