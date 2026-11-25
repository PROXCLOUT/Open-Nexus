<?php

declare(strict_types=1);

namespace App\Console;

use App\Audit\Audit;
use App\Situation\GeoIp;
use App\Situation\GeoIpImporter;
use App\System\Settings;
use App\System\Settings\SettingsEngine;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Loads the monthly DB-IP Lite country and AS databases (https://db-ip.com/db/lite.php, licence CC BY 4.0: the attribution is shown in the situation centre)
 * into the local tables. This is the ONLY place that talks to db-ip.com; requests of the panel never look an address up elsewhere. A timer calls it daily:
 * it does nothing unless a new month has begun (or `--force`). Offline: `--country-file` and `--asn-file` import files you downloaded yourself.
 */
#[AsCommand('nexus:geoip:update', 'Load the monthly DB-IP Lite country and AS data (CC BY 4.0) into the local GeoIP tables')]
final readonly class GeoipUpdateCommand
{
    private const BASE = 'https://download.db-ip.com/free/';

    public function __construct(
        private GeoIp $geoip,
        private GeoIpImporter $importer,
        private SettingsEngine $settings,
        private Settings $store,
        private HttpClientInterface $http,
        private ClockInterface $clock,
        private Audit $audit,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Month to load (YYYY-MM); default: this month, else the previous one')] ?string $month = null,
        #[Option(description: 'Load even if this month is already loaded')] bool $force = false,
        #[Option(description: 'Country CSV (optionally .gz) from disk instead of the download')] ?string $countryFile = null,
        #[Option(description: 'AS CSV (optionally .gz) from disk instead of the download')] ?string $asnFile = null,
    ): int {
        if ($this->settings->value('security', 'geoip.enabled') === false) {
            $io->writeln('geoip=disabled');

            return 0;
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $offline = $countryFile !== null || $asnFile !== null;
        if ($offline && ($countryFile === null || $asnFile === null)) {
            $io->error('--country-file and --asn-file go together');

            return 2;
        }
        $state = $this->geoip->state();
        if (!$offline && !$force && $this->settings->value('security', 'geoip.updateMonthly') === false) {
            $io->writeln('geoip=updates-off');

            return 0;
        }
        if ($month !== null && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            $io->error('--month must look like 2026-11');

            return 2;
        }
        $candidates = $month !== null ? [$month] : [$now->format('Y-m'), $now->modify('first day of last month')->format('Y-m')];
        if (!$offline && !$force && $state !== null && in_array((string) $state['version'], $candidates, true) && $state['version'] === $candidates[0]) {
            $io->writeln('geoip=current version='.$state['version']);

            return 0;
        }

        if (!$offline && !$force) { // a timer calls this often: ask db-ip.com at most twice a day
            $last = (int) $this->store->get('geoip.lastAttempt', '0');
            if ($now->getTimestamp() - $last < 43200) {
                $io->writeln('geoip=waiting');

                return 0;
            }
        }
        $offline || $this->store->set('geoip.lastAttempt', (string) $now->getTimestamp());
        $tmp = [];
        try {
            if ($offline) {
                $version = $month ?? $now->format('Y-m');
                [$country, $asn] = [(string) $countryFile, (string) $asnFile];
            } else {
                $version = null;
                foreach ($candidates as $candidate) {
                    $country = $this->download(self::BASE."dbip-country-lite-{$candidate}.csv.gz", $tmp);
                    $asn = $country === null ? null : $this->download(self::BASE."dbip-asn-lite-{$candidate}.csv.gz", $tmp);
                    if ($country !== null && $asn !== null) {
                        $version = $candidate;
                        break;
                    }
                }
                if ($version === null) {
                    $io->error('db-ip.com has no file for '.implode(' / ', $candidates).' (yet)');

                    return 1;
                }
            }
            $result = $this->importer->import($country, $asn, $version);
        } catch (\Throwable $e) {
            $io->error('geoip import failed: '.$e->getMessage());

            return 1;
        } finally {
            array_map('unlink', array_filter($tmp, 'is_file'));
        }
        $this->audit->log('security.geoip.updated', ['category' => 'system', 'actor' => ['type' => 'system', 'id' => 'geoip'], 'metadata' => ['version' => $version, 'countryRows' => $result['countryRows'], 'asnRows' => $result['asnRows']]]);
        $io->writeln(sprintf('geoip=updated version=%s country=%d asn=%d', $version, $result['countryRows'], $result['asnRows']));

        return 0;
    }

    /** @param list<string> $tmp files to clean up @return string|null the local file, null when the server has none */
    private function download(string $url, array &$tmp): ?string
    {
        $file = tempnam(sys_get_temp_dir(), 'nexus-geoip-');
        $tmp[] = $file;
        $response = $this->http->request('GET', $url, ['timeout' => 30, 'max_duration' => 900]);
        if ($response->getStatusCode() !== 200) {
            return null;
        }
        $out = fopen($file, 'wb') ?: throw new \RuntimeException('Cannot write '.$file);
        try {
            foreach ($this->http->stream($response) as $chunk) {
                fwrite($out, $chunk->getContent());
            }
        } finally {
            fclose($out);
        }

        return $file;
    }
}
