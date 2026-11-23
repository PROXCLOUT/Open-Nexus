<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Nexusd\NexusdClientInterface;
use App\Nexusd\NexusdException;

/** In-memory nexusd implementing contracts/nexusd-ops.md closely enough for tests. */
final class FakeNexusd implements NexusdClientInterface
{
    public string $version = '0.1.0';
    /** @var array<string, array<string, mixed>> */
    public array $cells = [];
    /** @var array<string, array<string, mixed>> */
    public array $routes = [];
    /** @var array<string, list<array<string, mixed>>> */
    public array $snapshots = [];
    /** @var list<string> */
    public array $log = [];
    /** @var list<string|null> request id of every call, parallel to $log */
    public array $requestIds = [];
    /** op => error to throw */
    public array $failures = [];
    /** id of the last restored snapshot */
    public ?string $restored = null;
    private int $counter = 0;

    public function call(string $op, array $args = [], ?string $requestId = null): array
    {
        $this->log[] = $op;
        $this->requestIds[] = $requestId;
        if (isset($this->failures[$op])) {
            throw $this->failures[$op];
        }

        return match ($op) {
            'host.info' => ['hostname' => 'fake', 'version' => $this->version, 'channel' => 'stable', 'uptimeSeconds' => 1, 'cpuCount' => 2, 'memoryTotalMB' => 1024, 'memoryUsedMB' => 100, 'backend' => 'fake'],
            'host.health' => ['ok' => true, 'checks' => [['name' => 'fake', 'ok' => true, 'detail' => '']]],
            'cell.create' => $this->createCell($args),
            'cell.delete' => $this->deleteCell($args['name']),
            'cell.list' => ['cells' => array_values($this->cells)],
            'route.set' => $this->routes[$args['host']] = $this->cell($args['cell']) + ['host' => $args['host'], 'cell' => $args['cell'], 'port' => $args['port'], 'tls' => 'active'],
            'route.delete' => $this->deleteRoute($args['host']),
            'snapshot.create' => $this->createSnapshot($args),
            'snapshot.restore' => $this->restore($args),
            'workload.deploy' => $this->cell($args['cell']) + ['revision' => 'rev'.++$this->counter, 'startedAt' => '2026-01-01T00:00:00Z', 'finishedAt' => '2026-01-01T00:00:01Z'],
            'workload.logs' => $this->cell($args['cell']) + ['lines' => [['time' => '2026-01-01T00:00:00Z', 'stream' => 'stdout', 'text' => 'hello']]],
            'system.update.apply' => ['previous' => $this->version, 'staged' => $args['version'], 'rebootRequired' => true],
            default => throw new NexusdException('op.invalid', 400),
        };
    }

    private function createCell(array $args): array
    {
        isset($this->cells[$args['name']]) && throw new NexusdException('cell.exists', 409);

        return $this->cells[$args['name']] = ['name' => $args['name'], 'state' => 'running', 'isolation' => $args['isolation'], 'limits' => $args['limits'], 'createdAt' => '2026-01-01T00:00:00Z'];
    }

    private function deleteCell(string $name): array
    {
        $this->cell($name);
        unset($this->cells[$name]);

        return [];
    }

    private function deleteRoute(string $host): array
    {
        isset($this->routes[$host]) || throw new NexusdException('route.not_found', 404);
        unset($this->routes[$host]);

        return [];
    }

    private function createSnapshot(array $args): array
    {
        $this->cell($args['cell']);
        $snapshot = ['id' => 'snap-'.++$this->counter, 'cell' => $args['cell'], 'label' => $args['label'], 'createdAt' => '2026-01-01T00:00:00Z', 'sizeBytes' => 1024];
        $this->snapshots[$args['cell']][] = $snapshot;

        return $snapshot;
    }

    private function restore(array $args): array
    {
        $this->cell($args['cell']);
        in_array($args['id'], array_column($this->snapshots[$args['cell']] ?? [], 'id'), true) || throw new NexusdException('snapshot.not_found', 404);

        $this->restored = $args['id'];

        return [];
    }

    /** @return array{} */
    private function cell(string $name): array
    {
        isset($this->cells[$name]) || throw new NexusdException('cell.not_found', 404);

        return [];
    }
}
