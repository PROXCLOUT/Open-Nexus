<?php

declare(strict_types=1);

namespace App\Ai\Runtime;

use App\Api\ProblemException;
use App\Entity\AiProvider;
use App\System\Settings;
use App\System\Settings\SettingsEngine;

/**
 * Local KI runtime lifecycle (ADR-0009, ADR-0026: Ollama in the platform cell `p-ai`, run by nexusd). Ab Werk aus
 * (`settings.ai.enabled=false`, status `absent`). State key `ai.runtime` (status, error, address of p-ai); limits live in the `ai` settings section.
 */
final class AiRuntime
{
    public const STATE_KEY = 'ai.runtime';
    public const STATUSES = ['absent', 'installing', 'ready', 'stopped', 'error', 'stopping'];
    /** Port Ollama listens on in p-ai */
    public const PORT = 11434;
    private const INSTALL_WAIT_SECONDS = 5400;
    private const PULL_WAIT_SECONDS = 21600;

    public function __construct(
        private readonly Settings $store,
        private readonly SettingsEngine $settings,
        private readonly AiRuntimeDriver $driver,
        /** seconds between two status checks while nexusd works in the background (tests: 0) */
        private readonly int $pollSeconds = 5,
    ) {
    }

    public function enabled(): bool
    {
        if (!$this->settings->has('ai')) {
            return false;
        }

        return (bool) $this->settings->value('ai', 'enabled');
    }

    /**
     * The settings as nexusd takes them: cores whole, keep-alive in minutes.
     *
     * @return array{memoryMB: int, diskGB: int, cpus: int, keepAliveMinutes: int}
     */
    public function limits(): array
    {
        return [
            'memoryMB' => (int) $this->settings->value('ai', 'memoryMB'),
            'diskGB' => (int) $this->settings->value('ai', 'diskGB'),
            'cpus' => max(1, (int) ceil((float) $this->settings->value('ai', 'cpu'))),
            'keepAliveMinutes' => self::minutes((string) $this->settings->value('ai', 'keepAlive')),
        ];
    }

    /** `5m`, `90s`, `2h`, `0` to whole minutes (at most 24 hours). */
    public static function minutes(string $keepAlive): int
    {
        if (preg_match('/^(\d+)([smh]?)$/', $keepAlive, $m) !== 1) {
            return 5;
        }
        $n = (int) $m[1];
        $minutes = match ($m[2]) {
            's' => (int) ceil($n / 60),
            'h' => $n * 60,
            default => $n,
        };

        return min(1440, $minutes);
    }

    /**
     * Live state from nexusd (a failing nexusd leaves the stored state and `reachable: false`).
     *
     * @return array<string, mixed>
     */
    public function view(): array
    {
        $state = $this->state();
        $out = [
            'status' => $state['status'], 'enabled' => $this->enabled(), 'reachable' => false, 'error' => $state['error'], 'updatedAt' => $state['updatedAt'],
            'version' => null, 'address' => $state['address'], 'memoryUsedMB' => null, 'memoryLimitMB' => null, 'diskUsedGB' => null, 'diskLimitGB' => null, 'loadedModels' => [],
        ];
        if ($state['status'] === 'stopping') {
            return $out;
        }
        try {
            $live = $this->driver->status();
        } catch (AiRuntimeException) {
            return $out;
        }
        $liveState = in_array($live['state'] ?? '', self::STATUSES, true) ? (string) $live['state'] : 'error';
        if ($liveState === 'absent' && $state['status'] === 'error') {
            return $out; // an installation that failed before the cell existed keeps its error
        }
        $address = is_string($live['address'] ?? null) && $live['address'] !== '' ? $live['address'] : null;
        $error = is_string($live['error'] ?? null) && $live['error'] !== '' ? $live['error'] : null;
        if ($liveState !== $state['status'] || $address !== $state['address'] || $error !== $state['error']) {
            $this->setStatus($liveState, $error, $address);
            $state = $this->state();
        }
        $limits = (array) ($live['limits'] ?? []);

        return [
            'status' => $state['status'], 'enabled' => $out['enabled'], 'reachable' => $liveState === 'ready', 'error' => $state['error'], 'updatedAt' => $state['updatedAt'],
            'version' => is_string($live['version'] ?? null) && $live['version'] !== '' ? $live['version'] : null, 'address' => $state['address'],
            'memoryUsedMB' => $liveState === 'absent' ? null : (int) ($live['memoryUsedMB'] ?? 0), 'memoryLimitMB' => isset($limits['memoryMB']) && $liveState !== 'absent' ? (int) $limits['memoryMB'] : null,
            'diskUsedGB' => $liveState === 'absent' ? null : round((float) ($live['diskUsedGB'] ?? 0), 1), 'diskLimitGB' => isset($limits['diskGB']) && $liveState !== 'absent' ? (int) $limits['diskGB'] : null,
            'loadedModels' => array_values(array_map('strval', (array) ($live['loadedModels'] ?? []))),
        ];
    }

    /** Local Ollama (no baseUrl) needs an enabled, ready runtime. */
    public function assertLocalReady(?AiProvider $provider = null): void
    {
        if ($provider !== null && !self::isLocal($provider)) {
            return;
        }
        $this->enabled() || throw ProblemException::conflict('ai.runtime_disabled');
        $this->state()['status'] === 'ready' || throw ProblemException::conflict('ai.runtime_not_ready');
    }

    /** An Ollama provider without its own URL runs in p-ai */
    public static function isLocal(AiProvider $provider): bool
    {
        return $provider->getType() === 'ollama' && $provider->getBaseUrl() === null;
    }

    /** The address of p-ai, once nexusd reported it */
    public function address(): ?string
    {
        return $this->state()['address'];
    }

    public function setStatus(string $status, ?string $error = null, ?string $address = null): void
    {
        in_array($status, self::STATUSES, true) || throw new \InvalidArgumentException($status);
        $this->store->setJson(self::STATE_KEY, [
            'status' => $status,
            'error' => $error,
            'address' => $status === 'absent' ? null : ($address ?? $this->state()['address']),
            'updatedAt' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
    }

    /** Creates p-ai or applies new limits; nexusd installs in the background, this waits until it is ready or failed. */
    public function install(): void
    {
        $this->enabled() || throw new ProblemException(409, 'ai.runtime_disabled');
        $this->setStatus('installing');
        try {
            $live = $this->driver->set(true, $this->limits());
            for ($waited = 0; ($live['state'] ?? '') === 'installing' && $waited < self::INSTALL_WAIT_SECONDS; $waited += max(1, $this->pollSeconds)) {
                $this->sleep();
                $live = $this->driver->status();
            }
            ($live['state'] ?? '') === 'ready' || throw new AiRuntimeException(is_string($live['error'] ?? null) && $live['error'] !== '' ? $live['error'] : 'ai.provision_failed');
            $this->setStatus('ready', null, is_string($live['address'] ?? null) ? $live['address'] : null);
        } catch (AiRuntimeException $e) {
            $this->setStatus('error', $e->errorCode);
            throw $e;
        }
    }

    public function remove(): void
    {
        $this->setStatus('stopping');
        try {
            $this->driver->set(false, $this->limits());
            $this->setStatus('absent');
        } catch (AiRuntimeException $e) {
            $this->setStatus('error', $e->errorCode);
            throw $e;
        }
    }

    /**
     * Loads a model into p-ai: nexusd opens the registry only for the pull; this waits until the model is there.
     *
     * @throws AiRuntimeException
     */
    public function pullModel(string $name): void
    {
        $this->driver->pull($name);
        for ($waited = 0; $waited < self::PULL_WAIT_SECONDS; $waited += max(1, $this->pollSeconds)) {
            foreach ($this->driver->models() as $model) {
                if (($model['name'] ?? null) !== $name) {
                    continue;
                }
                if (($model['state'] ?? '') === 'ready') {
                    return;
                }
                if (($model['state'] ?? '') === 'failed') {
                    throw new AiRuntimeException('ai.model_pull_failed');
                }
            }
            $this->sleep();
        }
        throw new AiRuntimeException('ai.model_pull_failed', 'timeout');
    }

    /** @throws AiRuntimeException */
    public function deleteModel(string $name): void
    {
        try {
            $this->driver->delete($name);
        } catch (AiRuntimeException $e) {
            $e->errorCode === 'ai.model_not_found' || throw $e; // gone already: the job is idempotent
        }
    }

    private function sleep(): void
    {
        $this->pollSeconds > 0 && sleep($this->pollSeconds);
    }

    /** @return array{status: string, error: ?string, address: ?string, updatedAt: ?string} */
    private function state(): array
    {
        $raw = $this->store->getJson(self::STATE_KEY) ?? [];

        return [
            'status' => in_array($raw['status'] ?? '', self::STATUSES, true) ? $raw['status'] : 'absent',
            'error' => isset($raw['error']) && is_string($raw['error']) ? $raw['error'] : null,
            'address' => isset($raw['address']) && is_string($raw['address']) && filter_var($raw['address'], FILTER_VALIDATE_IP) !== false ? $raw['address'] : null,
            'updatedAt' => isset($raw['updatedAt']) && is_string($raw['updatedAt']) ? $raw['updatedAt'] : null,
        ];
    }
}
