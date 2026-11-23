<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Nexusd\NexusdClientInterface;
use App\Nexusd\NexusdException;

/** In-memory nexusd (one node) implementing contracts/nexusd-ops.md closely enough for tests, incl. the clarifications. */
final class FakeNexusd implements NexusdClientInterface
{
    public string $version = '0.1.0';
    /** Ed25519 identity reported by node.info (pinned by the control plane) */
    public string $publicKey = '';
    public bool $joined = true;
    /** @var array<string, array<string, mixed>> */
    public array $cells = [];
    /** @var array<string, array<string, array<string, mixed>>> cell => service => state */
    public array $services = [];
    /** @var array<string, array<string, mixed>> host => route */
    public array $routes = [];
    /** @var array<string, list<array<string, mixed>>> */
    public array $snapshots = [];
    /** @var array<string, array<string, mixed>> exportId => export */
    public array $exports = [];
    /** @var list<string> */
    public array $log = [];
    /** @var list<string|null> request id of every call, parallel to $log */
    public array $requestIds = [];
    /** @var list<array<string, mixed>> arguments of every call, parallel to $log */
    public array $args = [];
    /** op => error to throw */
    public array $failures = [];
    /** id of the last restored snapshot */
    public ?string $restored = null;
    private int $counter = 0;

    public function __construct(public readonly FakeFleet $fleet, public readonly string $address)
    {
    }

    public function call(string $op, array $args = [], ?string $requestId = null): array
    {
        $this->log[] = $op;
        $this->requestIds[] = $requestId;
        $this->args[] = $args;
        if (isset($this->failures[$op])) {
            throw $this->failures[$op];
        }
        if (!$this->joined && $op !== 'node.info') {
            throw new NexusdException('node.not_joined', 409);
        }

        return match ($op) {
            'host.info' => ['hostname' => 'fake', 'version' => $this->version, 'channel' => 'stable', 'uptimeSeconds' => 1, 'cpuCount' => 2, 'memoryTotalMB' => 1024, 'memoryUsedMB' => 100, 'backend' => 'fake'],
            'node.info' => ['hostname' => 'fake', 'version' => $this->version, 'channel' => 'stable', 'backend' => 'fake', 'publicKey' => $this->publicKey, 'wireguardPublicKey' => '', 'mode' => 'standalone', 'joined' => $this->joined, 'cpuCount' => 2, 'memoryTotalMB' => 1024, 'uptimeSeconds' => 1],
            'host.health' => ['ok' => true, 'checks' => [['name' => 'fake', 'ok' => true, 'detail' => '']]],
            'cell.create' => $this->createCell($args),
            'cell.delete' => $this->deleteCell($args['name']),
            'cell.start', 'cell.stop' => $this->setCellState($args['name'], $op === 'cell.start' ? 'running' : 'stopped'),
            'cell.list' => ['cells' => array_values($this->cells)],
            'cell.export' => $this->export($args),
            'cell.import' => $this->import($args),
            'route.set' => $this->setRoute($args),
            'route.delete' => $this->deleteRoute($args['host']),
            'snapshot.create' => $this->createSnapshot($args),
            'snapshot.restore' => $this->restore($args),
            'snapshot.delete' => $this->deleteSnapshot($args),
            'workload.deploy' => $this->deploy($args),
            'workload.logs' => $this->workload($args) + ['lines' => [['time' => '2026-01-01T00:00:00Z', 'stream' => 'stdout', 'text' => 'hello']]],
            'workload.start', 'workload.stop', 'workload.restart' => $this->control($op, $args),
            'workload.status' => $this->status($args),
            'workload.delete' => $this->deleteWorkload($args),
            'database.create' => $this->createDatabase($args),
            'database.delete' => $this->deleteDatabase($args),
            'database.rotate_password' => $this->rotate($args),
            'system.update.apply' => ['previous' => $this->version, 'staged' => $args['version'], 'rebootRequired' => true],
            default => throw new NexusdException('op.invalid', 400),
        };
    }

    /** Number of calls of an op */
    public function count(string $op): int
    {
        return count(array_keys($this->log, $op, true));
    }

    private function createCell(array $args): array
    {
        isset($this->cells[$args['name']]) && throw new NexusdException('cell.exists', 409);

        return $this->cells[$args['name']] = ['name' => $args['name'], 'state' => 'running', 'isolation' => $args['isolation'], 'limits' => $args['limits'], 'createdAt' => '2026-01-01T00:00:00Z'];
    }

    private function deleteCell(string $name): array
    {
        $this->cell($name);
        unset($this->cells[$name], $this->services[$name]);
        foreach ($this->routes as $host => $route) {
            $route['cell'] === $name && $this->routes = array_diff_key($this->routes, [$host => 1]);
        }

        return [];
    }

    private function setCellState(string $name, string $state): array
    {
        $this->cell($name);

        return $this->cells[$name] = ['state' => $state] + $this->cells[$name];
    }

    private function setRoute(array $args): array
    {
        $this->cell($args['cell']);
        isset($this->services[$args['cell']][$args['service']]) || throw new NexusdException('service.not_found', 404); // deploy first, then route

        return $this->routes[$args['host']] = ['host' => $args['host'], 'cell' => $args['cell'], 'service' => $args['service'], 'port' => $args['port'], 'tls' => 'active'];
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
        $snapshot = ['id' => 'snap-'.$this->address.'-'.++$this->counter, 'cell' => $args['cell'], 'label' => $args['label'], 'createdAt' => '2026-01-01T00:00:00Z', 'sizeBytes' => 1024];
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

    private function deleteSnapshot(array $args): array
    {
        $this->cell($args['cell']);
        $before = count($this->snapshots[$args['cell']] ?? []);
        $this->snapshots[$args['cell']] = array_values(array_filter($this->snapshots[$args['cell']] ?? [], static fn (array $s) => $s['id'] !== $args['id']));
        count($this->snapshots[$args['cell']]) < $before || throw new NexusdException('snapshot.not_found', 404);

        return [];
    }

    private function export(array $args): array
    {
        $this->cell($args['name']);
        $id = 'exp-'.++$this->counter;
        $this->exports[$id] = ['cell' => $this->cells[$args['name']], 'services' => $this->services[$args['name']] ?? [], 'snapshotId' => $args['snapshotId']];

        return ['exportId' => $id, 'sizeBytes' => 2048, 'sha256' => str_repeat('a', 64), 'transferToken' => 'tt-'.$id, 'expiresAt' => '2026-01-01T01:00:00Z'];
    }

    /** Pulls from the exporting node (found by its address) like nexusd does over WireGuard */
    private function import(array $args): array
    {
        isset($this->cells[$args['name']]) && throw new NexusdException('cell.exists', 409);
        $source = $this->fleet->byAddress($args['from']['address']);
        $export = $source?->exports[$args['from']['exportId']] ?? throw new NexusdException('export.not_found', 404);
        $this->services[$args['name']] = $export['services'];

        return $this->cells[$args['name']] = ['name' => $args['name'], 'state' => 'running', 'isolation' => $args['isolation'], 'limits' => $args['limits'], 'createdAt' => '2026-01-01T00:00:00Z'];
    }

    private function deploy(array $args): array
    {
        $this->cell($args['cell']);
        ($this->services[$args['cell']][$args['service']]['kind'] ?? null) === 'database' && throw new NexusdException('args.invalid', 400);
        $this->services[$args['cell']][$args['service']] = ['kind' => $args['kind'], 'state' => 'running', 'health' => 'healthy', 'revision' => 'rev'.++$this->counter, 'restarts' => 0, 'args' => $args];

        return ['revision' => $this->services[$args['cell']][$args['service']]['revision'], 'startedAt' => '2026-01-01T00:00:00Z', 'finishedAt' => '2026-01-01T00:00:01Z'];
    }

    private function control(string $op, array $args): array
    {
        $this->workload($args);
        $state = ['workload.start' => 'running', 'workload.stop' => 'stopped', 'workload.restart' => 'running'][$op];
        $this->services[$args['cell']][$args['service']]['state'] = $state;

        return $this->status($args);
    }

    private function status(array $args): array
    {
        $service = $this->workload($args) + $this->services[$args['cell']][$args['service']];

        return ['service' => $args['service'], 'kind' => $service['kind'], 'state' => $service['state'], 'health' => $service['state'] === 'running' ? $service['health'] : 'unknown', 'revision' => $service['revision'] ?? null, 'startedAt' => null, 'restarts' => $service['restarts']];
    }

    private function deleteWorkload(array $args): array
    {
        $this->workload($args);
        ($this->services[$args['cell']][$args['service']]['kind'] ?? null) === 'database' && throw new NexusdException('args.invalid', 400);
        unset($this->services[$args['cell']][$args['service']]);

        return [];
    }

    private function createDatabase(array $args): array
    {
        $this->cell($args['cell']);
        isset($this->services[$args['cell']][$args['service']]) && throw new NexusdException('database.exists', 409);
        $this->services[$args['cell']][$args['service']] = ['kind' => 'database', 'state' => 'running', 'health' => 'healthy', 'revision' => null, 'restarts' => 0, 'password' => 'pw-1'];

        return ['host' => $args['service'], 'port' => $args['engine'] === 'postgres' ? 5432 : 3306, 'database' => $args['database'], 'username' => $args['database'], 'password' => 'pw-1'];
    }

    private function deleteDatabase(array $args): array
    {
        ($this->services[$args['cell']][$args['service']]['kind'] ?? null) === 'database' || throw new NexusdException('database.not_found', 404);
        unset($this->services[$args['cell']][$args['service']]);

        return [];
    }

    private function rotate(array $args): array
    {
        ($this->services[$args['cell']][$args['service']]['kind'] ?? null) === 'database' || throw new NexusdException('database.not_found', 404);
        $password = 'pw-'.++$this->counter;
        $this->services[$args['cell']][$args['service']]['password'] = $password;

        return ['password' => $password, 'rotatedAt' => '2026-01-02T00:00:00Z'];
    }

    /** @return array{} */
    private function workload(array $args): array
    {
        $this->cell($args['cell']);
        isset($this->services[$args['cell']][$args['service']]) || throw new NexusdException('service.not_found', 404);

        return [];
    }

    /** @return array{} */
    private function cell(string $name): array
    {
        isset($this->cells[$name]) || throw new NexusdException('cell.not_found', 404);

        return [];
    }
}
