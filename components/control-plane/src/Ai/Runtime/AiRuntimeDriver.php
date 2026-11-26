<?php

declare(strict_types=1);

namespace App\Ai\Runtime;

/**
 * The local AI runtime (Ollama in the platform cell `p-ai`, ADR-0026). The only implementation outside tests asks nexusd
 * (`ai.*` operations); the control plane never runs a privileged helper or sudo.
 *
 * Status arrays carry the fields of `ai.runtime.status`: state (absent|installing|ready|stopped|error), version, address, port,
 * error, limits, memoryUsedMB, diskUsedGB, loadedModels.
 */
interface AiRuntimeDriver
{
    /**
     * Creates, updates (limits) or removes the cell. Installing takes minutes: the answer may say `installing`.
     *
     * @param array{memoryMB: int, diskGB: int, cpus: int, keepAliveMinutes: int} $limits
     *
     * @return array<string, mixed>
     *
     * @throws AiRuntimeException
     */
    public function set(bool $enabled, array $limits): array;

    /**
     * @return array<string, mixed>
     *
     * @throws AiRuntimeException
     */
    public function status(): array;

    /**
     * Starts loading a model (in the background); watch `models()`.
     *
     * @throws AiRuntimeException
     */
    public function pull(string $name): void;

    /** @throws AiRuntimeException */
    public function delete(string $name): void;

    /**
     * @return list<array{name: string, state: string, sizeBytes?: int, loaded?: bool, error?: string}>
     *
     * @throws AiRuntimeException
     */
    public function models(): array;
}
