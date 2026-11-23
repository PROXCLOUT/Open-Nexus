<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Nexusd\NexusdClientInterface;
use App\Nexusd\NexusdException;

/**
 * In-memory nexusd (one node) implementing contracts/nexusd-ops.md, incl. the clarifications, and as strict as the real one:
 * unknown operations, unknown or missing fields and malformed values are `op.invalid` (table: NexusdOps), destructive operations
 * with a second signature need an `approval`, deleting only marks. Knobs for tests: `$failures`, `$deploy`, `$build`, `$consistency`, `$diff`.
 */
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
    /** @var list<array<string, mixed>|null> approval of every call, parallel to $log */
    public array $approvals = [];
    /** op => error to throw */
    public array $failures = [];
    /** id of the last restored snapshot */
    public ?string $restored = null;
    /** Result of the next `workload.deploy` calls, merged over the default (e.g. outcome rolled_back, verified false, restarts 3); queue, one per call */
    public array $deploy = [];
    /** Result of `build.run` (merged over the default) */
    public array $build = [];
    /** `consistency` of snapshots taken with `quiesce: true` (application, or crash = no hook available) */
    public string $consistency = 'application';
    /** What `snapshot.diff` reports (merged over the default); database rows are added per database service */
    public array $diff = ['changedFiles' => 12, 'newFiles' => 3, 'removedFiles' => 1];
    /** Compose violations `compose.check` finds: list of [rule, service, path] */
    public array $violations = [];
    private int $counter = 0;

    public function __construct(public readonly FakeFleet $fleet, public readonly string $address)
    {
    }

    public function call(string $op, array $args = [], ?string $requestId = null, ?array $approval = null): array
    {
        $this->log[] = $op;
        $this->requestIds[] = $requestId;
        $this->args[] = $args;
        $this->approvals[] = $approval;
        if (($why = NexusdOps::violation($op, $args)) !== null) {
            throw new NexusdException('op.invalid', 400, $why);
        }
        if (in_array($op, NexusdOps::APPROVAL, true) && $approval === null) {
            throw new NexusdException('approval.required', 403);
        }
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
            'cell.clone' => $this->cloneCell($args),
            'cell.update_limits' => $this->updateLimits($args),
            'cell.delete' => $this->markDeleted($args['name']),
            'cell.undelete' => $this->undelete($args['name']),
            'cell.purge' => $this->purge($args['name']),
            'cell.start', 'cell.stop' => $this->setCellState($args['name'], $op === 'cell.start' ? 'running' : 'stopped'),
            'cell.list' => ['cells' => array_values($this->cells)],
            'cell.egress.set' => $this->setEgress($args),
            'cell.export' => $this->export($args),
            'cell.import' => $this->import($args),
            'route.set' => $this->setRoute($args),
            'route.delete' => $this->deleteRoute($args['host']),
            'snapshot.create' => $this->createSnapshot($args),
            'snapshot.diff' => $this->snapshotDiff($args),
            'snapshot.restore' => $this->restore($args),
            'snapshot.delete' => $this->deleteSnapshot($args),
            'build.run' => $this->build + ['buildId' => $args['buildId'], 'outcome' => 'succeeded', 'imageDigest' => 'sha256:'.str_repeat('b', 64), 'sbomRef' => 'sbom-'.$args['buildId'], 'durationSeconds' => 3],
            'compose.check' => ['ok' => $this->violations === [], 'violations' => array_map(static fn (array $v) => ['rule' => $v[0], 'service' => $v[1], 'path' => $v[2]], $this->violations)],
            'workload.deploy' => $this->deploy($args),
            'workload.logs' => $this->workload($args) + ['lines' => [['time' => '2026-01-01T00:00:00Z', 'stream' => 'stdout', 'text' => 'hello']]],
            'workload.start', 'workload.stop', 'workload.restart' => $this->control($op, $args),
            'workload.status' => $this->status($args),
            'workload.delete' => $this->deleteWorkload($args),
            'database.create' => $this->createDatabase($args),
            'database.delete' => $this->deleteDatabase($args),
            'database.rotate_password' => $this->rotate($args),
            'metrics.sample' => ['time' => '2026-01-01T00:00:00Z', 'node' => ['cpuPercent' => 1.0, 'memoryUsedBytes' => 1, 'memoryTotalBytes' => 2, 'diskUsedBytes' => 1, 'diskTotalBytes' => 2, 'netInBytes' => 0, 'netOutBytes' => 0], 'cells' => []],
            'node.decommission' => [], // trust keys and WireGuard configuration go, the data stays until the hand-over
            'system.update.apply' => ['previous' => $this->version, 'staged' => $args['version'], 'rebootRequired' => true],
            default => [], // stub: operations nobody tests yet (hosting stack) answer an empty result
        };
    }

    /** Number of calls of an op */
    public function count(string $op): int
    {
        return count(array_keys($this->log, $op, true));
    }

    /** @return list<array<string, mixed>> the arguments of every call of an op */
    public function callsOf(string $op): array
    {
        return array_values(array_intersect_key($this->args, array_flip(array_keys($this->log, $op, true))));
    }

    private function createCell(array $args): array
    {
        isset($this->cells[$args['name']]) && throw new NexusdException('cell.exists', 409);

        return $this->cells[$args['name']] = $this->newCell($args['name'], $args['label'] ?? '', $args['isolation'], $args['limits']);
    }

    /** @param array<string, mixed> $limits */
    private function newCell(string $name, string $label, string $isolation, array $limits): array
    {
        return ['name' => $name, 'label' => $label, 'state' => 'running', 'isolation' => $isolation, 'limits' => $limits, 'egress' => ['mode' => 'default', 'allow' => []], 'purgeAfter' => null, 'createdAt' => '2026-01-01T00:00:00Z'];
    }

    /** The clone gets the services of the source, without their environment (secrets are never copied) */
    private function cloneCell(array $args): array
    {
        isset($this->cells[$args['name']]) && throw new NexusdException('cell.exists', 409);
        $source = $args['from']['cell'];
        $this->cell($source);
        in_array($args['from']['snapshotId'], array_column($this->snapshots[$source] ?? [], 'id'), true) || throw new NexusdException('snapshot.not_found', 404);
        $this->services[$args['name']] = [];
        foreach ($this->services[$source] ?? [] as $service => $state) { // the services come along, `copyData` is about the data
            $this->services[$args['name']][$service] = ['env' => []] + $state;
        }

        return $this->cells[$args['name']] = $this->newCell($args['name'], $args['label'] ?? '', $this->cells[$source]['isolation'], $args['limits'] ?? $this->cells[$source]['limits']);
    }

    private function updateLimits(array $args): array
    {
        $this->live($args['name']);

        return $this->cells[$args['name']] = ['limits' => $args['limits']] + $this->cells[$args['name']] + ['restarted' => false];
    }

    private function markDeleted(string $name): array
    {
        $this->cell($name);
        $this->cells[$name]['state'] === 'pending_deletion' && throw new NexusdException('cell.pending_deletion', 409);
        $purgeAfter = gmdate('Y-m-d\TH:i:s\Z', time() + 7 * 86400);
        $this->cells[$name]['state'] = 'pending_deletion';
        $this->cells[$name]['purgeAfter'] = $purgeAfter;

        return ['state' => 'pending_deletion', 'purgeAfter' => $purgeAfter];
    }

    private function undelete(string $name): array
    {
        $this->cell($name);
        $this->cells[$name]['state'] === 'pending_deletion' || throw new NexusdException('cell.not_pending_deletion', 409);
        $this->cells[$name]['purgeAfter'] = null;

        return $this->cells[$name] = ['state' => 'stopped'] + $this->cells[$name];
    }

    private function purge(string $name): array
    {
        $this->cell($name);
        $this->cells[$name]['state'] === 'pending_deletion' || throw new NexusdException('cell.not_pending_deletion', 409);
        strtotime((string) $this->cells[$name]['purgeAfter']) > time() && throw new NexusdException('cell.grace_period_active', 409);
        unset($this->cells[$name], $this->services[$name], $this->snapshots[$name]);
        foreach ($this->routes as $host => $route) {
            $route['cell'] === $name && $this->routes = array_diff_key($this->routes, [$host => 1]);
        }

        return [];
    }

    private function setCellState(string $name, string $state): array
    {
        $this->live($name);

        return $this->cells[$name] = ['state' => $state] + $this->cells[$name];
    }

    private function setEgress(array $args): array
    {
        $this->live($args['name']);
        foreach ($args['allow'] as $entry) {
            preg_match('/:25$/', (string) $entry) === 1 && throw new NexusdException('egress.port25_forbidden', 400);
        }
        $this->cells[$args['name']]['egress'] = ['mode' => $args['mode'], 'allow' => $args['allow']];

        return ['name' => $args['name'], 'mode' => $args['mode'], 'allow' => $args['allow'], 'appliedAt' => '2026-01-01T00:00:00Z'];
    }

    private function setRoute(array $args): array
    {
        $this->live($args['cell']);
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
        $snapshot = [
            'id' => 'snap-'.preg_replace('/[^A-Za-z0-9]+/', '-', $this->address).'-'.++$this->counter, 'cell' => $args['cell'], 'label' => $args['label'], 'createdAt' => '2026-01-01T00:00:00Z', 'sizeBytes' => 1024,
            'consistency' => $args['quiesce'] ? $this->consistency : 'crash',
        ];
        $this->snapshots[$args['cell']][] = $snapshot;

        return $snapshot;
    }

    private function snapshotDiff(array $args): array
    {
        $this->cell($args['cell']);
        $this->snapshot($args['cell'], $args['id']);
        $databases = [];
        foreach ($this->services[$args['cell']] ?? [] as $name => $service) {
            $service['kind'] === 'database' && $databases[] = ['service' => $name, 'newRows' => 40];
        }

        return $this->diff + ['since' => '2026-01-01T00:00:00Z', 'databases' => $databases];
    }

    private function restore(array $args): array
    {
        $this->live($args['cell']);
        $this->snapshot($args['cell'], $args['id']);
        $pre = $this->createSnapshot(['cell' => $args['cell'], 'label' => 'before restore', 'quiesce' => false]);
        $this->restored = $args['id'];

        return ['preRestoreSnapshotId' => $pre['id']];
    }

    private function deleteSnapshot(array $args): array
    {
        $this->cell($args['cell']);
        $this->snapshot($args['cell'], $args['id']);
        $this->snapshots[$args['cell']] = array_values(array_filter($this->snapshots[$args['cell']], static fn (array $s) => $s['id'] !== $args['id']));

        return [];
    }

    private function snapshot(string $cell, string $id): void
    {
        in_array($id, array_column($this->snapshots[$cell] ?? [], 'id'), true) || throw new NexusdException('snapshot.not_found', 404);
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

        return $this->cells[$args['name']] = $this->newCell($args['name'], $args['label'] ?? '', $args['isolation'], $args['limits']);
    }

    private function deploy(array $args): array
    {
        $this->live($args['cell']);
        ($this->services[$args['cell']][$args['service']]['kind'] ?? null) === 'database' && throw new NexusdException('args.invalid', 400);
        $this->violationsCheck($args);
        $result = (array_shift($this->deploy) ?? []) + ['outcome' => 'switched', 'verified' => true, 'observedFor' => $args['healthCheck']['observeSeconds'] ?? 60, 'restarts' => 0];
        $revision = 'rev'.++$this->counter;
        if ($result['outcome'] === 'switched') {
            $this->services[$args['cell']][$args['service']] = ['kind' => $args['kind'], 'state' => 'running', 'health' => 'healthy', 'revision' => $revision, 'restarts' => 0, 'env' => $args['env'], 'args' => $args];
        } elseif (!isset($this->services[$args['cell']][$args['service']])) { // first deployment failed: nothing runs
            $this->services[$args['cell']][$args['service']] = ['kind' => $args['kind'], 'state' => 'failed', 'health' => 'unhealthy', 'revision' => null, 'restarts' => $result['restarts'], 'env' => [], 'args' => $args];
        }

        return ['revision' => $revision, 'startedAt' => '2026-01-01T00:00:00Z', 'finishedAt' => '2026-01-01T00:00:01Z'] + $result;
    }

    /** nexusd checks the container rules itself, whatever the control plane did before (`compose.*`) */
    private function violationsCheck(array $args): void
    {
        if ($args['kind'] === 'app' && $this->violations !== []) {
            throw new NexusdException('policy.violation', 400);
        }
    }

    private function control(string $op, array $args): array
    {
        $this->workload($args);
        $state = ['workload.start' => 'running', 'workload.stop' => 'stopped', 'workload.restart' => 'running'][$op];
        $this->services[$args['cell']][$args['service']]['state'] = $state;
        if ($op === 'workload.restart' && array_key_exists('env', $args)) {
            $this->services[$args['cell']][$args['service']]['env'] = $args['env']; // replaces the whole environment, no new revision
        }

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
        $this->live($args['cell']);
        isset($this->services[$args['cell']][$args['service']]) && throw new NexusdException('database.exists', 409);
        $this->services[$args['cell']][$args['service']] = ['kind' => 'database', 'state' => 'running', 'health' => 'healthy', 'revision' => null, 'restarts' => 0, 'password' => 'pw-1', 'env' => []];

        return ['host' => $args['service'], 'port' => $args['engine'] === 'postgres' ? 5432 : 3306, 'database' => $args['database'], 'username' => $args['database'], 'password' => 'pw-1'];
    }

    private function deleteDatabase(array $args): array
    {
        $this->live($args['cell']);
        ($this->services[$args['cell']][$args['service']]['kind'] ?? null) === 'database' || throw new NexusdException('database.not_found', 404);
        unset($this->services[$args['cell']][$args['service']]);

        return [];
    }

    private function rotate(array $args): array
    {
        $this->live($args['cell']);
        ($this->services[$args['cell']][$args['service']]['kind'] ?? null) === 'database' || throw new NexusdException('database.not_found', 404);
        $password = 'pw-'.++$this->counter;
        $this->services[$args['cell']][$args['service']]['password'] = $password;

        return ['password' => $password, 'rotatedAt' => '2026-01-02T00:00:00Z'];
    }

    /** @return array{} */
    private function workload(array $args): array
    {
        $this->live($args['cell']);
        isset($this->services[$args['cell']][$args['service']]) || throw new NexusdException('service.not_found', 404);

        return [];
    }

    /** The cell exists and takes work (not marked for deletion) */
    private function live(string $name): void
    {
        $this->cell($name);
        $this->cells[$name]['state'] === 'pending_deletion' && throw new NexusdException('cell.pending_deletion', 409);
    }

    private function cell(string $name): void
    {
        isset($this->cells[$name]) || throw new NexusdException('cell.not_found', 404);
    }
}
