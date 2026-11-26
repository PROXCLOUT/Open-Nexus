<?php

declare(strict_types=1);

namespace App\Ai\Runtime;

use App\Hosting\Platform;
use App\Nexusd\NexusdException;

/** The local AI runtime through nexusd (`ai.runtime.set|status`, `ai.model.pull|delete|list`) on the local node (Platform client pattern). */
final readonly class NexusdAiRuntimeDriver implements AiRuntimeDriver
{
    public function __construct(private Platform $platform)
    {
    }

    public function set(bool $enabled, array $limits): array
    {
        return $this->call('ai.runtime.set', ['enabled' => $enabled, 'limits' => $limits]);
    }

    public function status(): array
    {
        return $this->call('ai.runtime.status');
    }

    public function pull(string $name): void
    {
        $this->call('ai.model.pull', ['name' => $name]);
    }

    public function delete(string $name): void
    {
        $this->call('ai.model.delete', ['name' => $name]);
    }

    public function models(): array
    {
        return array_values((array) ($this->call('ai.model.list')['models'] ?? []));
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function call(string $op, array $args = []): array
    {
        try {
            return $this->platform->call(null, $op, $args);
        } catch (NexusdException $e) {
            throw new AiRuntimeException(str_starts_with($e->errorCode, 'ai.') ? $e->errorCode : 'ai.runtime_nexusd_failed', $e->getMessage());
        }
    }
}
