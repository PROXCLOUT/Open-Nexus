<?php

declare(strict_types=1);

namespace App\Situation;

use App\System\Settings;
use App\System\Settings\SettingsEngine;
use Doctrine\DBAL\Connection;

/**
 * Country and AS of an address from the LOCAL DB-IP Lite tables (CC BY 4.0, `nexus:geoip:update`). Nothing here talks to a third party: a lookup is one indexed
 * range query per table, and the result is only ever kept as country and AS, never as a place of a person.
 */
final class GeoIp
{
    public const ATTRIBUTION = 'IP-Geolokalisierung: DB-IP Lite (CC BY 4.0), Karte: Natural Earth';
    private const STATE = 'geoip.state';
    /** Older than this the data counts as outdated (the update is monthly) */
    private const OUTDATED_DAYS = 75;

    /** @var array<string, array{country: string|null, asn: int|null, asnName: string|null}> */
    private array $memo = [];

    public function __construct(private readonly Connection $db, private readonly Settings $settings, private readonly SettingsEngine $engine)
    {
    }

    /** 32 hex characters: the 16 bytes of the address, IPv4 mapped into `::ffff:0:0/96`; null for something that is not an address */
    public static function key(string $ip): ?string
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return null;
        }
        if (strlen($packed) === 4) {
            $packed = str_repeat("\0", 10)."\xff\xff".$packed;
        }

        return bin2hex($packed);
    }

    /** `ok`, `outdated` or `unavailable` (switched off or never loaded) */
    public function status(?\DateTimeImmutable $now = null): string
    {
        if ($this->engine->value('security', 'geoip.enabled') === false) {
            return 'unavailable';
        }
        $state = $this->state();
        if ($state === null || ($state['countryRows'] ?? 0) < 1) {
            return 'unavailable';
        }
        $age = (($now ?? new \DateTimeImmutable())->getTimestamp() - (new \DateTimeImmutable((string) $state['updatedAt']))->getTimestamp()) / 86400;

        return $age > self::OUTDATED_DAYS ? 'outdated' : 'ok';
    }

    /** @return array{version: string, updatedAt: string, countryRows: int, asnRows: int}|null */
    public function state(): ?array
    {
        $state = $this->settings->getJson(self::STATE);

        return is_array($state) && isset($state['version'], $state['updatedAt']) ? $state + ['countryRows' => 0, 'asnRows' => 0] : null;
    }

    public function remember(string $version, int $countryRows, int $asnRows): void
    {
        $this->settings->setJson(self::STATE, ['version' => $version, 'updatedAt' => gmdate('Y-m-d\TH:i:s\Z'), 'countryRows' => $countryRows, 'asnRows' => $asnRows]);
        $this->memo = [];
    }

    /** @return array{country: string|null, asn: int|null, asnName: string|null} all null when the address is unknown or the data is not there */
    public function lookup(string $ip): array
    {
        $none = ['country' => null, 'asn' => null, 'asnName' => null];
        if (isset($this->memo[$ip])) {
            return $this->memo[$ip];
        }
        $key = self::key($ip);
        if ($key === null || $this->status() === 'unavailable') {
            return $none;
        }
        $country = $this->db->fetchAssociative('SELECT country, end_key FROM geoip_country WHERE start_key <= ? ORDER BY start_key DESC LIMIT 1', [$key]);
        $asn = $this->db->fetchAssociative('SELECT asn, name, end_key FROM geoip_asn WHERE start_key <= ? ORDER BY start_key DESC LIMIT 1', [$key]);
        $code = $country !== false && $country['end_key'] >= $key && $country['country'] !== 'ZZ' ? (string) $country['country'] : null;
        $hit = $asn !== false && $asn['end_key'] >= $key && (int) $asn['asn'] > 0;

        return $this->memo[$ip] = ['country' => $code, 'asn' => $hit ? (int) $asn['asn'] : null, 'asnName' => $hit ? (string) $asn['name'] : null];
    }
}
