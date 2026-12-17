<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Hosting\Ports\ServicePorts;
use App\Nexusd\NexusdException;

/**
 * The hosting operations of the fake nexusd (platform cells, DNS, edge, mail, ingress, runtime, packages, files, terminal, SSH): minimal but stateful,
 * so that a test can read back what the control plane wrote. Arguments are already checked against `NexusdOps` by `FakeNexusd`.
 */
final class FakeHosting
{
    /** @var array<string, array<string, mixed>> role => platform cell */
    public array $platform = [];
    public \App\Tests\SecurityOps\FakeMalware $malware;
    public FakeWordpress $wordpress;
    public function __construct()
    {
        $this->malware = new \App\Tests\SecurityOps\FakeMalware();
        $this->wordpress = new FakeWordpress();
    }

    /** @var array<string, array<string, mixed>> zone => {serial, dnssec, rrsets: key => rrset} */
    public array $zones = [];
    /** @var array<string, array<string, mixed>> host => certificate */
    public array $certs = [];
    /** @var array<string, array<string, mixed>> domain => {dkim, mailboxes, aliases, ...} */
    public array $mailDomains = [];
    /** @var array<string, array<string, mixed>> */
    public array $mailboxes = [];
    /** @var array<string, array<string, mixed>> */
    public array $aliases = [];
    /** @var array<string, array<string, mixed>> cell/login => ssh user */
    public array $sshUsers = [];
    /** @var array<string, mixed> */
    public array $sshGateway = [];
    /** @var array<string, mixed> */
    public array $ingress = ['enabled' => false, 'state' => 'stopped', 'connections' => 0, 'version' => '2026.1.0'];
    /** @var array<string, array<string, array<string, mixed>>> cell => service => files: path => {content, mtime, ...} */
    public array $files = [];
    /** @var list<array<string, mixed>> */
    public array $terminals = [];
    /** @var array<string, list<array<string, mixed>>> cell => jobs of the last `cron.set` */
    public array $cron = [];
    /** @var array<string, array<string, mixed>> `cell/service` => running dbadmin session (args of `dbadmin.start`) */
    public array $dbadmin = [];
    /** @var array<string, list<array<string, mixed>>> cell/service => packages */
    public array $packages = [];
    /** @var array<string, mixed> */
    public array $mailReplication = ['role' => 'none', 'status' => 'off'];
    /** @var array<string, mixed> what `mail.selftest` reports: id => ok */
    public array $selftest = ['smtp_listening' => true, 'submission' => true, 'imaps' => true, 'tls_valid' => true, 'rspamd' => true, 'outbound25' => true];
    /** @var array<string, mixed> merged over `mail.queue.status` */
    public array $queue = [];
    /** @var array<string, mixed> merged over the `package.resolve` result */
    public array $resolve = [];
    /** `edge.cert.status` of a host: status/lastError override */
    public array $certStatus = [];
    /** WAF and intrusion prevention (own fake: tests/Support/FakeSecurityOps) */
    public ?FakeSecurityOps $secOps = null;
    private int $serial = 2026000000;
    private int $counter = 0;

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    public function handle(string $op, array $args): array
    {
        return match (true) {
            str_starts_with($op, 'platform.') => $this->platform($op, $args),
            str_starts_with($op, 'ai.') => $this->ai($op, $args),
            str_starts_with($op, 'dns.') => $this->dns($op, $args),
            str_starts_with($op, 'edge.') => $this->edge($op, $args),
            str_starts_with($op, 'files.') => $this->filesOp($op, $args),
            $op === 'terminal.open' => $this->terminal($args),
            str_starts_with($op, 'cron.') => $this->cronOp($op, $args),
            str_starts_with($op, 'port.') => $this->portOp($op, $args),
            $op === 'store.script.run' => $this->storeScript($args),
            str_starts_with($op, 'store.script.') => $this->storeRun($op, $args),
            str_starts_with($op, 'dbadmin.') => $this->dbadmin($op, $args),
            str_starts_with($op, 'ingress.') || $op === 'node.ports.set' => $this->ingress($op, $args),
            str_starts_with($op, 'package.') => $this->packages($op, $args),
            $op === 'php.config.set' => $this->phpConfig($args),
            str_starts_with($op, 'mail.') => $this->mail($op, $args),
            str_starts_with($op, 'ssh.') => $this->ssh($op, $args),
            str_starts_with($op, 'malware.') => $this->malware->handle($op, $args),
            str_starts_with($op, 'wp.') => $this->wordpress->handle($op, $args),
            str_starts_with($op, 'waf.') || str_starts_with($op, 'ips.') => ($this->secOps ??= new FakeSecurityOps())->handle($op, $args),
            default => [], // other areas: empty result until they are implemented
        };
    }

    /** @var array<string, array<string, mixed>> `cell/service` => last `php.config.set` */
    public array $php = [];
    /** @var array<string, string> minor version => patch the node store installs (default: the newest of the feed) */
    public array $phpPatch = [];

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function phpConfig(array $args): array
    {
        $key = $args['cell'].'/'.$args['service'];
        $this->php[$key] = ['reloads' => ($this->php[$key]['reloads'] ?? 0) + 1] + $args;
        $patch = $this->phpPatch[$args['version']] ?? \App\Hosting\Php\PhpFeed::latest($args['version']);

        return ['version' => $patch, 'handler' => 'php-fpm', 'validated' => true, 'reload' => 'graceful', 'appliedAt' => gmdate('Y-m-d\TH:i:s\Z')];
    }

    /** @var list<array<string, mixed>> store.script.run calls (env values are NOT kept) */
    public array $scriptRuns = [];
    /** @var list<array<string, string>> the environment of each `store.script.run` call, as the cell receives it (tests that check what is injected) */
    public array $scriptEnvs = [];

    /**
     * Pretends to run a store script: synthetic output that names the env entries (so redaction is visible), a line `exit <n>` at the start of a line fails (indented ones belong to a real script's branches).
     *
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function storeScript(array $args): array
    {
        $env = (array) $args['env'];
        $this->scriptEnvs[] = $env;
        $stdout = "[fake] {$args['phase']} {$args['itemId']}@{$args['version']} as project\n";
        foreach ($env as $key => $value) {
            $stdout .= "{$key}={$value}\n";
        }
        // test scripts fail with a bare `exit N` line; real scripts (with a shebang, e.g. fixtures) are not interpreted: they succeed
        $failed = !str_starts_with((string) $args['script'], '#!') && preg_match('/^exit\s+[1-9][0-9]*\s*$/m', (string) $args['script']) === 1;
        $stderr = $failed ? "[fake] script exited with a non-zero status\n" : '';
        foreach ($args['secretKeys'] as $key) {
            $stdout = str_replace((string) ($env[$key] ?? "\0"), '***', $stdout);
        }
        $this->scriptRuns[] = ['cell' => $args['cell'], 'service' => $args['service'] ?? null, 'itemId' => $args['itemId'], 'version' => $args['version'], 'phase' => $args['phase'], 'scriptSha256' => $args['scriptSha256'], 'envNames' => array_keys($env), 'timeoutSeconds' => $args['timeoutSeconds'], 'prepare' => $args['prepare'] ?? null];

        return ['exitCode' => $failed ? 1 : 0, 'stdout' => $stdout, 'stderr' => $stderr, 'truncated' => false, 'timedOut' => false, 'durationMs' => 5, 'scriptPath' => "/opt/opennexus/store/{$args['itemId']}/{$args['version']}/{$args['phase']}.sh"];
    }

    /**
     * Detached runs (`store.script.start|status|cancel`, as nexusd answers them): the run id makes a start idempotent (the same id attaches, the script
     * is recorded ONCE in `$scriptRuns`), a run takes `$scriptRunningPolls[$phase]` (default `$runningPolls`) polls and 30 s per poll to end, and
     * `$loseRuns` makes the next run end without an exit code (`store.script_lost`).
     *
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function storeRun(string $op, array $args): array
    {
        $key = $args['cell'].'|'.$args['runId'];
        if ($op === 'store.script.start') {
            if (isset($this->storeRuns[$key])) {
                $run = &$this->storeRuns[$key];
                $run['sha'] === $args['scriptSha256'] || throw new \App\Nexusd\NexusdException('store.run_conflict', 409);
                ++$run['attached'];

                return ['runId' => $args['runId'], 'state' => $run['polls'] <= 0 ? 'finished' : 'running', 'attached' => true, 'scriptPath' => $run['result']['scriptPath']];
            }
            $result = $this->storeScript($args);
            $this->storeRuns[$key] = ['sha' => $args['scriptSha256'], 'result' => $result, 'polls' => $this->scriptRunningPolls[$args['phase']] ?? $this->runningPolls, 'elapsed' => 0, 'attached' => 0, 'lost' => $this->loseRuns, 'cancelled' => false];
            $this->loseRuns = false;

            return ['runId' => $args['runId'], 'state' => $this->storeRuns[$key]['polls'] <= 0 ? 'finished' : 'running', 'attached' => false, 'scriptPath' => $result['scriptPath']];
        }
        isset($this->storeRuns[$key]) || throw new \App\Nexusd\NexusdException('store.run_not_found', 404);
        $run = &$this->storeRuns[$key];
        if ($op === 'store.script.cancel') {
            $cancelled = $run['polls'] > 0 && !$run['cancelled'];
            $run['cancelled'] = $run['cancelled'] || $cancelled;

            return ['runId' => $args['runId'], 'cancelled' => $cancelled];
        }
        ++$this->statusCalls;
        $base = ['runId' => $args['runId'], 'scriptPath' => $run['result']['scriptPath']];
        if ($run['cancelled']) {
            return $base + ['state' => 'finished', 'exitCode' => 143, 'stdout' => '', 'stderr' => '', 'truncated' => false, 'timedOut' => false, 'durationMs' => $run['elapsed'], 'error' => 'store.script_cancelled'];
        }
        if ($run['polls'] > 0) {
            --$run['polls'];
            $run['elapsed'] += 30_000;

            return $base + ['state' => 'running', 'exitCode' => 0, 'stdout' => '[fake] still running'."\n", 'stderr' => '', 'truncated' => false, 'timedOut' => false, 'durationMs' => $run['elapsed']];
        }
        if ($run['lost']) {
            return $base + ['state' => 'finished', 'exitCode' => -1, 'stdout' => '', 'stderr' => '', 'truncated' => false, 'timedOut' => false, 'durationMs' => $run['elapsed'], 'error' => 'store.script_lost'];
        }

        return $base + ['state' => 'finished'] + array_diff_key($run['result'], ['scriptPath' => 1]) + ['error' => ''];
    }

    /** @var array<string, array<string, mixed>> "cell|runId" => simulated detached run */
    public array $storeRuns = [];
    /** @var array<string, int> phase => polls a run of that phase answers "running" */
    public array $scriptRunningPolls = [];
    public int $runningPolls = 0;
    public bool $loseRuns = false;
    public int $statusCalls = 0;

    /** @return array<string, mixed> */
    private function platform(string $op, array $args): array
    {
        if ($op === 'platform.cell.ensure') {
            $existing = $this->platform[$args['role']] ?? null;
            $this->platform[$args['role']] = ['cell' => 'p-'.$args['role'], 'role' => $args['role'], 'version' => $args['version'], 'imageDigest' => $args['image']['digest'], 'state' => 'running', 'health' => in_array($args['role'], ['edge', 'dns'], true) ? 'healthy' : 'unknown', 'restarts' => 0, // like the real host: only edge and dns have a probe
                 'startedAt' => '2026-01-01T00:00:00Z'];

            return $this->platform[$args['role']] + ['changed' => $existing === null || $existing['version'] !== $args['version'], 'restarted' => false];
        }
        $cells = array_values(array_filter($this->platform, static fn (array $c) => !isset($args['role']) || $c['role'] === $args['role']));

        return ['cells' => $cells];
    }

    /** @return array<string, mixed> */
    private function dns(string $op, array $args): array
    {
        $zone = $args['zone'] ?? null;
        switch ($op) {
            case 'dns.zone.set':
                $existing = $this->zones[$zone] ?? null;
                $this->zones[$zone] = ['serial' => ++$this->serial, 'dnssec' => $args['dnssec'], 'nameservers' => $args['nameservers'], 'rrsets' => $existing['rrsets'] ?? []];

                return ['zone' => $zone, 'serial' => $this->serial, 'dnssec' => $args['dnssec'] ? ['status' => 'active', 'dsRecords' => [['keyTag' => 12345, 'algorithm' => 13, 'digestType' => 2, 'digest' => str_repeat('ab', 32)]]] : ['status' => 'off', 'dsRecords' => []]];
            case 'dns.zone.delete':
                isset($this->zones[$zone]) || throw new NexusdException('dns.zone_not_found', 404);
                unset($this->zones[$zone]);

                return [];
            case 'dns.zone.status':
                $list = array_filter($this->zones, static fn (string $name) => $zone === null || $name === $zone, ARRAY_FILTER_USE_KEY);

                return ['zones' => array_values(array_map(static fn (array $z, string $name) => ['zone' => $name, 'kind' => 'primary', 'serial' => $z['serial'], 'dnssec' => $z['dnssec'] ? 'active' : 'off', 'lastNotifyAt' => null, 'lastTransferAt' => null, 'lagSeconds' => null], $list, array_keys($list)))];
            case 'dns.record.set':
                isset($this->zones[$zone]) || throw new NexusdException('dns.zone_not_found', 404);
                foreach ($args['rrsets'] as $rrset) {
                    $this->zones[$zone]['rrsets'][$rrset['name'].'|'.$rrset['type']] = $rrset;
                }
                $this->zones[$zone]['serial'] = ++$this->serial;

                return ['zone' => $zone, 'serial' => $this->serial];
            case 'dns.record.delete':
                isset($this->zones[$zone]) || throw new NexusdException('dns.zone_not_found', 404);
                foreach ($args['rrsets'] as $rrset) {
                    unset($this->zones[$zone]['rrsets'][$rrset['name'].'|'.$rrset['type']]);
                }
                $this->zones[$zone]['serial'] = ++$this->serial;

                return ['zone' => $zone, 'serial' => $this->serial];
            default:
                return [];
        }
    }

    /** @return array<string, mixed> */
    private function edge(string $op, array $args): array
    {
        $host = $args['host'] ?? null;
        switch ($op) {
            case 'edge.route.set':
                $this->certs[$host] ??= ['host' => $host, 'issuer' => $args['tls']['issuer'], 'challenge' => $args['tls']['challenge'], 'status' => 'issued', 'notBefore' => '2026-11-01T00:00:00Z', 'notAfter' => '2027-02-01T00:00:00Z', 'lastError' => null];

                return ['host' => $host, 'tls' => 'active'];
            case 'edge.cert.status':
                $list = array_values(array_filter($this->certs, static fn (array $c) => $host === null || $c['host'] === $host));

                return ['certs' => array_map(fn (array $c) => array_replace($c, $this->certStatus[$c['host']] ?? []), $list)];
            case 'edge.cert.renew':
                isset($this->certs[$host]) || throw new NexusdException('route.not_found', 404);
                $this->certs[$host]['notAfter'] = '2027-05-01T00:00:00Z';

                return ['status' => 'renewing'];
            case 'edge.cert.custom.set':
                $this->certs[$host] = ['host' => $host, 'issuer' => $args['issuer'], 'challenge' => null, 'status' => 'issued', 'notBefore' => '2026-11-01T00:00:00Z', 'notAfter' => '2027-11-01T00:00:00Z', 'lastError' => null, 'hasKey' => $args['keyPem'] !== ''];

                return ['notAfter' => '2027-11-01T00:00:00Z'];
            case 'edge.cert.delete':
                unset($this->certs[$host]);

                return [];
            default:
                return [];
        }
    }

    /** Puts a file into the fake cell (tests): `$cell`, `$service` null = environment */
    public function put(string $cell, ?string $service, string $path, string $content, string $type = 'file'): void
    {
        $this->files[$cell][$service ?? '-'][$path] = ['type' => $type, 'content' => $content, 'size' => strlen($content), 'mtime' => $this->time(), 'mode' => '0644', 'owner' => 'app'];
    }

    private function time(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', 1_800_000_000 + ++$this->counter);
    }

    /** @return array<string, mixed> */
    private function filesOp(string $op, array $args): array
    {
        $bucket = &$this->files[$args['cell']][$args['service'] ?? '-'];
        $bucket ??= [];
        $path = $args['path'] ?? null;
        // like the real ValidFilePath: files.* paths start with "/" (the Incus host answered files.path_invalid for "www/x.txt")
        if (is_string($path) && !str_starts_with($path, '/')) {
            throw new NexusdException('files.path_invalid', 400);
        }
        switch ($op) {
            case 'files.list':
                $prefix = rtrim($path, '/').'/';
                $entries = [];
                foreach ($bucket as $p => $f) {
                    if (str_starts_with($p, $prefix) && !str_contains(substr($p, strlen($prefix)), '/')) {
                        $entries[] = ['name' => substr($p, strlen($prefix)), 'type' => $f['type'], 'size' => $f['size'], 'mtime' => $f['mtime'], 'mode' => $f['mode'], 'owner' => $f['owner'], 'linkTarget' => null];
                    }
                }

                return ['entries' => $entries, 'truncated' => false];
            case 'files.stat':
                isset($bucket[$path]) || throw new NexusdException('files.not_found', 404);

                return array_intersect_key($bucket[$path], array_flip(['type', 'size', 'mtime', 'mode', 'owner']));
            case 'files.read':
                isset($bucket[$path]) || throw new NexusdException('files.not_found', 404);
                $f = $bucket[$path];
                $binary = str_contains($f['content'], "\0");

                return ['content' => $binary || $f['size'] > $args['maxBytes'] ? null : $f['content'], 'binary' => $binary, 'size' => $f['size'], 'mtime' => $f['mtime']];
            case 'files.write':
                $exists = isset($bucket[$path]);
                if ($exists && $args['expectedMtime'] === null && !$args['overwrite']) {
                    throw new NexusdException('files.exists', 409);
                }
                if ($exists && $args['expectedMtime'] !== null && $args['expectedMtime'] !== $bucket[$path]['mtime']) {
                    throw new NexusdException('files.conflict', 409);
                }
                $this->put($args['cell'], $args['service'], $path, $args['content']);

                return ['mtime' => $bucket[$path]['mtime'], 'size' => strlen($args['content'])];
            case 'files.mkdir':
                $this->put($args['cell'], $args['service'], $path, '', 'dir');

                return [];
            case 'files.move':
                foreach ($args['from'] as $from) {
                    isset($bucket[$from]) || throw new NexusdException('files.not_found', 404);
                    $bucket[rtrim($args['to'], '/').'/'.basename($from)] = $bucket[$from];
                    unset($bucket[$from]);
                }

                return ['moved' => count($args['from'])];
            case 'files.copy':
                foreach ($args['from'] as $from) {
                    $bucket[rtrim($args['to'], '/').'/'.basename($from)] = $bucket[$from] ?? throw new NexusdException('files.not_found', 404);
                }

                return ['copied' => count($args['from']), 'bytes' => 1];
            case 'files.delete':
                $n = 0;
                foreach ($args['paths'] as $p) {
                    foreach (array_keys($bucket) as $existing) {
                        if ($existing === $p || str_starts_with($existing, rtrim($p, '/').'/')) {
                            unset($bucket[$existing]);
                            ++$n;
                        }
                    }
                }

                return ['deleted' => $n, 'bytes' => 0];
            case 'files.chmod':
                foreach ($args['paths'] as $p) {
                    isset($bucket[$p]) && $bucket[$p]['mode'] = $args['mode'];
                }

                return ['changed' => count($args['paths'])];
            case 'files.extract':
                isset($bucket[$args['archive']]) || throw new NexusdException('files.not_found', 404);
                str_contains($bucket[$args['archive']]['content'], '../') && throw new NexusdException('files.archive_unsafe', 400);
                $this->put($args['cell'], $args['service'], rtrim($args['target'], '/').'/extracted.txt', 'x');

                return ['files' => 1, 'bytes' => 1];
            case 'files.compress':
                $this->put($args['cell'], $args['service'], $args['target'], 'archive');

                return ['bytes' => 7];
            case 'files.upload.prepare':
                return ['ticket' => $this->next('up-'), 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 60)];
            default: // files.download.prepare
                isset($bucket[$path]) || throw new NexusdException('files.not_found', 404);

                return ['ticket' => $this->next('tk-'), 'size' => $bucket[$path]['size'], 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 60)];
        }
    }

    /** @return array<string, mixed> */
    private function cronOp(string $op, array $args): array
    {
        if ($op === 'cron.set') {
            $this->cron[$args['cell']] = $args['jobs'];

            return ['installed' => count($args['jobs']), 'active' => count(array_filter($args['jobs'], static fn (array $j) => $j['enabled']))];
        }
        foreach ($this->cron[$args['cell']] ?? [] as $job) {
            if ($job['id'] === $args['jobId']) {
                $code = preg_match('/\bexit\s+([0-9]{1,3})\b/', $job['command'], $m) === 1 ? (int) $m[1] : 0;

                return ['exitCode' => $code, 'durationMs' => 42, 'output' => "[fake] {$job['command']}\n", 'startedAt' => gmdate('Y-m-d\TH:i:s\Z', 1_800_000_000 + ++$this->counter)];
            }
        }

        throw new NexusdException('cron.not_found', 404);
    }

    /** @var array<string, array<string, mixed>> `proto/publicPort` => `{cell, service, proto, publicPort, targetPort}` (public service ports, `port.set`) */
    public array $servicePorts = [];

    /**
     * Public service ports like the real nexusd: idempotent, a port of another service is `port.in_use` (409), reserved ones `ports.forbidden` (400).
     *
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    /** @var list<int> host ports nexusd reserves from its own configuration (approval page, SSH gateway, expected ports): `port.set` answers `ports.forbidden` */
    public array $reservedByConfig = [];

    private function portOp(string $op, array $args): array
    {
        if ($op === 'port.list') {
            return ['ports' => array_values(array_filter($this->servicePorts, static fn (array $p) => !isset($args['service']) || $p['service'] === $args['service']))];
        }
        $key = $args['proto'].'/'.$args['publicPort'];
        $have = $this->servicePorts[$key] ?? null;
        $own = $have !== null && $have['cell'] === $args['cell'] && $have['service'] === $args['service'];
        if ($op === 'port.delete') {
            $have !== null && !$own && throw new NexusdException('port.in_use', 409);
            unset($this->servicePorts[$key]);

            return [];
        }
        $port = (int) $args['publicPort'];
        ($port < 1024 || in_array($port, [2222, 3306, 5432], true) || ($port >= 7700 && $port <= 7799) || ($port >= 18000 && $port <= 18999)) && throw new NexusdException('ports.forbidden', 400);
        ServicePorts::targetForbidden((string) $args['proto'], (int) $args['targetPort']) && throw new NexusdException('port.target_forbidden', 400);
        in_array($port, $this->reservedByConfig, true) && throw new NexusdException('ports.forbidden', 400);
        $have !== null && !$own && throw new NexusdException('port.in_use', 409);
        $this->servicePorts[$key] = ['cell' => $args['cell'], 'service' => $args['service'], 'proto' => $args['proto'], 'publicPort' => $port, 'targetPort' => $args['targetPort']];

        return ['port' => $this->servicePorts[$key]];
    }

    /** @return array<string, mixed> */
    private function terminal(array $args): array
    {
        $this->terminals[] = $args;

        return ['ticket' => $this->next('term-'), 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 60)];
    }

    /** @return array<string, mixed> */
    private function dbadmin(string $op, array $args): array
    {
        $key = $args['cell'].'/'.$args['service'];
        if ($op === 'dbadmin.stop') {
            unset($this->dbadmin[$key]);

            return [];
        }
        $this->dbadmin[$key] = $args;

        return ['listenPort' => 8080, 'startedAt' => gmdate('Y-m-d\TH:i:s\Z')];
    }

    /** @return array<string, mixed> */
    private function ssh(string $op, array $args): array
    {
        switch ($op) {
            case 'ssh.user.set':
                $this->sshUsers[$args['cell'].'/'.$args['login']] = $args;

                return ['login' => $args['login'], 'fingerprints' => array_map(static fn (string $k) => 'SHA256:'.substr(hash('sha256', $k), 0, 20), $args['publicKeys']), 'state' => 'active'];
            case 'ssh.user.delete':
                unset($this->sshUsers[$args['cell'].'/'.$args['login']]);

                return [];
            default:
                $this->sshGateway = $args;

                return ['port' => $args['port'], 'hostKeyFingerprints' => ['SHA256:hostkeyfingerprint'], 'appliedAt' => '2026-01-01T00:00:00Z'];
        }
    }

    /** @var array<string, mixed> */
    public array $ports = [];

    /** @return array<string, mixed> */
    private function ingress(string $op, array $args): array
    {
        switch ($op) {
            case 'ingress.tunnel.set':
                $this->ingress = ['enabled' => $args['enabled'], 'state' => $args['enabled'] ? 'connected' : 'stopped', 'connections' => $args['enabled'] ? 4 : 0, 'version' => '2026.1.0', 'originUrl' => $args['originUrl'], 'token' => $args['tunnelToken'] ?? ($this->ingress['token'] ?? null)];

                return array_intersect_key($this->ingress, array_flip(['enabled', 'state', 'connections', 'version']));
            case 'ingress.tunnel.status':
                return array_intersect_key($this->ingress, array_flip(['state', 'connections', 'version'])) + ['lastConnectedAt' => '2026-01-01T00:00:00Z'];
            default: // node.ports.set
                $this->ports = $args['forwards'];

                return ['forwards' => $args['forwards'], 'appliedAt' => '2026-01-01T00:00:00Z'];
        }
    }

    /** @return array<string, mixed> */
    private function packages(string $op, array $args): array
    {
        $key = $args['cell'].'/'.$args['service'];
        switch ($op) {
            case 'package.resolve':
                $name = $args['name'];
                $name === 'missing-pkg' && throw new NexusdException('package.not_found', 404);
                $version = $args['version'] ?? '1.2.3';
                $checksum = $args['source'] === 'npm' ? ['integrity' => 'sha512-'.base64_encode(hash('sha512', $name.$version, true))] : ['sha256' => hash('sha256', $name.$version)];

                return array_replace_recursive(['resolved' => ['name' => $name, 'version' => $version, 'license' => 'MIT'] + $checksum, 'tree' => [['name' => 'dep-a', 'version' => '2.0.0', 'license' => 'ISC', 'hasInstallScript' => false] + $checksum], 'totalBytes' => 2048], $this->resolve);
            case 'package.install':
                $this->packages[$key][] = ['source' => $args['source'], 'name' => $args['name'], 'version' => $args['version'], 'integrity' => $args['integrity'], 'enabled' => true, 'scriptsAllowed' => $args['allowScripts']];

                return ['resolved' => [['name' => $args['name'], 'version' => $args['version'], 'integrity' => $args['integrity']]], 'scriptsSkipped' => [], 'installedAt' => '2026-01-01T00:00:00Z'];
            case 'package.remove':
                $before = count($this->packages[$key] ?? []);
                $this->packages[$key] = array_values(array_filter($this->packages[$key] ?? [], static fn (array $p) => $p['name'] !== $args['name']));
                count($this->packages[$key]) === $before && throw new NexusdException('package.not_found', 404);

                return ['removed' => [$args['name']]];
            default:
                return ['packages' => $this->packages[$key] ?? []];
        }
    }

    /** @return array<string, mixed> */
    private function mail(string $op, array $args): array
    {
        $domain = $args['domain'] ?? null;
        switch ($op) {
            case 'mail.domain.set':
                $existing = $this->mailDomains[$domain] ?? null;
                $selector = $args['dkim']['selector'];
                $this->mailDomains[$domain] = ['args' => $args, 'selector' => $selector, 'rotated' => $existing['rotated'] ?? []];

                return ['domain' => $domain, 'dkim' => ['selector' => $selector, 'publicKey' => 'PUBKEY-'.$selector, 'dnsName' => $selector.'._domainkey.'.$domain, 'dnsValue' => 'v=DKIM1; k=rsa; p=PUBKEY-'.$selector]];
            case 'mail.domain.delete':
                isset($this->mailDomains[$domain]) || throw new NexusdException('mail.domain_not_found', 404);
                $this->mailDomains[$domain]['deleted'] = true;

                return ['state' => 'pending_deletion', 'purgeAfter' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400 * 30)];
            case 'mail.mailbox.set':
                $this->mailboxes[$domain.'/'.$args['localPart']] = $args;

                return ['address' => $args['localPart'].'@'.$domain, 'usedMB' => 0, 'state' => 'active'];
            case 'mail.mailbox.delete':
                unset($this->mailboxes[$domain.'/'.$args['localPart']]);

                return ['state' => 'pending_deletion', 'purgeAfter' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400 * 30)];
            case 'mail.purge':
            case 'mail.purge_now':
                return ['purged' => true];
            case 'mail.alias.set':
                $this->aliases[$domain.'/'.$args['source']] = $args;

                return ['address' => $args['source'].'@'.$domain];
            case 'mail.alias.delete':
                unset($this->aliases[$domain.'/'.$args['source']]);

                return [];
            case 'mail.dkim.rotate':
                $this->mailDomains[$domain]['rotated'][] = $args['selector'];

                return ['selector' => $args['selector'], 'publicKey' => 'PUBKEY-'.$args['selector'], 'dnsName' => $args['selector'].'._domainkey.'.$domain, 'dnsValue' => 'v=DKIM1; k=rsa; p=PUBKEY-'.$args['selector']];
            case 'mail.queue.status':
                return $this->queue + ['active' => 2, 'deferred' => 1, 'oldestAgeSeconds' => 30, 'topDeferReasons' => [['reason' => 'greylisted', 'count' => 1]], 'replication' => $this->mailReplication];
            case 'mail.queue.list':
                $all = array_values(array_filter($this->queueMessages, static fn (array $m) => ($args['status'] ?? 'all') === 'all' || $m['status'] === $args['status']));

                return ['total' => count($all), 'messages' => array_slice($all, (int) $args['offset'], (int) $args['limit'])];
            case 'mail.queue.action':
                $this->queueActions[] = $args;
                $hit = array_values(array_filter($this->queueMessages, static fn (array $m) => in_array($m['id'], $args['ids'], true)));
                if ($args['action'] === 'delete') {
                    $this->queueMessages = array_values(array_filter($this->queueMessages, static fn (array $m) => !in_array($m['id'], $args['ids'], true)));
                }

                return ['affected' => $args['action'] === 'flush' ? count($this->queueMessages) : count($hit)];
            case 'mail.quarantine.list':
                $items = array_values(array_filter($this->quarantine, static fn (array $q) => $q['domain'] === $domain && ($args['reason'] === 'all' || $q['reason'] === $args['reason'])));

                return ['total' => count($items), 'retentionDays' => 14, 'items' => array_map(static fn (array $q) => array_diff_key($q, ['domain' => 1]), $items)];
            case 'mail.quarantine.release':
            case 'mail.quarantine.delete':
                $before = count($this->quarantine);
                $this->quarantine = array_values(array_filter($this->quarantine, static fn (array $q) => !($q['domain'] === $domain && $q['id'] === $args['id'])));
                count($this->quarantine) < $before || throw new NexusdException('mail.quarantine_not_found', 404);

                return $op === 'mail.quarantine.release' ? ['released' => true] : [];
            case 'mail.spam.stats':
                return ['days' => array_map(static fn (int $i) => ['date' => gmdate('Y-m-d', strtotime('-'.$i.' days')), 'ham' => 100 - $i, 'spam' => 10 + $i, 'virus' => $i % 3], range(0, (int) $args['days'] - 1))];
            case 'mail.webmail.set':
                $this->webmail = $args;

                return ['state' => $args['enabled'] ? 'online' : 'off', 'version' => '1.6.9', 'hostname' => $args['hostname']];
            case 'mail.webmail.login.set':
                $this->webmailLogins[$args['tokenHash']] = $args;

                return [];
            case 'mail.selftest':
                return ['checks' => array_map(fn (string $id, bool $ok) => ['id' => $id, 'ok' => $ok, 'detail' => null], array_keys($this->selftest), array_values($this->selftest))];
            case 'mail.replication.set':
                $this->mailReplication = ['role' => $args['role'], 'status' => $args['role'] === 'none' ? 'off' : 'syncing'];
                $this->replicationCalls[] = $args;

                return ['role' => $args['role'], 'status' => $this->mailReplication['status']];
            default: // mail.cert.sync
                return ['notAfter' => '2027-01-01T00:00:00Z'];
        }
    }

    /** @var list<array<string, mixed>> */
    public array $replicationCalls = [];
    /** @var list<array<string, mixed>> what `mail.queue.list` reports */
    public array $queueMessages = [
        ['id' => 'A1B2C3D4E5', 'from' => 'news@example.org', 'to' => ['info@alpha.example'], 'sizeBytes' => 20480, 'queuedAt' => '2026-12-01T10:00:00Z', 'status' => 'deferred', 'reason' => 'greylisted', 'attempts' => 2],
        ['id' => 'F6G7H8I9J0', 'from' => 'info@alpha.example', 'to' => ['x@remote.example', 'y@remote.example'], 'sizeBytes' => 2048, 'queuedAt' => '2026-12-01T11:00:00Z', 'status' => 'active', 'reason' => null, 'attempts' => 0],
    ];
    /** @var list<array<string, mixed>> */
    public array $queueActions = [];
    /** @var list<array<string, mixed>> what `mail.quarantine.list` reports (with the `domain` it belongs to) */
    public array $quarantine = [
        ['domain' => 'alpha.example', 'id' => 'Q0000SPAM1', 'from' => 'spam@bad.example', 'to' => 'info@alpha.example', 'subject' => 'Win now', 'reason' => 'spam', 'score' => 18.5, 'virusName' => null, 'receivedAt' => '2026-12-01T09:00:00Z'],
        ['domain' => 'alpha.example', 'id' => 'Q0000VIRU1', 'from' => 'mal@bad.example', 'to' => 'info@alpha.example', 'subject' => null, 'reason' => 'virus', 'score' => null, 'virusName' => 'Win.Test.EICAR_HDB-1', 'receivedAt' => '2026-12-01T08:00:00Z'],
    ];
    /** @var array<string, mixed> p-ai: state, limits, models (name => state) */
    public array $ai = ['on' => false, 'limits' => [], 'models' => [], 'state' => 'ready', 'error' => null];

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function ai(string $op, array $args): array
    {
        $status = fn (): array => ['state' => $this->ai['on'] ? $this->ai['state'] : 'absent', 'version' => $this->ai['on'] ? '0.40.18' : '', 'address' => $this->ai['on'] ? '10.77.0.8' : '', 'port' => 11434,
            'limits' => $this->ai['limits'] ?: ['memoryMB' => 0, 'diskGB' => 0, 'cpus' => 0, 'keepAliveMinutes' => 0], 'memoryUsedMB' => 12, 'diskUsedGB' => 1.5, 'loadedModels' => [], 'allowCells' => [], 'changed' => true] + ($this->ai['error'] !== null ? ['error' => $this->ai['error']] : []);
        $ready = fn () => $this->ai['on'] && $this->ai['state'] === 'ready' || throw new NexusdException('ai.runtime_not_ready', 409);
        switch ($op) {
            case 'ai.runtime.set':
                $this->ai['on'] = (bool) $args['enabled'];
                $this->ai['limits'] = $args['limits'];
                $args['enabled'] || $this->ai['models'] = [];

                return $status();
            case 'ai.runtime.status':
                return $status();
            case 'ai.model.pull':
                $ready();
                $this->ai['models'][$args['name']] = 'ready';

                return ['name' => $args['name'], 'state' => 'pulling'];
            case 'ai.model.delete':
                $ready();
                isset($this->ai['models'][$args['name']]) || throw new NexusdException('ai.model_not_found', 404);
                unset($this->ai['models'][$args['name']]);

                return ['name' => $args['name'], 'state' => 'deleted'];
            default: // ai.model.list
                $ready();

                return ['models' => array_values(array_map(static fn (string $n, string $s) => ['name' => $n, 'state' => $s, 'sizeBytes' => 1300000000, 'loaded' => false], array_keys($this->ai['models']), $this->ai['models']))];
        }
    }

    /** @var array<string, mixed> the last `mail.webmail.set` */
    public array $webmail = [];
    /** @var array<string, array<string, mixed>> token hash => `mail.webmail.login.set` */
    public array $webmailLogins = [];

    public function next(string $prefix): string
    {
        return $prefix.str_pad((string) ++$this->counter, 6, '0', STR_PAD_LEFT);
    }
}
