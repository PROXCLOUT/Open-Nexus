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
    /** `apiLevel` and `uptimeSeconds` of node.info (MN-32: version skew, restart detection) */
    public int $apiLevel = 1;
    public int $uptime = 1;
    /** Installer host (Debian, install.sh): `system.update.apply` only starts a run (rebootRequired false) and `host.info` reports it in `update` (null = none) */
    public bool $installer = false;
    /** @var array<string, mixed>|null host.info `update` (installer mode) */
    public ?array $update = null;
    /** @var list<array{time: string, stream: string, text: string}>|null what `workload.logs` returns (default: one line) */
    public ?array $logLines = null;
    /** Ed25519 identity reported by node.info (pinned by the control plane) */
    public string $publicKey = '';
    public bool $joined = true;
    /** Worker state (ADR-0029): `joined` answers only node.info, node.baseline and node.activate until it is activated */
    public bool $active = true;
    /** Fingerprint of the key set reported by node.info (64 hex) */
    public string $fingerprint = '';
    /** @var array<string, array<string, mixed>> nodeId => entry, what `node.admitted.list` of the MAIN server's nexusd reports */
    public array $admitted = [];
    /** @var array<string, string> nodeId => address announced by `node.join.expect` */
    public array $expected = [];
    /** Number of `metrics.sample` calls: the cumulative counters (CPU seconds, network bytes) grow by 15 s and 3000 bytes per call */
    public int $samples = 0;
    /** @var array<string, array<string, mixed>> */
    public array $cells = [];
    /** @var array<string, array<string, array<string, mixed>>> cell => service => state */
    public array $services = [];
    /** @var array<string, array<string, mixed>> host => route */
    public array $routes = [];
    /** @var array<string, list<array<string, mixed>>> */
    public array $snapshots = [];
    /** @var array<string, array{ticket: string, sha256: string, export: array<string, mixed>|null}> importId => export staged by the relay (MN-30) */
    public array $staged = [];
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
    /** op => error thrown by the next call only (a transient failure the job retries) */
    public array $failuresOnce = [];
    /** id of the last restored snapshot */
    public ?string $restored = null;
    /** @var list<array<string, mixed>> the node's own audit chain (`events()`) */
    public array $eventLog = [];
    /** What `node.baseline` reports; `node.release` refuses while it fails */
    public bool $baselineOk = true;
    public bool $isolated = false;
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
    /** Test hook: returns the nexusd actor of the call in progress (`Actor::current()`); the real nexusd refuses image ops from anybody but system/automation */
    public static ?\Closure $actorProbe = null;
    /** @var list<string> the actor of every `image.resolve` / image `workload.deploy` */
    public array $imageActors = [];
    /** @var list<string>|null the node's own list of approved images, `registry/name@sha256:…` (BC-04); null = the test does not enforce it. Only the "operator on the host" writes it, there is no op for it. */
    public ?array $approved = null;
    /** `ok` | `missing` | `insecure`: what `image.approvals.list` reports about the file */
    public string $approvalsState = 'ok';
    /** @var list<string> the actor of every `terminal.open` with `asRoot` (the real nexusd takes it from `support` and `system` only, BC-15) */
    public array $rootActors = [];
    /** The hosting stack (platform cells, DNS, edge, mail, files, …) */
    public readonly FakeHosting $hosting;
    /** Operator stacks (ADR-0030): deploy keys, approvals, inspection, Compose services */
    public readonly FakeStacks $stacks;

    public function __construct(public readonly FakeFleet $fleet, public readonly string $address)
    {
        $this->hosting = new FakeHosting();
        $this->stacks = new FakeStacks();
    }

    /** @return array<string, mixed> */
    private function startUpdate(string $version): array
    {
        $this->installer && $this->update = ['state' => 'running', 'version' => $version, 'startedAt' => gmdate('Y-m-d\TH:i:s\Z')];

        return ['previous' => $this->version, 'staged' => $version, 'rebootRequired' => !$this->installer];
    }

    public function call(string $op, array $args = [], ?string $requestId = null, ?array $approval = null): array
    {
        $this->log[] = $op;
        $this->requestIds[] = $requestId;
        $this->args[] = $args;
        $this->approvals[] = $approval;
        if ($op === 'image.resolve' || ($op === 'workload.deploy' && ($args['runtime'] ?? '') === 'image')) {
            $actor = self::$actorProbe === null ? 'system:control-plane' : (self::$actorProbe)();
            $this->imageActors[] = $actor;
            preg_match('/^(system|automation):/', $actor) === 1 || throw new NexusdException('image.operator_only', 403);
        }
        if ($op === 'workload.deploy' && ($args['runtime'] ?? '') === 'image' && $this->approved !== null) { // nexusd's own list decides, whatever the control plane says (BC-04)
            $key = \App\Store\Image\ImageApprovals::key($args['image']['name'], $args['image']['digest']);
            $this->approvalsState === 'ok' && in_array($key, $this->approved, true) || throw new NexusdException('image.not_approved', 403);
        }
        if ($op === 'terminal.open' && ($args['asRoot'] ?? false) === true) {
            $actor = self::$actorProbe === null ? 'system:control-plane' : (self::$actorProbe)();
            $this->rootActors[] = $actor;
            preg_match('/^(support|system):/', $actor) === 1 || throw new NexusdException('op.invalid', 400, 'asRoot needs a support or system actor');
        }
        if (($why = NexusdOps::violation($op, $args)) !== null) {
            throw new NexusdException('op.invalid', 400, $why);
        }
        if (in_array($op, NexusdOps::APPROVAL, true) && $approval === null) {
            throw new NexusdException('approval.required', 403);
        }
        if (isset($this->failuresOnce[$op])) {
            $once = $this->failuresOnce[$op];
            unset($this->failuresOnce[$op]);
            throw $once;
        }
        if (isset($this->failures[$op])) {
            throw $this->failures[$op];
        }
        if (!$this->joined && $op !== 'node.info') {
            throw new NexusdException('node.not_active', 409);
        }
        if (!$this->active && !in_array($op, ['node.info', 'node.baseline', 'node.activate'], true)) { // a worker in the state `joined` (ADR-0029)
            throw new NexusdException('node.not_active', 409);
        }

        if ($op === 'database.create' && $requestId !== null && isset($this->replays[$requestId])) {
            return $this->replays[$requestId]; // nexusd answers a retried requestId from its replay cache (10 min): the password is given out once
        }
        $result = match ($op) {
            'host.info' => ['hostname' => 'fake', 'version' => $this->version, 'channel' => 'stable', 'uptimeSeconds' => 1, 'cpuCount' => 16, 'memoryTotalMB' => 65536, 'memoryUsedMB' => 100, 'backend' => 'fake'] + ($this->installer ? ['update' => $this->update] : []),
            'node.info' => ['nodeId' => 'node_'.substr(hash('sha256', $this->address), 0, 16), 'hostname' => 'fake', 'version' => $this->version, 'channel' => 'stable', 'backend' => 'fake', 'publicKey' => $this->publicKey, 'keys' => [$this->publicKey], 'fingerprint' => $this->fingerprint !== '' ? $this->fingerprint : str_repeat('0', 64), 'apiLevel' => $this->apiLevel, 'mode' => 'standalone', 'joined' => $this->joined, 'active' => $this->joined && $this->active, 'cpuCount' => 16, 'memoryTotalMB' => 65536, 'uptimeSeconds' => $this->uptime],
            'host.health' => ['ok' => true, 'checks' => [['name' => 'fake', 'ok' => true, 'detail' => '']]],
            'cell.create' => $this->createCell($args),
            'cell.clone' => $this->cloneCell($args),
            'cell.update_limits' => $this->updateLimits($args),
            'cell.delete' => $this->markDeleted($args['name']),
            'cell.undelete' => $this->undelete($args['name']),
            'cell.purge' => $this->purge($args['name']),
            'cell.purge_now' => $this->purge($args['name'], true),
            'cell.start', 'cell.stop' => $this->setCellState($args['name'], $op === 'cell.start' ? 'running' : 'stopped'),
            'cell.list' => ['cells' => array_values($this->cells)],
            'cell.egress.set' => $this->setEgress($args),
            'cell.export' => $this->export($args),
            'cell.import' => $this->import($args),
            'cell.import.prepare' => $this->prepareImport($args),
            'route.set' => $this->setRoute($args),
            'route.delete' => $this->deleteRoute($args['host']),
            'route.list' => ['routes' => array_values($this->routes)],
            'snapshot.create' => $this->createSnapshot($args),
            'snapshot.diff' => $this->snapshotDiff($args),
            'snapshot.restore' => $this->restore($args),
            'snapshot.delete' => $this->deleteSnapshot($args),
            'build.run' => $this->build + ['buildId' => $args['buildId'], 'outcome' => 'succeeded', 'imageDigest' => 'sha256:'.str_repeat('b', 64), 'sbomRef' => 'sbom-'.$args['buildId'], 'durationSeconds' => 3],
            'compose.check' => ['ok' => $this->violations === [], 'violations' => array_map(static fn (array $v) => ['rule' => $v[0], 'service' => $v[1], 'path' => $v[2]], $this->violations)],
            'workload.deploy' => $this->deploy($args),
            'workload.upload.prepare' => ['ticket' => 'up-'.++$this->counter, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 60)],
            'workload.upload.inspect' => $this->inspectUpload($args),
            'git.key.create', 'git.key.rotate', 'git.key.delete', 'git.check' => $this->git($op, $args),
            'stack.key.create', 'stack.key.rotate', 'stack.key.delete', 'stack.approvals.list', 'stack.inspect' => $this->stackOp($op, $args),
            'image.resolve' => $this->resolveImage($args),
            'image.approvals.list' => ['path' => '/etc/opennexus/approved-images', 'state' => $this->approvalsState, 'entries' => $this->approvalsState === 'ok' ? array_map(static fn (string $k) => ['image' => $k], $this->approved ?? []) : []],
            'workload.logs' => $this->workload($args) + ['lines' => $this->logLines ?? [['time' => '2026-01-01T00:00:00Z', 'stream' => 'stdout', 'text' => 'hello']]],
            'workload.start', 'workload.stop', 'workload.restart' => $this->control($op, $args),
            'workload.status' => $this->status($args),
            'workload.delete' => $this->deleteWorkload($args),
            'database.create' => $this->createDatabase($args),
            'database.delete' => $this->deleteDatabase($args),
            'database.rotate_password' => $this->rotate($args),
            'metrics.sample' => $this->sampleMetrics($args),
            'node.decommission' => [], // trust keys, relay key and join state go, the data stays until the hand-over
            'system.update.apply' => $this->startUpdate($args['version']),
                        'cell.quarantine' => $this->quarantine($args),
            'cell.release' => $this->releaseCell($args),
            'cell.compare' => ['added' => 1, 'removed' => 0, 'modified' => 2, 'truncated' => false, 'paths' => [['path' => '/app/index.php', 'change' => 'modified']]],
            'node.isolate' => $this->isolateNode($args),
            'node.release' => $this->releaseNode(),
            'node.baseline' => $this->baseline(),
            'node.activate' => $this->activate(),
            'node.join.expect' => $this->expect($args),
            'node.admit' => $this->admit($args),
            'node.revoke' => $this->revoke($args),
            'node.admitted.list' => ['nodes' => array_values($this->admitted)],
            'backup.target.test', 'backup.restic.init', 'backup.restic.backup', 'backup.restic.status', 'backup.restic.check', 'backup.restic.restore', 'backup.restic.snapshots', 'backup.restic.ls', 'backup.restic.verify', 'backup.restic.forget' => $this->restic($op, $args),
            default => $this->hosting->handle($op, $args), // the hosting stack (FakeHosting); operations nobody tests yet answer an empty result
        };
        $op === 'database.create' && $requestId !== null && $this->replays[$requestId] = $result;
        $this->emit($op, $args, $requestId, $approval);

        return $result;
    }

    /** @var array<string, array<string, mixed>> requestId => result of `database.create` (replay cache of nexusd) */
    private array $replays = [];

    /** Makes `events()` fail (an unreachable node, or `events.after_invalid` after the node's log was cut) */
    public ?\Throwable $eventsFailure = null;

    /** The node's own event stream (`GET /v1/events`): every successful call is one chained event, in the format of nexusd's log */
    public function events(int $after, int $limit = 500): array
    {
        $this->eventsFailure === null || throw $this->eventsFailure;
        $events = array_values(array_filter($this->eventLog, static fn (array $e) => $e['seq'] > $after));

        return ['events' => array_slice($events, 0, $limit), 'lastSeq' => count($this->eventLog), 'headHash' => $this->eventLog === [] ? '' : $this->eventLog[count($this->eventLog) - 1]['hash']];
    }

    /** @param array<string, mixed> $args */
    private function emit(string $op, array $args, ?string $requestId, ?array $approval): void
    {
        $prev = $this->eventLog === [] ? 'sha256:'.str_repeat('0', 64) : $this->eventLog[count($this->eventLog) - 1]['hash'];
        $event = [
            'schema_version' => 1, 'event_id' => 'nev_'.count($this->eventLog), 'seq' => count($this->eventLog) + 1, 'prev_hash' => $prev, 'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            'layer' => 'server', 'severity' => 'info', 'category' => 'system', 'action' => 'nexusd.'.$op, 'result' => 'success', 'actor' => ['type' => 'system', 'id' => 'control-plane'],
            'node_id' => 'fake', 'request_id' => $requestId ?? '', 'metadata' => (object) array_filter(['cell' => $args['name'] ?? $args['cell'] ?? null, 'approver' => $approval['credentialId'] ?? null]),
        ];
        $event['hash'] = \App\Audit\Canonical::hash($prev, \App\Audit\Canonical::json($event));
        $this->eventLog[] = $event;
    }

    /** @param array<string, mixed> $args */
    private function quarantine(array $args): array
    {
        $this->live($args['name']);
        $this->cells[$args['name']]['state'] = 'quarantined';
        $snapshot = 'ev-'.(++$this->counter);
        $this->snapshots[$args['name']][] = ['id' => $snapshot, 'label' => 'evidence', 'createdAt' => '2026-01-01T00:00:00Z'];

        return ['snapshotId' => $snapshot, 'memoryDumpRef' => $args['evidence']['memory'] ? 'mem-'.$this->counter : null, 'quarantinedAt' => gmdate('Y-m-d\TH:i:s\Z')];
    }

    /** @param array<string, mixed> $args */
    private function releaseCell(array $args): array
    {
        isset($this->cells[$args['name']]) || throw new NexusdException('cell.not_found', 404);
        if (isset($args['replacement'])) {
            isset($this->cells[$args['replacement']]) || throw new NexusdException('cell.not_found', 404);
            $this->cells[$args['replacement']]['state'] = 'running';

            return ['cell' => $this->cells[$args['replacement']], 'retired' => $args['name']];
        }
        $this->cells[$args['name']]['state'] = 'running';

        return ['cell' => $this->cells[$args['name']], 'retired' => null];
    }

    /** @param array<string, mixed> $args */
    private function isolateNode(array $args): array
    {
        $this->isolated = true;
        $cells = [];
        foreach ($this->cells as $name => $cell) {
            $this->cells[$name]['state'] = 'quarantined';
            $cells[] = ['name' => $name, 'snapshotId' => 'ev-'.(++$this->counter), 'memoryDumpRef' => $args['evidence']['memory'] ? 'mem-'.$this->counter : null];
        }

        return ['cells' => $cells, 'isolatedAt' => gmdate('Y-m-d\TH:i:s\Z')];
    }

    private function releaseNode(): array
    {
        $this->baselineOk || throw new NexusdException('node.baseline_failed', 409);
        $this->isolated = false;

        return ['releasedAt' => gmdate('Y-m-d\TH:i:s\Z')];
    }

    /** @return array<string, mixed> */
    private function activate(): array
    {
        $this->baselineOk || throw new NexusdException('node.baseline_failed', 409);
        $this->active = true;

        return ['activatedAt' => gmdate('Y-m-d\TH:i:s\Z'), 'baseline' => $this->baseline()];
    }

    /** @return array<string, mixed> */
    private function expect(array $args): array
    {
        $this->expected[$args['nodeId']] = $args['address'];

        return ['nodeId' => $args['nodeId'], 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + $args['ttlSeconds'])];
    }

    /** @return array<string, mixed> */
    private function admit(array $args): array
    {
        $this->admitted[$args['nodeId']] = ['nodeId' => $args['nodeId'], 'address' => $args['address'], 'fingerprint' => $args['fingerprint'], 'admittedAt' => gmdate('Y-m-d\TH:i:s\Z')];
        unset($this->expected[$args['nodeId']]);

        return ['nodeId' => $args['nodeId'], 'fingerprint' => $args['fingerprint'], 'admittedAt' => $this->admitted[$args['nodeId']]['admittedAt']];
    }

    /** @return array<string, mixed> */
    private function revoke(array $args): array
    {
        isset($this->admitted[$args['nodeId']]) || isset($this->expected[$args['nodeId']]) || throw new NexusdException('node.not_admitted', 409);
        unset($this->admitted[$args['nodeId']], $this->expected[$args['nodeId']]);

        return ['nodeId' => $args['nodeId'], 'revokedAt' => gmdate('Y-m-d\TH:i:s\Z')];
    }

    private function baseline(): array
    {
        $checks = [];
        foreach (['ports.expected', 'image.verified', 'ssh.absent', 'egress.default_deny', 'management.isolated', 'time.synced', 'keys.pinned', 'host.no_hosting_software', 'ports.platform_only'] as $id) {
            $checks[] = ['id' => $id, 'ok' => $this->baselineOk || $id !== 'ports.expected', 'detail' => ''];
        }

        return ['ok' => $this->baselineOk, 'checkedAt' => gmdate('Y-m-d\TH:i:s\Z'), 'checks' => $checks];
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

        $this->hosting->wordpress->cloneCell($source, $args['name']);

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

    private function purge(string $name, bool $waiveGrace = false): array
    {
        $this->cell($name);
        $this->cells[$name]['state'] === 'pending_deletion' || throw new NexusdException('cell.not_pending_deletion', 409);
        !$waiveGrace && strtotime((string) $this->cells[$name]['purgeAfter']) > time() && throw new NexusdException('cell.grace_period_active', 409);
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
        isset($args['page']) || isset($this->services[$args['cell']][$args['service']]) || throw new NexusdException('service.not_found', 404); // deploy first, then route

        return $this->routes[$args['host']] = ['host' => $args['host'], 'cell' => $args['cell'], 'service' => $args['service'], 'port' => $args['port'], 'tls' => 'active'] + (isset($args['page']) ? ['page' => $args['page']] : []) + (isset($args['redirect']) ? ['redirect' => $args['redirect']] : []);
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

    private function prepareImport(array $args): array
    {
        $id = 'imp-'.str_pad(dechex(++$this->counter), 24, '0', STR_PAD_LEFT);
        $this->staged[$id] = ['ticket' => 'tkt-'.$id, 'sha256' => $args['sha256'], 'export' => null];

        return ['importId' => $id, 'ticket' => 'tkt-'.$id, 'expiresAt' => '2026-01-01T01:00:00Z'];
    }

    /** PUT /v1/imports/{ticket}, played by FakeRelayGateway::transfer: the ticket is single-use */
    public function receive(string $ticket, array $export, string $sha256): void
    {
        foreach ($this->staged as $id => $s) {
            if ($s['ticket'] === $ticket && $s['export'] === null) {
                $s['sha256'] === $sha256 || throw new NexusdException('transfer.integrity', 400);
                $this->staged[$id]['export'] = $export;
                $this->staged[$id]['ticket'] = '';

                return;
            }
        }
        throw new NexusdException('auth.invalid_transfer_token', 401);
    }

    /** Pulls from the exporting node (found by its address), or takes what the relay staged (`from.importId`, a move between nodes) */
    private function import(array $args): array
    {
        isset($this->cells[$args['name']]) && throw new NexusdException('cell.exists', 409);
        if (isset($args['from']['importId'])) {
            $export = $this->staged[$args['from']['importId']]['export'] ?? throw new NexusdException('export.not_found', 404);
            unset($this->staged[$args['from']['importId']]);
        } else {
            $source = $this->fleet->byAddress($args['from']['address']);
            $export = $source?->exports[$args['from']['exportId']] ?? throw new NexusdException('export.not_found', 404);
        }
        $this->services[$args['name']] = $export['services'];

        return $this->cells[$args['name']] = $this->newCell($args['name'], $args['label'] ?? '', $args['isolation'], $args['limits']);
    }

    /** @var array<string, array{publicKey: string, fingerprint: string}> "<cell>/<service>" => deploy key of a private repository (ADR-0031) */
    public array $gitKeys = [];

    /** @var list<string> repositories (substrings of the URL) whose key is not added in GitHub: git.auth_failed */
    public array $gitDenied = [];

    /**
     * `git.key.*` and `git.check` as nexusd answers them: one key per service, only the public half in the answer; a repository on
     * `$gitDenied` refuses the key.
     *
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function git(string $op, array $args): array
    {
        $this->live($args['cell']);
        $id = $args['cell'].'/'.$args['service'];
        $make = function () use ($id): array {
            $n = ++$this->counter;

            return $this->gitKeys[$id] = ['publicKey' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAI'.str_pad((string) $n, 20, 'x').' opennexus-'.$id, 'fingerprint' => 'SHA256:'.substr(hash('sha256', 'key'.$n.$id), 0, 43)];
        };
        switch ($op) {
            case 'git.key.create':
                $created = !isset($this->gitKeys[$id]);

                return ($this->gitKeys[$id] ?? $make()) + ['created' => $created];
            case 'git.key.rotate':
                isset($this->gitKeys[$id]) || throw new NexusdException('git.key_missing', 409);

                return $make() + ['created' => true];
            case 'git.key.delete':
                unset($this->gitKeys[$id]);

                return [];
            default:
                isset($this->gitKeys[$id]) || throw new NexusdException('git.key_missing', 409);
                foreach ($this->gitDenied as $needle) {
                    str_contains($args['git'], $needle) && throw new NexusdException('git.auth_failed', 422);
                }

                return ['commit' => str_repeat('a', 40)];
        }
    }

    /** What `workload.upload.inspect` answers (merged over a game bundle in one folder); set `uploadError` to make it fail like nexusd (`files.archive_unsafe`, `upload.not_found`) */
    public array $uploadInspect = [];
    public ?NexusdException $uploadError = null;

    /** @return array<string, mixed> */
    private function inspectUpload(array $args): array
    {
        $this->live($args['cell']);
        $this->uploadError === null || throw $this->uploadError;

        return $this->uploadInspect + ['format' => 'zip', 'entries' => 4, 'unpackedBytes' => 90040, 'archiveBytes' => 30000, 'stripPrefix' => 'game', 'start' => ['node', 'apps/server/dist/server.mjs'], 'startSource' => 'wellKnown',
            'candidates' => ['apps/server/dist/server.mjs'], 'nodeHint' => '22', 'hasPackageJson' => true, 'hasDependencies' => false];
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function stackOp(string $op, array $args): array
    {
        $op === 'stack.inspect' && $this->live($args['cell']);

        return $this->stacks->handle($op, $args);
    }

    private function deploy(array $args): array
    {
        $this->live($args['cell']);
        if (($args['source']['private'] ?? false) === true) { // the key must be there, and GitHub must accept it
            isset($this->gitKeys[$args['cell'].'/'.$args['service']]) || throw new NexusdException('git.key_missing', 409);
            foreach ($this->gitDenied as $needle) {
                str_contains($args['source']['git'], $needle) && throw new NexusdException('git.auth_failed', 422);
            }
        }
        ($this->services[$args['cell']][$args['service']]['kind'] ?? null) === 'database' && throw new NexusdException('args.invalid', 400);
        $this->violationsCheck($args);
        $stackServices = isset($args['stack']) ? $this->stacks->deploy($args) : null;
        $result = (array_shift($this->deploy) ?? []) + ['outcome' => 'switched', 'verified' => true, 'observedFor' => $args['healthCheck']['observeSeconds'] ?? 60, 'restarts' => 0];
        $revision = 'rev'.++$this->counter;
        ($args['catalog']['id'] ?? null) === 'wordpress' && $this->hosting->wordpress->catalogService($args['cell'], $args['service']);
        if ($stackServices !== null) {
            $result += ['services' => $stackServices];
            $result['outcome'] === 'switched' && $this->stacks->registerInstances($args['cell'].'/'.$args['service'], array_column($stackServices, 'name'));
        }
        if ($result['outcome'] === 'switched') {
            $this->services[$args['cell']][$args['service']] = ['kind' => $args['kind'], 'state' => 'running', 'health' => 'healthy', 'revision' => $revision, 'restarts' => 0, 'env' => $args['env'], 'args' => $args];
        } elseif (!isset($this->services[$args['cell']][$args['service']])) { // first deployment failed: nothing runs
            $this->services[$args['cell']][$args['service']] = ['kind' => $args['kind'], 'state' => 'failed', 'health' => 'unhealthy', 'revision' => null, 'restarts' => $result['restarts'], 'env' => [], 'args' => $args];
        }

        return ['revision' => $revision, 'startedAt' => '2026-01-01T00:00:00Z', 'finishedAt' => '2026-01-01T00:00:01Z'] + $result;
    }

    /** Metadata merged over what `image.resolve` answers (a hostile image: control characters, huge lists, `trust`) */
    public array $imageInfo = [];

    /** `image.resolve` as nexusd answers it (ADR-0028): the registry allowlist of nexusd (the defaults), a tag becomes a digest, metadata only. */
    private function resolveImage(array $args): array
    {
        $first = explode('/', $args['name'])[0];
        $host = str_contains($args['name'], '/') && (str_contains($first, '.') || str_contains($first, ':')) ? $first : 'docker.io';
        in_array($host, ['docker.io', 'ghcr.io', 'registry.gitlab.com', 'quay.io'], true) || throw new NexusdException('image.registry_forbidden', 400);

        return $this->imageInfo + [
            'name' => $args['name'], 'digest' => $args['digest'] ?? 'sha256:'.hash('sha256', $args['name'].':'.$args['tag']), 'registry' => $host, 'os' => 'linux', 'arch' => 'amd64',
            'entrypoint' => ['/entrypoint.sh'], 'cmd' => ['example-app'], 'user' => 'root', 'exposedPorts' => ['8443/tcp', '25565/tcp'], 'volumes' => ['/app/servers'],
            'sizeBytes' => 600000000, 'layerCount' => 12, 'trust' => 'community',
        ];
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
        if (isset($this->stacks->instances[$args['cell'].'/'.$args['service']])) {
            $this->stacks->control($op, $args['cell'].'/'.$args['service'], $args['composeService'] ?? null);
        }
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
        $compose = $this->stacks->serviceStates($args['cell'].'/'.$args['service']);
        if ($compose !== [] && !isset($args['composeService'])) {
            $service['services'] = $compose;
        }

        return ['service' => $args['service'], 'kind' => $service['kind'], 'state' => $service['state'], 'health' => $service['state'] === 'running' ? $service['health'] : 'unknown', 'revision' => $service['revision'] ?? null, 'startedAt' => null, 'restarts' => $service['restarts']] + (isset($service['services']) ? ['services' => $service['services']] : []);
    }

    private function deleteWorkload(array $args): array
    {
        $this->workload($args);
        ($this->services[$args['cell']][$args['service']]['kind'] ?? null) === 'database' && throw new NexusdException('args.invalid', 400);
        unset($this->stacks->instances[$args['cell'].'/'.$args['service']]);
        unset($this->services[$args['cell']][$args['service']], $this->gitKeys[$args['cell'].'/'.$args['service']]);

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
        isset($args['composeService']) && isset($this->stacks->instances[$args['cell'].'/'.$args['service']]) && !isset($this->stacks->instances[$args['cell'].'/'.$args['service']][$args['composeService']]) && throw new NexusdException('service.not_found', 404);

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

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function sampleMetrics(array $args): array
    {
        $n = ++$this->samples;
        $cells = [];
        foreach ($this->cells as $name => $cell) {
            if (isset($args['cells']) && !in_array($name, $args['cells'], true)) {
                continue;
            }
            $services = [];
            foreach ($this->services[$name] ?? [] as $service => $_) {
                $services[] = ['service' => $service, 'cpuSeconds' => 5.0 * $n, 'memoryUsedBytes' => 50 * 1048576, 'restarts' => 0];
            }
            $cells[] = ['cell' => $name, 'cpuSeconds' => 15.0 * $n, 'memoryUsedBytes' => 200 * 1048576, 'memoryLimitBytes' => null, 'diskUsedBytes' => 1073741824, 'diskLimitBytes' => null, 'netInBytes' => 3000 * $n, 'netOutBytes' => 6000 * $n, 'services' => $services];
        }

        return [
            'time' => gmdate('Y-m-d\TH:i:s\Z'),
            'node' => ['cpuPercent' => 12.5, 'memoryUsedBytes' => 8 * 1073741824, 'memoryTotalBytes' => 64 * 1073741824, 'diskUsedBytes' => 50 * 1073741824, 'diskTotalBytes' => 500 * 1073741824, 'netInBytes' => 3000 * $n, 'netOutBytes' => 6000 * $n, 'load1' => 0.5, 'load5' => 0.4, 'load15' => 0.3],
            'cells' => $cells,
        ];
    }

    /** What `backup.target.test` reports (merged over the default: an S3-like target that refuses deleting) */
    public array $targetTest = [];
    /** @var array<string, array<string, mixed>> resticSnapshotId => snapshot (cell, bytes, files) */
    public array $resticSnapshots = [];
    /** What `backup.restic.verify` reports (merged over the default) */
    public array $verify = [];

    /** @param array<string, mixed> $args @return array<string, mixed> restic and target operations of the backup targets (simulated: sizes derive from a counter) */
    private function restic(string $op, array $args): array
    {
        $type = $args['target']['type'] ?? '';
        if ($op === 'backup.target.test') {
            $ftp = $type === 'ftp';

            return $this->targetTest + ['reachable' => true, 'write' => true, 'read' => true, 'deleteDenied' => $ftp ? false : true, 'appendOnlyEnforceable' => !$ftp, 'objectLock' => 'none', 'latencyMs' => 12.5, 'throughputMbPerSecond' => ['up' => 80.0, 'down' => 120.0]];
        }

        return match ($op) {
            'backup.restic.init' => ['repositoryId' => 'repo-'.substr(hash('sha256', json_encode($args['target'])), 0, 12), 'version' => 2, 'created' => true],
            'backup.restic.backup' => $this->resticBackup($args),
            'backup.restic.status' => ['snapshotCount' => count($this->resticSnapshots), 'rawBytes' => 3 * 1048576 * max(1, count($this->resticSnapshots)), 'storedBytes' => 1048576 * max(1, count($this->resticSnapshots)), 'lastBackupAt' => gmdate('Y-m-d\TH:i:s\Z'), 'locks' => 0],
            'backup.restic.check' => ['ok' => true, 'errors' => 0, 'packsChecked' => 12, 'durationSeconds' => 2.5],
            'backup.restic.restore' => ['filesRestored' => 42, 'bytes' => 1048576, 'preRestoreSnapshotId' => in_array($args['to']['mode'], ['in_place', 'files', 'databases'], true) ? 'snap-pre-'.(++$this->counter) : null],
            'backup.restic.snapshots' => ['snapshots' => array_values(array_map(static fn (string $id, array $s) => ['resticSnapshotId' => $id, 'time' => gmdate('Y-m-d\TH:i:s\Z'), 'cell' => $s['cell'], 'tags' => [], 'bytes' => $s['bytes'], 'files' => $s['files']], array_keys($this->resticSnapshots), $this->resticSnapshots))],
            'backup.restic.ls' => ['entries' => $args['path'] === '/' ? [['name' => 'app', 'type' => 'dir', 'sizeBytes' => null, 'modifiedAt' => null], ['name' => 'index.html', 'type' => 'file', 'sizeBytes' => 1024, 'modifiedAt' => '2026-01-01T00:00:00Z']] : [['name' => 'main.php', 'type' => 'file', 'sizeBytes' => 2048, 'modifiedAt' => '2026-01-02T00:00:00Z']], 'truncated' => false],
            'backup.restic.verify' => $this->verify + ['ok' => true, 'checks' => [['id' => 'restore', 'ok' => true], ['id' => 'files', 'ok' => true]], 'durationSeconds' => 4.0],
            default => ['removedSnapshots' => 0, 'keptSnapshots' => count($this->resticSnapshots), 'reclaimedBytes' => 0],
        };
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function resticBackup(array $args): array
    {
        $id = sprintf('%08x', crc32(json_encode($args['target']).(++$this->counter)));
        $this->resticSnapshots[$id] = ['cell' => $args['cell'], 'bytes' => 5 * 1048576, 'files' => 120];

        return ['resticSnapshotId' => $id, 'filesNew' => 12, 'filesChanged' => 3, 'bytesAdded' => 1048576, 'bytesTotal' => 5 * 1048576, 'durationSeconds' => 3.5];
    }
}
