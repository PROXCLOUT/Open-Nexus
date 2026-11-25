<?php

declare(strict_types=1);

namespace App\Situation;

use Doctrine\DBAL\Connection;

/**
 * Loads the DB-IP Lite CSV files (country: `start,end,CC`; AS: `start,end,asn,"organisation"`; optionally gzip) into the local tables in one transaction:
 * the old data stays until the new data is complete. Unknown or malformed lines are skipped, never fatal. The importer reads files only; the download
 * is the job of `nexus:geoip:update`.
 */
final readonly class GeoIpImporter
{
    private const BATCH = 200;

    public function __construct(private Connection $db, private GeoIp $geoip)
    {
    }

    /**
     * @return array{countryRows: int, asnRows: int}
     *
     * @throws \RuntimeException when a file cannot be read or holds no valid line
     */
    public function import(string $countryFile, string $asnFile, string $version): array
    {
        $this->db->beginTransaction();
        try {
            $this->db->executeStatement('DELETE FROM geoip_country');
            $this->db->executeStatement('DELETE FROM geoip_asn');
            $countries = $this->load($countryFile, 'geoip_country', ['start_key', 'end_key', 'country'], static function (array $c): ?array {
                return isset($c[2]) && preg_match('/^[A-Z]{2}$/', $c[2]) === 1 ? [$c[2]] : null;
            });
            $asns = $this->load($asnFile, 'geoip_asn', ['start_key', 'end_key', 'asn', 'name'], static function (array $c): ?array {
                return isset($c[2]) && ctype_digit($c[2]) && (int) $c[2] < 4294967296 ? [(int) $c[2], mb_substr((string) ($c[3] ?? ''), 0, 200)] : null;
            });
            $countries > 0 || throw new \RuntimeException('The country file holds no valid line');
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $this->geoip->remember($version, $countries, $asns);

        return ['countryRows' => $countries, 'asnRows' => $asns];
    }

    /**
     * @param list<string>                                  $columns
     * @param \Closure(array<int, string>): (list<mixed>|null) $extra values after the two keys, null = skip the line
     */
    private function load(string $file, string $table, array $columns, \Closure $extra): int
    {
        $handle = @gzopen($file, 'rb') ?: throw new \RuntimeException("Cannot read {$file}");
        $rows = 0;
        $batch = [];
        $last = null;
        try {
            while (($line = gzgets($handle)) !== false) {
                $c = str_getcsv(trim($line), ',', '"', '');
                $start = isset($c[0]) ? GeoIp::key($c[0]) : null;
                $end = isset($c[1]) ? GeoIp::key($c[1]) : null;
                $values = $start === null || $end === null || $start > $end || $start === $last ? null : $extra($c);
                if ($values === null) {
                    continue;
                }
                $last = $start;
                $batch[] = [$start, $end, ...$values];
                if (count($batch) >= self::BATCH) {
                    $rows += $this->flush($table, $columns, $batch);
                    $batch = [];
                }
            }
            $rows += $this->flush($table, $columns, $batch);
        } finally {
            gzclose($handle);
        }

        return $rows;
    }

    /** @param list<string> $columns @param list<list<mixed>> $batch */
    private function flush(string $table, array $columns, array $batch): int
    {
        if ($batch === []) {
            return 0;
        }
        $group = '('.implode(',', array_fill(0, count($columns), '?')).')';
        $this->db->executeStatement(
            'INSERT INTO '.$table.' ('.implode(',', $columns).') VALUES '.implode(',', array_fill(0, count($batch), $group)),
            array_merge(...$batch),
        );

        return count($batch);
    }
}
