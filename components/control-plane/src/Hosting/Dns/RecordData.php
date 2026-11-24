<?php

declare(strict_types=1);

namespace App\Hosting\Dns;

use App\Api\Body;
use App\Api\ProblemException;
use App\Entity\DnsRecord;

/** Names, values and the data string of nexusd for each record type. The one place that validates a DNS record (`422 dns.record_invalid`). */
final class RecordData
{
    public const TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'SRV', 'CAA', 'NS'];
    private const HOST = '/^(?=.{1,253}$)([a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?\.)*[a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?$/';

    public static function invalid(string $field, string $reason): ProblemException
    {
        return new ProblemException(422, 'dns.record_invalid', ['field' => $field, 'reason' => $reason]);
    }

    /** `@`, a relative name or a full name inside the zone → the full name (lower case, no trailing dot) */
    public static function name(string $zone, string $input): string
    {
        $name = strtolower(rtrim(trim($input), '.'));
        if ($name === '' || $name === '@') {
            return $zone;
        }
        if ($name === $zone || str_ends_with($name, '.'.$zone)) {
            $full = $name;
        } elseif (!str_ends_with(trim($input), '.')) {
            $full = $name.'.'.$zone; // relative to the zone
        } else {
            throw self::invalid('name', 'outside_zone');
        }
        (preg_match(self::HOST, str_replace('*', 'x', $full)) === 1 && !str_contains(substr($full, 1), '*')) || throw self::invalid('name', 'hostname');

        return $full;
    }

    /** A target host: `@` = the zone, a relative name is made absolute, a full name keeps its dot-less form */
    public static function host(string $zone, string $input, string $field = 'value'): string
    {
        $host = strtolower(rtrim(trim($input), '.'));
        $host === '@' && $host = $zone;
        $host !== '' && !str_contains($host, '.') && $host !== $zone && $host = $host.'.'.$zone;
        preg_match(self::HOST, $host) === 1 || throw self::invalid($field, 'hostname');

        return $host;
    }

    /**
     * The validated fields of a record of a type from the body of the request: `value` (normalized), `priority`, `weight`, `port`.
     *
     * @return array{value: string, priority: int|null, weight: int|null, port: int|null}
     */
    public static function fields(string $zone, string $type, Body $b, ?array $current = null): array
    {
        $value = $b->has('value') ? $b->string('value', 1, 2048) : ($current['value'] ?? throw self::invalid('value', 'required'));
        $pick = static fn (string $k): ?int => $b->has($k) ? $b->optionalInt($k, 0, 65535) : ($current[$k] ?? null);
        [$priority, $weight, $port] = [$pick('priority'), $pick('weight'), $pick('port')];

        switch ($type) {
            case 'A':
                filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false || throw self::invalid('value', 'ipv4');
                break;
            case 'AAAA':
                filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false || throw self::invalid('value', 'ipv6');
                $value = strtolower($value);
                break;
            case 'CNAME':
            case 'NS':
                $value = self::host($zone, $value);
                break;
            case 'MX':
                $priority !== null || throw self::invalid('priority', 'required');
                $value = self::host($zone, $value);
                break;
            case 'SRV':
                ($priority !== null && $weight !== null && $port !== null && $port >= 1) || throw self::invalid($priority === null ? 'priority' : ($weight === null ? 'weight' : 'port'), 'required');
                $value = $value === '.' ? '.' : self::host($zone, $value);
                break;
            case 'TXT':
                preg_match('/[\x00-\x1f"\\\\]/', $value) === 1 && throw self::invalid('value', 'characters');
                break;
            case 'CAA':
                preg_match('/^(0|128) (issue|issuewild|iodef) "[^"\\\\\x00-\x1f]{0,255}"$/', $value) === 1 || throw self::invalid('value', 'caa');
                break;
            default:
                throw self::invalid('type', 'one of: '.implode(', ', self::TYPES));
        }
        in_array($type, ['MX', 'SRV'], true) || $priority = null;
        $type === 'SRV' || $weight = $port = null;

        return ['value' => $value, 'priority' => $priority, 'weight' => $weight, 'port' => $port];
    }

    /** The data string nexusd takes (`dns.record.set`): targets with trailing dot, TXT in quoted parts of at most 255 bytes */
    public static function data(DnsRecord|array $r): string
    {
        [$type, $value, $priority, $weight, $port] = $r instanceof DnsRecord
            ? [$r->getType(), $r->getValue(), $r->getPriority(), $r->getWeight(), $r->getPort()]
            : [$r['type'], $r['value'], $r['priority'] ?? null, $r['weight'] ?? null, $r['port'] ?? null];

        return match ($type) {
            'CNAME', 'NS' => $value.'.',
            'MX' => "{$priority} {$value}.",
            'SRV' => "{$priority} {$weight} {$port} ".($value === '.' ? '.' : $value.'.'),
            'TXT' => implode(' ', array_map(static fn (string $part) => '"'.$part.'"', str_split($value, 255) ?: [''])),
            default => $value,
        };
    }

    /** Inverse of `data()` for imports: from BIND rdata to the stored fields */
    public static function parse(string $zone, string $type, string $rdata): array
    {
        $rdata = trim($rdata);
        switch ($type) {
            case 'MX':
                preg_match('/^(\d+)\s+(\S+)$/', $rdata, $m) === 1 || throw self::invalid('value', 'mx');
                return ['value' => $m[2], 'priority' => (int) $m[1]];
            case 'SRV':
                preg_match('/^(\d+)\s+(\d+)\s+(\d+)\s+(\S+)$/', $rdata, $m) === 1 || throw self::invalid('value', 'srv');
                return ['value' => $m[4], 'priority' => (int) $m[1], 'weight' => (int) $m[2], 'port' => (int) $m[3]];
            case 'TXT':
                preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', $rdata, $parts);
                $text = $parts[1] !== [] ? implode('', array_map(static fn (string $p) => stripslashes($p), $parts[1])) : $rdata;

                return ['value' => $text];
            default:
                return ['value' => $rdata];
        }
    }
}
