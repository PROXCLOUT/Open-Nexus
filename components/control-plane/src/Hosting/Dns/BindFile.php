<?php

declare(strict_types=1);

namespace App\Hosting\Dns;

use App\Api\ProblemException;
use App\Entity\DnsRecord;
use App\Entity\DnsZone;

/** BIND zone files: import (A, AAAA, CNAME, MX, TXT, SRV, CAA, NS; SOA and the NS of the apex are ignored) and export. */
final class BindFile
{
    /**
     * @return list<array{name: string, type: string, ttl: int|null, value: string, priority?: int|null, weight?: int|null, port?: int|null}>
     *
     * @throws ProblemException 422 dns.import_invalid (`params.line`)
     */
    public static function parse(string $zone, string $text): array
    {
        $origin = $zone;
        $ttl = null;
        $owner = $zone;
        $out = [];
        foreach (self::logicalLines($text) as [$number, $line, $indented]) {
            $words = self::words($line);
            if ($words === []) {
                continue;
            }
            if ($words[0] === '$ORIGIN' && isset($words[1])) {
                $origin = strtolower(rtrim($words[1], '.'));
                continue;
            }
            if ($words[0] === '$TTL' && isset($words[1])) {
                $ttl = self::ttl($words[1]) ?? throw self::line($number);
                continue;
            }
            if (str_starts_with($words[0], '$')) {
                throw self::line($number);
            }
            if (!$indented) {
                $name = array_shift($words);
                $owner = $name === '@' ? $origin : (str_ends_with($name, '.') ? strtolower(rtrim($name, '.')) : strtolower($name).'.'.$origin);
            }
            $recordTtl = $ttl;
            while ($words !== [] && (self::ttl($words[0]) !== null || strtoupper($words[0]) === 'IN')) {
                strtoupper($words[0]) === 'IN' || $recordTtl = self::ttl($words[0]);
                array_shift($words);
            }
            $type = strtoupper((string) array_shift($words));
            if ($type === 'SOA' || $type === 'NS' && $owner === $zone) {
                continue;
            }
            in_array($type, RecordData::TYPES, true) || throw self::line($number);
            $owner === $zone || str_ends_with($owner, '.'.$zone) || throw self::line($number);
            try {
                $fields = RecordData::parse($zone, $type, implode(' ', $words));
                if (in_array($type, ['CNAME', 'NS', 'MX', 'SRV'], true)) {
                    $v = $fields['value'];
                    $fields['value'] = $v === '@' ? $origin : (str_ends_with($v, '.') ? strtolower(rtrim($v, '.')) : strtolower($v).'.'.$origin);
                }
                $out[] = ['name' => $owner, 'type' => $type, 'ttl' => $recordTtl] + $fields;
            } catch (ProblemException) {
                throw self::line($number);
            }
        }

        return $out;
    }

    /** @param list<DnsRecord> $records */
    public static function export(DnsZone $zone, array $records, string $contact): string
    {
        $domain = $zone->getDomain();
        $lines = ["; zone {$domain}", "\$ORIGIN {$domain}.", '$TTL 3600', sprintf('@ IN SOA %s. %s. %d 7200 3600 1209600 3600', $zone->getNameservers()[0] ?? 'ns1.'.$domain, $contact, $zone->getSerial() ?? 1)];
        foreach ($records as $r) {
            $lines[] = sprintf('%s. %d IN %s %s', $r->getName(), $r->getTtl(), $r->getType(), RecordData::data($r));
        }

        return implode("\n", $lines)."\n";
    }

    /** @return list<array{int, string, bool}> number, text without comment and continuation lines, owner left blank */
    private static function logicalLines(string $text): array
    {
        $out = [];
        $buffer = '';
        $start = 0;
        $depth = 0;
        foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $i => $raw) {
            $line = self::stripComment($raw);
            if ($depth === 0) {
                $buffer = '';
                $start = $i + 1;
            }
            $depth += substr_count($line, '(') - substr_count($line, ')');
            $buffer .= ($buffer === '' ? '' : ' ').str_replace(['(', ')'], ' ', $line);
            if ($depth <= 0) {
                $out[] = [$start, $buffer, $buffer !== '' && ($buffer[0] === ' ' || $buffer[0] === "\t")];
                $depth = 0;
            }
        }

        return $out;
    }

    private static function stripComment(string $line): string
    {
        $inQuote = false;
        for ($i = 0, $n = strlen($line); $i < $n; ++$i) {
            if ($line[$i] === '\\') {
                ++$i;
            } elseif ($line[$i] === '"') {
                $inQuote = !$inQuote;
            } elseif ($line[$i] === ';' && !$inQuote) {
                return rtrim(substr($line, 0, $i));
            }
        }

        return rtrim($line);
    }

    /** @return list<string> words; a quoted string stays one word (with quotes) */
    private static function words(string $line): array
    {
        preg_match_all('/"(?:[^"\\\\]|\\\\.)*"|\S+/', $line, $m);

        return $m[0];
    }

    private static function ttl(string $word): ?int
    {
        if (preg_match('/^(\d+)([smhdw]?)$/i', $word, $m) !== 1) {
            return null;
        }

        return (int) $m[1] * ['' => 1, 's' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400, 'w' => 604800][strtolower($m[2])];
    }

    private static function line(int $number): ProblemException
    {
        return new ProblemException(422, 'dns.import_invalid', ['line' => $number]);
    }
}
