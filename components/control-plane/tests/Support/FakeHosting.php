<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Nexusd\NexusdException;

/**
 * The hosting operations of the fake nexusd (platform cells, DNS, edge, mail, ingress, runtime, packages, files, terminal, SSH): minimal but stateful,
 * so that a test can read back what the control plane wrote. Arguments are already checked against `NexusdOps` by `FakeNexusd`.
 */
final class FakeHosting
{
    /** @var array<string, array<string, mixed>> role => platform cell */
    public array $platform = [];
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
            str_starts_with($op, 'dns.') => $this->dns($op, $args),
            str_starts_with($op, 'edge.') => $this->edge($op, $args),
            str_starts_with($op, 'files.') => $this->filesOp($op, $args),
            $op === 'terminal.open' => $this->terminal($args),
            str_starts_with($op, 'ssh.') => $this->ssh($op, $args),
            default => [], // other areas: empty result until they are implemented
        };
    }

    /** @return array<string, mixed> */
    private function platform(string $op, array $args): array
    {
        if ($op === 'platform.cell.ensure') {
            $existing = $this->platform[$args['role']] ?? null;
            $this->platform[$args['role']] = ['cell' => 'p-'.$args['role'], 'role' => $args['role'], 'version' => $args['version'], 'imageDigest' => $args['image']['digest'], 'state' => 'running', 'health' => 'ok', 'restarts' => 0, 'startedAt' => '2026-01-01T00:00:00Z'];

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
            default: // files.download.prepare
                isset($bucket[$path]) || throw new NexusdException('files.not_found', 404);

                return ['ticket' => $this->next('tk-'), 'size' => $bucket[$path]['size'], 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 60)];
        }
    }

    /** @return array<string, mixed> */
    private function terminal(array $args): array
    {
        $this->terminals[] = $args;

        return ['ticket' => $this->next('term-'), 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 60)];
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

    public function next(string $prefix): string
    {
        return $prefix.str_pad((string) ++$this->counter, 6, '0', STR_PAD_LEFT);
    }
}
