<?php

declare(strict_types=1);

namespace App\Tests\Situation;

use App\Entity\Backup;
use App\Entity\Domain;
use App\Entity\Evidence;
use App\Entity\IpsDecision;
use App\Entity\LoginEvent;
use App\Entity\WafEvent;
use App\Situation\GeoIp;
use App\Situation\GeoIpImporter;
use App\Tests\SecurityOps\SecurityOpsTestCase;
use App\Tests\Support\FakeExportReader;

/** The situation centre: GeoIP data, threat map, origin and address details, anomalies, live stream, situation report, downloads, public branding. */
final class SituationTest extends SecurityOpsTestCase
{
    private const DE = '198.51.100.7';   // DE, AS64500 (fixture)
    private const NL = '203.0.113.9';    // NL, AS64501
    private const US = '192.0.2.44';     // US, AS64502

    private function importGeoip(): void
    {
        $dir = dirname(__DIR__).'/fixtures/geoip';
        $result = static::getContainer()->get(GeoIpImporter::class)->import($dir.'/country.csv', $dir.'/asn.csv', '2026-11');
        self::assertSame(['countryRows' => 4, 'asnRows' => 3], $result, 'the malformed line is skipped');
    }

    private function waf(Domain $domain, string $ip, int $count, string $action = 'blocked', int $ts = 0, string $category = 'sqli', int $rule = 942100): void
    {
        $env = $this->managed($domain->getEnvironment());
        for ($i = 0; $i < $count; ++$i) {
            $this->em->persist(new WafEvent($ts ?: time() - 60 - $i, $domain->getId(), $env->getId(), $env->subscriptionId(), $env->customerId(), $env->projectId(), $rule, 'waf.rule.'.$rule.'.title', 'critical', $category, $action, '/login', 'POST', 403, $ip, null));
        }
        $this->em->flush();
    }

    // ---- GeoIP ----

    public function testGeoIpIsLocalAndAnswersFromTheImportedRanges(): void
    {
        $geo = static::getContainer()->get(GeoIp::class);
        self::assertSame('unavailable', $geo->status(), 'nothing loaded yet');
        self::assertSame(['country' => null, 'asn' => null, 'asnName' => null], $geo->lookup(self::DE));
        $this->importGeoip();
        self::assertSame('ok', $geo->status());
        self::assertSame(['country' => 'DE', 'asn' => 64500, 'asnName' => 'Example Hosting GmbH'], $geo->lookup(self::DE));
        self::assertSame('Example Carrier, Inc.', $geo->lookup(self::US)['asnName'], 'quoted CSV fields');
        self::assertSame('FR', $geo->lookup('2001:db8::1')['country'], 'IPv6');
        self::assertNull($geo->lookup('8.8.8.8')['country'], 'unknown address');
        self::assertNull($geo->lookup('not-an-ip')['country']);
        self::assertSame('2026-11', $geo->state()['version']);
        $this->settings()->setJson('geoip.state', ['version' => '2025-01', 'updatedAt' => '2025-01-02T00:00:00Z', 'countryRows' => 4, 'asnRows' => 3]);
        self::assertSame('outdated', $geo->status());
    }

    // ---- threat map ----

    public function testThreatMapAggregatesRealEventsByCountryAndAsWithoutAddresses(): void
    {
        $this->importGeoip();
        $this->waf($this->domain, self::DE, 12);
        $this->waf($this->domain, self::NL, 6, 'detected');
        $this->waf($this->foreignDomain, self::US, 7);
        $this->em->persist(new LoginEvent(null, 'failed', 'password', self::NL, [], null, 'bad_password'));
        $this->em->persist(new IpsDecision(self::DE.'/32', 'local', 'http-probing', 'Scanner', null, new \DateTimeImmutable('+1 hour'), null, null, 'crowdsec'));
        $this->em->flush();

        $map = $this->api('GET', '/security/threat-map?range=24h', $this->operator);
        self::assertSame(200, $this->statusCode(), json_encode($map));
        self::assertSame('ok', $map['geoip']);
        self::assertSame(19, $map['totals']['blocked']);
        self::assertSame(6, $map['totals']['detected']);
        self::assertSame(1, $map['totals']['bans']);
        self::assertSame(1, $map['totals']['loginFailures']);
        $origins = array_column($map['origins'], null, 'id');
        foreach (['DE-AS64500', 'NL-AS64501', 'US-AS64502'] as $id) {
            self::assertArrayHasKey($id, $origins);
        }
        self::assertSame(13, $origins['DE-AS64500']['requests'], '12 hits and 1 ban');
        self::assertSame(12, $origins['DE-AS64500']['blocked']);
        self::assertSame(1, $origins['DE-AS64500']['bans']);
        self::assertSame('Example Hosting GmbH', $origins['DE-AS64500']['asnName']);
        self::assertEqualsWithDelta(51.2, $origins['DE-AS64500']['lat'], 0.01);
        self::assertSame('942100', $origins['DE-AS64500']['topRules'][0]['ruleId']);
        self::assertGreaterThan(0, count($map['flows']));
        self::assertContains('www.demo-site.test', array_column($map['targets'], 'label'));
        self::assertStringContainsString('DB-IP Lite', $map['attribution']);
        self::assertStringNotContainsString(self::DE, json_encode($map), 'the map carries no address');
        self::assertStringNotContainsString(self::US, json_encode($map));
        self::assertNotEmpty($map['recent']);

        $filtered = $this->api('GET', '/security/threat-map?kinds=ips', $this->operator);
        self::assertSame(0, $filtered['totals']['blocked']);
        self::assertSame(1, $filtered['totals']['bans']);
        $this->api('GET', '/security/threat-map?kinds=nonsense', $this->operator);
        self::assertSame(422, $this->statusCode());
        $this->api('GET', '/security/threat-map?range=1y', $this->operator);
        self::assertSame(422, $this->statusCode());
    }

    public function testWithoutGeoIpDataTheMapKeepsItsCountersAndTargets(): void
    {
        $this->waf($this->domain, self::DE, 3);
        $map = $this->api('GET', '/security/threat-map', $this->operator);
        self::assertSame('unavailable', $map['geoip']);
        self::assertSame([], $map['origins']);
        self::assertSame(3, $map['totals']['blocked']);
        self::assertSame(3, $map['targets'][0]['blocked']);
    }

    public function testCustomersSeeOnlyTheirOwnTargetsAndSmallGroupsFallTogether(): void
    {
        $this->importGeoip();
        $this->waf($this->domain, self::DE, 8);
        $this->waf($this->domain, self::NL, 2); // below minGroupSize 5
        $this->waf($this->foreignDomain, self::US, 9);
        $this->em->persist(new IpsDecision(self::DE.'/32', 'local', null, null, null, new \DateTimeImmutable('+1 hour')));
        $this->em->persist(new LoginEvent(null, 'failed', 'password', self::US, [], null, null));
        $this->em->flush();

        $map = $this->api('GET', '/security/threat-map', $this->owner);
        self::assertSame(200, $this->statusCode());
        self::assertSame(10, $map['totals']['blocked'], 'only their own domain');
        self::assertSame(0, $map['totals']['bans'], 'bans and sign-in failures are operator data');
        self::assertSame(0, $map['totals']['loginFailures']);
        self::assertSame(['www.demo-site.test'], array_column($map['targets'], 'label'));
        $ids = array_column($map['origins'], 'id');
        self::assertContains('DE-AS64500', $ids);
        self::assertContains('XX', $ids, 'the small NL group is merged');
        self::assertNotContains('NL-AS64501', $ids);
        self::assertNotContains('US-AS64502', $ids);
        $xx = array_column($map['origins'], null, 'id')['XX'];
        self::assertSame(2, $xx['requests']);
    }

    public function testOriginDetailMasksAddressesAndUnmaskNeedsReasonReauthAndAudit(): void
    {
        $this->importGeoip();
        $this->waf($this->domain, self::DE, 6);
        $this->waf($this->domain, '198.51.100.99', 2);

        $d = $this->api('GET', '/security/threat-map/origins/DE-AS64500', $this->operator);
        self::assertSame(200, $this->statusCode(), json_encode($d));
        self::assertSame(8, $d['origin']['requests']);
        self::assertSame('198.51.100.0/24', $d['topIps'][0]['ip']);
        self::assertTrue($d['topIps'][0]['masked']);
        self::assertSame(8, $d['topIps'][0]['count'], 'both addresses fall into the /24');
        self::assertSame('Example Hosting GmbH', $d['asns'][0]['name']);
        $country = $this->api('GET', '/security/threat-map/origins/DE', $this->operator);
        self::assertSame(8, $country['origin']['requests'], 'a country alone takes in all its AS');

        $this->api('GET', '/security/threat-map/origins/NL-AS64501', $this->operator);
        self::assertSame(404, $this->statusCode());
        $this->api('GET', '/security/threat-map/origins/not-an-origin', $this->operator);
        self::assertSame(404, $this->statusCode());

        $this->api('GET', '/security/threat-map/origins/DE-AS64500?unmask=true', $this->operator);
        self::assertProblem(422, 'security.ip_reason_required');
        $this->api('GET', '/security/threat-map/origins/DE-AS64500?unmask=true&reason=Pruefung+eines+Angriffs', $this->operator);
        self::assertProblem(403, 'auth.reauth_required');
        $open = $this->withReauth('/security/threat-map/origins/DE-AS64500?unmask=true&reason=Pruefung+eines+Angriffs', $this->operator);
        self::assertSame(200, $this->statusCode(), json_encode($open));
        self::assertSame(self::DE, $open['topIps'][0]['ip']);
        self::assertFalse($open['topIps'][0]['masked']);
        self::assertContains('security.ip.unmasked', array_column($this->items('/system/audit?action=security.ip.unmasked', $this->operator), 'action'));

        $this->api('GET', '/security/threat-map/origins/DE-AS64500?unmask=true&reason=neugierig+sein', $this->owner);
        self::assertSame(403, $this->statusCode(), 'customers never unmask');
        $mine = $this->api('GET', '/security/threat-map/origins/DE-AS64500', $this->owner);
        self::assertSame('198.51.100.0/24', $mine['topIps'][0]['ip']);
    }

    public function testIpDetailIsForOperatorsWithReasonAndFreshProofAndAudited(): void
    {
        $this->importGeoip();
        $this->waf($this->domain, self::DE, 3, 'blocked', 0, 'scanner');
        $this->em->persist(new IpsDecision(self::DE, 'local', 'http-probing', 'Scanner', null, new \DateTimeImmutable('+1 hour'), 'DE', 64500));
        for ($i = 0; $i < 5; ++$i) {
            $this->em->persist(new LoginEvent(null, 'failed', 'password', self::DE, [], null, null));
        }
        $this->em->flush();

        $this->withReauth('/security/ip/'.self::DE.'?reason=Pruefung+eines+Angriffs', $this->owner);
        self::assertSame(403, $this->statusCode(), 'customers have no address view');
        $this->api('GET', '/security/ip/'.self::DE.'?reason=Pruefung+eines+Angriffs', $this->operator);
        self::assertProblem(403, 'auth.reauth_required');
        $this->withReauth('/security/ip/'.self::DE, $this->operator);
        self::assertProblem(422, 'security.ip_reason_required');
        $this->withReauth('/security/ip/999.1.1.1?reason=Pruefung+eines+Angriffs', $this->operator);
        self::assertSame(422, $this->statusCode());

        $ip = $this->withReauth('/security/ip/'.self::DE.'?reason=Pruefung+eines+Angriffs&range=7d', $this->operator);
        self::assertSame(200, $this->statusCode(), json_encode($ip));
        self::assertSame(['DE', 64500], [$ip['country'], $ip['asn']]);
        self::assertCount(3, $ip['wafHits']);
        self::assertSame(self::DE, $ip['wafHits'][0]['ip']);
        self::assertCount(1, $ip['bans']);
        self::assertSame(5, $ip['loginFailures']);
        self::assertSame('brute_force', $ip['classification']);
        $actions = array_column($ip['actions'], null, 'id');
        self::assertFalse($actions['ban']['available']);
        self::assertTrue($actions['unban']['available']);
        self::assertSame('deleteIpsDecision', $actions['unban']['operationId']);
        self::assertContains('security.ip.viewed', array_column($this->items('/system/audit?action=security.ip.viewed', $this->operator), 'action'));
    }

    // ---- anomalies ----

    public function testAnomaliesCompareTheHourlyCountWithTheMedianOfTheLastSevenDays(): void
    {
        $this->importGeoip();
        $hour = intdiv(time(), 3600) * 3600;
        // baseline: a few events per day before the period, plenty in one hour now
        for ($d = 2; $d <= 6; ++$d) {
            $this->waf($this->domain, self::NL, 1, 'blocked', $hour - $d * 86400 - 3 * 3600);
        }
        $this->waf($this->domain, self::DE, 40, 'blocked', $hour - 1800);

        $list = $this->api('GET', '/security/anomalies?range=24h', $this->operator);
        self::assertSame(200, $this->statusCode(), json_encode($list));
        $byKind = [];
        foreach ($list['items'] as $a) {
            $byKind[$a['kind']][] = $a;
        }
        self::assertArrayHasKey('traffic_spike', $byKind);
        $spike = $byKind['traffic_spike'][0];
        self::assertSame(40.0, (float) $spike['value']);
        self::assertSame(0.0, (float) $spike['baseline'], 'median of a quiet week');
        self::assertSame('critical', $spike['severity']);
        self::assertSame(['domain', $this->domain->getId()], [$spike['target']['type'], $spike['target']['id']]);
        self::assertSame('security.anomaly.explain.traffic_spike', $spike['explanationKey']['key']);
        self::assertNull($spike['explanation']);
        self::assertArrayHasKey('new_origin', $byKind, 'DE had no events in the week before');
        self::assertSame('DE', $byKind['new_origin'][0]['target']['id']);

        $only = $this->api('GET', '/security/anomalies?kind=new_origin', $this->operator);
        self::assertSame(['new_origin'], array_values(array_unique(array_column($only['items'], 'kind'))));
        $this->api('GET', '/security/anomalies?kind=bogus', $this->operator);
        self::assertSame(422, $this->statusCode());
        $none = $this->api('GET', '/security/anomalies', $this->other);
        self::assertSame(0, $none['total'], 'a customer sees only anomalies of their own targets');
    }

    // ---- live ----

    public function testLiveStreamSendsEventsHeartbeatAndEndsAndLimitsConnections(): void
    {
        $this->importGeoip();
        $this->waf($this->domain, self::DE, 30, 'blocked', time() - 2);
        $this->api('GET', '/security/live?lastEventId='.sprintf('%010d-0', time() - 30), $this->operator);
        self::assertSame(200, $this->statusCode());
        self::assertStringStartsWith('text/event-stream', $this->client->getResponse()->headers->get('Content-Type'));
        $body = $this->client->getInternalResponse()->getContent();
        self::assertStringContainsString("event: waf.blocked\n", $body);
        self::assertStringContainsString("event: summary\n", $body, 'equal events within 5 s are folded');
        self::assertStringContainsString("event: end\n", $body);
        self::assertMatchesRegularExpression('/^id: \d{10}-[0-9A-Z]+$/m', $body);
        self::assertStringContainsString(self::DE, $body, 'operators get the address of the origin');
        preg_match('/event: waf.blocked\ndata: (.+)\n/', $body, $m);
        $event = json_decode($m[1], true);
        self::assertSame('DE', $event['origin']['country']);
        self::assertSame('www.demo-site.test', $event['target']['label']);
        self::assertLessThanOrEqual(10, substr_count($body, "event: waf.blocked\n") + substr_count($body, "event: waf.detected\n"));

        // a customer never sees an address, nor events of other customers
        $this->waf($this->foreignDomain, self::US, 2, 'blocked', time() - 2);
        $this->api('GET', '/security/live?lastEventId='.sprintf('%010d-0', time() - 30), $this->owner);
        $own = $this->client->getInternalResponse()->getContent();
        self::assertStringNotContainsString(self::DE, $own);
        self::assertStringNotContainsString('fremd-site', $own);
        self::assertStringContainsString('demo-site', $own);

        // too old to replay: one summary with `gap`
        $this->api('GET', '/security/live?lastEventId='.sprintf('%010d-0', time() - 7200), $this->operator);
        self::assertStringContainsString('"gap":true', $this->client->getInternalResponse()->getContent());

        $this->api('GET', '/security/live?minSeverity=loud', $this->operator);
        self::assertSame(422, $this->statusCode());
        $db = static::getContainer()->get(\Doctrine\DBAL\Connection::class);
        foreach (['a', 'b', 'c'] as $id) {
            $db->insert('metric_live_connections', ['id' => 'sec-'.$id, 'user_id' => 'sec:'.$this->operator->getId(), 'touched_at' => time()]);
        }
        $this->api('GET', '/security/live', $this->operator);
        self::assertProblem(429, 'security.live_limit');
    }

    // ---- situation report ----

    public function testSituationReportFallsBackToRulesAndHonoursSettingsCacheAndRefreshLimit(): void
    {
        $this->importGeoip();
        $this->waf($this->domain, self::DE, 14);
        $this->api('POST', '/security/situation-report', $this->operator, ['range' => '24h']);
        self::assertProblem(409, 'security.situation_report_disabled');

        $this->settings()->setJson('settings.security', ['version' => 1, 'situationReport' => ['enabled' => true, 'cacheMinutes' => 15]]);
        $report = $this->api('POST', '/security/situation-report', $this->operator, ['range' => '24h']);
        self::assertSame(200, $this->statusCode(), json_encode($report));
        self::assertSame('rules', $report['model']['id'], 'no model assigned: the rule-based report');
        self::assertSame('aggregated_only', $report['dataNote']);
        self::assertFalse($report['cached']);
        self::assertStringContainsString('14', $report['summary']);
        self::assertStringContainsString('DE-AS64500', $report['summary']);
        self::assertNotEmpty($report['highlights']);
        self::assertNotEmpty($report['highlights'][0]['evidence'][0]['ref']);
        self::assertStringNotContainsString(self::DE, json_encode($report));

        $again = $this->api('POST', '/security/situation-report', $this->operator, ['range' => '24h']);
        self::assertTrue($again['cached']);
        $this->api('POST', '/security/situation-report', $this->operator, ['range' => '24h', 'refresh' => true]);
        self::assertSame(200, $this->statusCode());
        $this->api('POST', '/security/situation-report', $this->operator, ['range' => '24h', 'refresh' => true]);
        self::assertProblem(429, 'security.situation_report_refresh_limit');
        $this->api('POST', '/security/situation-report', $this->operator, ['range' => '3d']);
        self::assertSame(422, $this->statusCode());
        self::assertContains('security.situation_report.created', array_column($this->items('/system/audit?action=security.situation_report.created', $this->operator), 'action'));
    }

    // ---- branding ----

    public function testPublicBrandingWithoutSignInOnlyPublicFields(): void
    {
        $branding = $this->rawApi('GET', '/branding');
        self::assertSame(200, $this->statusCode(), json_encode($branding));
        self::assertSame('OpenNexus', $branding['productName']);
        self::assertSame('de', $branding['defaultLocale']);
        self::assertFalse($branding['selfServiceSignup'], 'signup is not offered while its operations answer 501');
        self::assertNull($branding['logoUrl']);
        $this->api('PATCH', '/system/settings/general', $this->operator, ['version' => 0, 'changes' => ['branding' => ['productName' => 'Nordhost', 'accentColor' => '#336699', 'logoUrl' => 'https://cdn.example.org/logo.svg', 'supportContact' => ['email' => 'hilfe@nordhost.example']], 'panelHostname' => 'panel.nordhost.example']]);
        $after = $this->rawApi('GET', '/branding');
        self::assertSame(['Nordhost', '#336699', 'https://cdn.example.org/logo.svg', 'hilfe@nordhost.example'], [$after['productName'], $after['accentColor'], $after['logoUrl'], $after['supportContact']['email']]);
        self::assertStringNotContainsString('panel.nordhost.example', json_encode($after), 'no internal value');
        self::assertSame(['productName', 'logoUrl', 'accentColor', 'supportContact', 'imprintUrl', 'privacyUrl', 'termsUrl', 'defaultLocale', 'selfServiceSignup'], array_keys($after));
    }

    // ---- downloads ----

    private function backup(?int $size = 2048, bool $ready = true): Backup
    {
        $backup = new Backup($this->managed($this->environment), 'vor Update', 'manual');
        $ready && $backup->markReady('snap-1', $size);
        $this->em->persist($backup);
        $this->em->flush();

        return $backup;
    }

    public function testBackupDownloadIsAOneTimeSizeCappedStreamForThePersonWhoAsked(): void
    {
        $backup = $this->backup();
        $this->api('POST', "/backups/{$backup->getId()}/download", $this->owner, headers: []);
        self::assertSame(200, $this->statusCode());
        $link = json_decode($this->client->getResponse()->getContent(), true);
        self::assertSame(2048, $link['sizeBytes']);
        self::assertSame(str_repeat('a', 64), $link['sha256']);
        self::assertStringStartsWith('/api/v1/downloads/', $link['url']);
        self::assertContains('backup.downloaded', array_column($this->items('/system/audit?action=backup.downloaded', $this->operator), 'action'));

        $this->api('GET', substr($link['url'], 7), $this->other);
        self::assertProblem(404, 'download.expired', 'another person');
        $this->client->request('GET', $link['url'], server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->login($this->owner)]);
        self::assertSame(200, $this->statusCode());
        $response = $this->client->getResponse();
        self::assertSame('application/gzip', $response->headers->get('Content-Type'));
        self::assertSame(str_repeat('a', 64), $response->headers->get('X-Nexus-Sha256'));
        self::assertSame('2048', $response->headers->get('Content-Length'));
        self::assertStringContainsString('attachment; filename="backup-', $response->headers->get('Content-Disposition'));
        self::assertSame(2048, strlen($this->client->getInternalResponse()->getContent()));
        self::assertSame('tt-exp-1', static::getContainer()->get(FakeExportReader::class)->reads[0]['token'], 'the transfer token reaches nexusd, not the browser');

        $this->client->request('GET', $link['url'], server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->login($this->owner)]);
        self::assertProblem(404, 'download.expired', 'once');
    }

    public function testBackupDownloadRules(): void
    {
        $this->asSupport($this->operator);
        $this->api('POST', "/backups/{$this->backup(null, false)->getId()}/download", $this->owner);
        self::assertProblem(409, 'backup.not_ready');
        $this->api('POST', "/backups/{$this->backup(2048)->getId()}/download", $this->other);
        self::assertSame(404, $this->statusCode(), 'a foreign backup');
        $this->settings()->setJson('settings.backups', ['version' => 1, 'downloadLimitMB' => 1]);
        $big = $this->backup(5 * 1048576);
        $this->api('POST', "/backups/{$big->getId()}/download", $this->owner);
        self::assertProblem(413, 'download.too_large');
        // the operator needs a support grant for customer content
        $this->api('POST', "/backups/{$this->backup(2048)->getId()}/download", $this->operator);
        self::assertProblem(403, 'support.access_required');

        // a node that cannot serve the export
        $this->settings()->setJson('settings.backups', ['version' => 2, 'downloadLimitMB' => 10]);
        $ok = $this->backup(2048);
        static::getContainer()->get(FakeExportReader::class)->down = true;
        $this->api('POST', "/backups/{$ok->getId()}/download", $this->owner);
        $link = json_decode($this->client->getResponse()->getContent(), true);
        $this->client->request('GET', $link['url'], server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->login($this->owner)]);
        self::assertProblem(502, 'download.unavailable');
    }

    public function testEvidenceDownloadCarriesTheIntegrityHashAndOnlyFilesystemSnapshots(): void
    {
        $node = $this->local->getId();
        $snapshot = new Evidence('q1', 'filesystem_snapshot', $node, $this->environment->cellId(), 'sha256:ref', null, null, null, 'evi-snap-1', 4096);
        $memory = new Evidence('q1', 'memory_dump', $node, $this->environment->cellId(), 'sha256:ref2', null, null, null, 'evi-mem-1', 4096);
        $this->em->persist($snapshot);
        $this->em->persist($memory);
        $this->em->flush();

        $this->api('POST', "/security/evidence/{$snapshot->getId()}/download", $this->owner);
        self::assertSame(403, $this->statusCode(), 'evidence is for operators');
        $link = $this->api('POST', "/security/evidence/{$snapshot->getId()}/download", $this->operator);
        self::assertSame(200, $this->statusCode(), json_encode($link));
        self::assertSame(str_repeat('a', 64), $link['sha256']);
        self::assertSame(2048, $link['sizeBytes']);
        $this->client->request('GET', $link['url'], server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->login($this->operator)]);
        self::assertSame(200, $this->statusCode());
        self::assertSame(2048, strlen($this->client->getInternalResponse()->getContent()));
        self::assertContains('evidence.downloaded', array_column($this->items('/system/audit?action=evidence.downloaded', $this->operator), 'action'));

        $this->api('POST', "/security/evidence/{$memory->getId()}/download", $this->operator);
        self::assertProblem(409, 'evidence.not_downloadable');
        $this->api('POST', '/security/evidence/does-not-exist/download', $this->operator);
        self::assertProblem(404, 'evidence.not_found');
    }
}
