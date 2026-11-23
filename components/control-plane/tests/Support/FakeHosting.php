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

    public function next(string $prefix): string
    {
        return $prefix.str_pad((string) ++$this->counter, 6, '0', STR_PAD_LEFT);
    }
}
