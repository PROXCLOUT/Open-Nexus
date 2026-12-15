<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Nexusd\NexusdException;

/**
 * The stack part of the fake nexusd (contracts/nexusd-ops.md, "Eigene Compose-Stacks"): deploy keys, the server's approval list, `stack.inspect`
 * and `workload.deploy` with `stack` (approval, key, images, variables, builds that run longer than a call), and the per-Compose-service state
 * behind `composeService`. As strict as the real one where the control plane depends on it.
 */
final class FakeStacks
{
    /** @var array<string, array{publicKey: string, fingerprint: string}> stackId => key */
    public array $keys = [];
    /** @var array<string, array{publicKey: string, fingerprint: string}> stackId => the key a rotation prepared */
    public array $next = [];
    /** @var list<array{stackId: string, repo: string, ref: string, key: string}>|null null = the operator approved every stack as the control plane describes it */
    public ?array $approvals = null;
    /** `ok` | `missing` | `insecure` */
    public string $listState = 'ok';
    /** @var array<string, mixed> merged over the default answer of `stack.inspect` */
    public array $inspect = [];
    /** Do the images of the default inspection count as approved? */
    public bool $imagesApproved = true;
    /** The next n calls of `workload.deploy` with a stack answer that a build is still running */
    public int $buildRunning = 0;
    /** Thrown by `stack.inspect` and the deploy (fetch problems, host key) */
    public ?NexusdException $fetchError = null;
    /** @var array<string, array{repo: string, ref: string}> what the control plane asked about (for the "approve everything" mode) */
    public array $seen = [];
    /** @var array<string, array<string, mixed>> stackId => the arguments of the last deploy */
    public array $deploys = [];
    /** @var array<string, array<string, string>> "cell/service" => compose service => running|stopped */
    public array $instances = [];
    private int $counter = 0;

    /** @return array<string, mixed> the compose model a typical stack has: an app with a web port, a database, two volumes */
    public static function composeModel(): array
    {
        $env = static fn (string $n, string $v): array => ['name' => $n, 'value' => $v];

        return [
            'services' => [
                ['name' => 'app', 'image' => 'ghcr.io/example/app:1.0', 'environment' => [$env('DB_PASSWORD', '${DB_PASSWORD}'), $env('LOG_LEVEL', '${LOG_LEVEL:-info}')], 'ports' => [['containerFrom' => 8080, 'containerTo' => 8080, 'proto' => 'tcp', 'internal' => false]], 'expose' => [], 'mounts' => [['volume' => 'data', 'path' => '/data']], 'dependsOn' => [['service' => 'db', 'condition' => 'service_healthy']], 'webPort' => 8080, 'memoryBytes' => 268435456],
                ['name' => 'db', 'image' => 'postgres:16', 'environment' => [$env('POSTGRES_PASSWORD', '${DB_PASSWORD}')], 'ports' => [], 'expose' => [['containerFrom' => 5432, 'containerTo' => 5432, 'proto' => 'tcp', 'internal' => true]], 'mounts' => [['volume' => 'pgdata', 'path' => '/var/lib/postgresql/data']], 'dependsOn' => [], 'healthcheck' => ['test' => ['pg_isready']]],
            ],
            'volumes' => [['name' => 'data', 'sizeGB' => 5, 'sizeSet' => false, 'usedBy' => 'app'], ['name' => 'pgdata', 'sizeGB' => 10, 'sizeSet' => true, 'usedBy' => 'db']],
            'startOrder' => ['db', 'app'], 'ignored' => [],
        ];
    }

    /** @return array<string, mixed> */
    private function inspection(string $commit): array
    {
        $images = [
            ['service' => 'app', 'ref' => 'ghcr.io/example/app:1.0', 'digest' => 'sha256:'.str_repeat('a', 64), 'approved' => $this->imagesApproved],
            ['service' => 'db', 'ref' => 'postgres:16', 'digest' => 'sha256:'.str_repeat('b', 64), 'approved' => $this->imagesApproved],
        ];

        return $this->inspect + ['commit' => $commit, 'composeSha256' => str_repeat('d', 64), 'compose' => self::composeModel(), 'violations' => [], 'images' => $images, 'builds' => [], 'warnings' => []];
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    public function handle(string $op, array $args): array
    {
        return match ($op) {
            'stack.key.create' => $this->create($args['stackId']),
            'stack.key.rotate' => $this->rotate($args['stackId']),
            'stack.key.delete' => $this->deleteKey($args['stackId']),
            'stack.approvals.list' => ['path' => '/etc/opennexus/approved-stacks', 'state' => $this->listState, 'entries' => $this->listState === 'ok' ? $this->entries() : []],
            default => $this->inspectRef($args),
        };
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function inspectRef(array $args): array
    {
        $this->authorize($args['stackId'], $args['repo'], $this->ruleOf($args['ref']));
        $this->fetchError === null || throw $this->fetchError;
        $commit = preg_match('/^[0-9a-f]{40}$/', $args['ref']) === 1 ? $args['ref'] : str_repeat('c', 40);

        return $this->inspection($commit);
    }

    /** The error nexusd answers when the stack is not approved for this repository (`approved-stacks`) or has no key */
    private function authorize(string $stackId, string $repo, string $ref): void
    {
        isset($this->keys[$stackId]) || throw new NexusdException('stack.key_missing', 409);
        $this->seen[$stackId] = ['repo' => $repo, 'ref' => $ref];
        if ($this->approvals === null) {
            return;
        }
        if ($this->listState !== 'ok') {
            throw new NexusdException('stack.not_approved', 403, params: ['stackId' => $stackId, 'reason' => $this->listState === 'missing' ? 'list_missing' : 'list_insecure']);
        }
        foreach ($this->approvals as $entry) {
            if ($entry['stackId'] === $stackId) {
                $entry['repo'] === $repo || throw new NexusdException('stack.not_approved', 403, params: ['stackId' => $stackId, 'reason' => 'repo_mismatch']);
                $entry['key'] === $this->keys[$stackId]['fingerprint'] || throw new NexusdException('stack.not_approved', 403, params: ['stackId' => $stackId, 'reason' => 'key_mismatch']);

                return;
            }
        }
        throw new NexusdException('stack.not_approved', 403, params: ['stackId' => $stackId, 'reason' => 'not_listed']);
    }

    /** `refs/heads/x` stays; a concrete tag stays; the approval rule of a tag pattern is not known to the fake */
    private function ruleOf(string $ref): string
    {
        return $ref;
    }

    /** @return list<array{stackId: string, repo: string, ref: string, key: string}> */
    private function entries(): array
    {
        if ($this->approvals !== null) {
            return $this->approvals;
        }
        $out = [];
        foreach ($this->seen as $id => $s) {
            isset($this->keys[$id]) && $out[] = ['stackId' => $id, 'repo' => $s['repo'], 'ref' => $s['ref'], 'key' => $this->keys[$id]['fingerprint']];
        }

        return $out;
    }

    /** @return array{publicKey: string, fingerprint: string} */
    private function make(string $stackId): array
    {
        $n = ++$this->counter;

        return ['publicKey' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAI'.str_pad((string) $n, 20, 'x').' opennexus-'.$stackId, 'fingerprint' => 'SHA256:'.substr(hash('sha256', 'stack'.$n.$stackId), 0, 43)];
    }

    /** @return array{publicKey: string, fingerprint: string} */
    private function create(string $stackId): array
    {
        return $this->keys[$stackId] ??= $this->make($stackId);
    }

    /** @return array<string, mixed> */
    private function rotate(string $stackId): array
    {
        isset($this->keys[$stackId]) || throw new NexusdException('stack.key_missing', 409);
        if (!isset($this->next[$stackId])) {
            return ['pending' => true] + ($this->next[$stackId] = $this->make($stackId));
        }
        $this->keys[$stackId] = $this->next[$stackId];
        unset($this->next[$stackId]);

        return $this->keys[$stackId];
    }

    /** @return array<string, mixed> */
    private function deleteKey(string $stackId): array
    {
        isset($this->keys[$stackId]) || throw new NexusdException('stack.key_missing', 409);
        unset($this->keys[$stackId], $this->next[$stackId]);

        return [];
    }

    /**
     * `workload.deploy` with `stack`: what nexusd checks before it changes anything, in its order.
     *
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed> the services of the result
     */
    public function deploy(array $args): array
    {
        $stack = $args['stack'];
        $this->authorize($stack['id'], $args['source']['git'], $stack['ref']);
        $this->fetchError === null || throw $this->fetchError;
        $inspection = $this->inspection($stack['commit']);
        $missing = [];
        $env = (array) ($args['env'] ?? []);
        foreach ($inspection['compose']['services'] as $s) {
            foreach ($s['environment'] as $e) {
                preg_match_all('/\$\{([A-Z_][A-Z0-9_]*)(:-[^}]*)?\}/', $e['value'], $m, PREG_SET_ORDER);
                foreach ($m as $hit) {
                    isset($hit[2]) || array_key_exists($hit[1], (array) ($env[$s['name']] ?? [])) || $missing[$s['name'].'.'.$hit[1]] = true;
                }
            }
        }
        $missing === [] || throw new NexusdException('stack.variables_missing', 422, params: ['variables' => implode(',', array_keys($missing))]);
        $unapproved = array_values(array_map(static fn (array $i): string => preg_replace('/:[^:\/@]+$/', '', $i['ref']).'@'.$i['digest'], array_filter($inspection['images'], static fn (array $i): bool => !$i['approved'])));
        $unapproved === [] || throw new NexusdException('image.not_approved', 403, params: ['image' => $unapproved[0], 'images' => $unapproved]);
        if ($this->buildRunning > 0) {
            --$this->buildRunning;
            throw new NexusdException('backend.error', 500, params: ['reason' => 'build_running']);
        }
        $this->deploys[$stack['id']] = $args;

        return array_values(array_map(fn (array $s): array => ['name' => $s['name'], 'instance' => 'i-'.$s['name'], 'digest' => 'sha256:'.str_repeat($s['name'] === 'db' ? 'b' : 'a', 64), 'healthy' => true], $inspection['compose']['services']));
    }

    /** Names of the compose services of a deployed stack */
    public function registerInstances(string $key, array $names): void
    {
        $this->instances[$key] = array_fill_keys($names, 'running');
    }

    /** @return list<string> */
    public function names(string $key): array
    {
        return array_keys($this->instances[$key] ?? []);
    }

    /** @param array<string, mixed> $args */
    public function control(string $op, string $key, ?string $service): void
    {
        $state = ['workload.start' => 'running', 'workload.stop' => 'stopped', 'workload.restart' => 'running'][$op];
        if ($service !== null) {
            isset($this->instances[$key][$service]) || throw new NexusdException('service.not_found', 404);
            $this->instances[$key][$service] = $state;

            return;
        }
        foreach (array_keys($this->instances[$key] ?? []) as $name) {
            $this->instances[$key][$name] = $state;
        }
    }

    /** @return list<array<string, mixed>> */
    public function serviceStates(string $key): array
    {
        $out = [];
        foreach ($this->instances[$key] ?? [] as $name => $state) {
            $out[] = ['name' => $name, 'instance' => 'i-'.$name, 'state' => $state, 'health' => $state === 'running' ? 'healthy' : 'unknown', 'restarts' => 0];
        }

        return $out;
    }
}
