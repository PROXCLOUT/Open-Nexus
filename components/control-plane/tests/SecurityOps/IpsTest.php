<?php

declare(strict_types=1);

namespace App\Tests\SecurityOps;

use App\SecurityOps\Ips\IpsSimulator;

final class IpsTest extends SecurityOpsTestCase
{
    private const BASE = '/system/intrusion-prevention';
    private const CALLER = ['REMOTE_ADDR' => '198.51.100.9'];

    private function ban(string $target, array $server = []): array
    {
        return $this->api('POST', self::BASE.'/decisions', $this->operator, ['target' => $target, 'durationSeconds' => 3600, 'reason' => 'Angriff auf die Anmeldung'], $server);
    }

    public function testOperatorsOnly(): void
    {
        foreach (['', '/status', '/scenarios', '/decisions', '/stats', '/allowlist'] as $suffix) {
            $this->api('GET', self::BASE.$suffix, $this->owner);
            self::assertSame(403, $this->statusCode(), $suffix);
        }
        $settings = $this->api('GET', self::BASE, $this->operator);
        self::assertSame('crowdsec', $settings['engine']);
        self::assertFalse($settings['console']['enrollmentKeySet']);
    }

    public function testOwnAddressAllowlistAndOperatorAddressesCannotBeBanned(): void
    {
        $this->ban('198.51.100.9', self::CALLER);
        self::assertProblem(422, 'ips.target_protected', 'the caller');
        $this->ban('198.51.100.0/24', self::CALLER);
        self::assertProblem(422, 'ips.target_protected', 'a range that contains the caller');
        $this->ban('127.0.0.1');
        self::assertProblem(422, 'ips.target_protected', 'control plane');
        $this->settings()->setJson('security.operatorIpAllowlist', ['203.0.113.0/24']);
        $this->ban('203.0.113.5');
        self::assertProblem(422, 'ips.target_protected', 'operator allowlist');
        $this->api('POST', self::BASE.'/allowlist', $this->operator, ['cidr' => '192.0.2.8', 'note' => 'Büro']);
        $this->ban('192.0.2.8');
        self::assertProblem(422, 'ips.target_protected', 'allowlist');
        $this->secOps()->protected[] = '192.0.2.99';
        $this->ban('192.0.2.99');
        self::assertProblem(422, 'ips.target_protected', 'refused by nexusd');
        $this->api('POST', self::BASE.'/decisions', $this->operator, ['target' => '192.0.2.50', 'durationSeconds' => 40 * 86400, 'reason' => 'zu lang gesperrt']);
        self::assertSame(422, $this->statusCode(), 'maxManualBanDays');
        $this->api('POST', self::BASE.'/decisions', $this->operator, ['target' => '192.0.2.50', 'durationSeconds' => 3600, 'reason' => 'x']);
        self::assertSame(422, $this->statusCode(), 'reason is required');

        $ok = $this->ban('192.0.2.50', self::CALLER);
        self::assertSame(201, $this->statusCode(), json_encode($ok));
        self::assertSame(['manual', true], [$ok['origin'], $ok['active']]);
        self::assertCount(1, $this->secOps()->bans);
        self::assertContains('ips.decision.created', array_column($this->items('/system/audit?action=ips.decision.created', $this->operator), 'action'));
        $this->api('DELETE', self::BASE."/decisions/{$ok['id']}", $this->operator);
        self::assertSame(204, $this->statusCode());
        self::assertSame([], $this->secOps()->bans);
        self::assertSame(0, $this->api('GET', self::BASE.'/decisions', $this->operator)['total']);
        self::assertSame(1, $this->api('GET', self::BASE.'/decisions?active=false', $this->operator)['total']);
    }

    public function testAllowlistFloorRangesAndExpiry(): void
    {
        $this->settings()->setJson('security.operatorIpAllowlist', ['203.0.113.0/24']);
        $list = $this->api('GET', self::BASE.'/allowlist', $this->operator);
        $floor = array_filter($list['items'], static fn (array $e) => !$e['removable']);
        self::assertContains('operator', array_column($floor, 'source'));
        self::assertContains('control_plane', array_column($floor, 'source'));
        foreach ($floor as $entry) {
            $this->api('DELETE', self::BASE."/allowlist/{$entry['id']}", $this->operator);
            self::assertProblem(422, 'ips.allowlist_required');
        }
        $this->api('POST', self::BASE.'/allowlist', $this->operator, ['cidr' => '10.0.0.0/8', 'note' => 'zu groß']);
        self::assertProblem(422, 'ips.range_too_broad');
        $this->api('POST', self::BASE.'/allowlist', $this->operator, ['cidr' => '2001:db8::/16', 'note' => 'zu groß']);
        self::assertProblem(422, 'ips.range_too_broad');

        // a new entry lifts the bans of its addresses and goes to nexusd
        $ban = $this->ban('192.0.2.77');
        $entry = $this->api('POST', self::BASE.'/allowlist', $this->operator, ['cidr' => '192.0.2.0/24', 'note' => 'Kunde Müller', 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400)]);
        self::assertSame(201, $this->statusCode(), json_encode($entry));
        self::assertSame(['manual', true], [$entry['source'], $entry['removable']]);
        self::assertContains('192.0.2.0/24', $this->secOps()->ips['allowlist']);
        self::assertContains('203.0.113.0/24', $this->secOps()->ips['allowlist']);
        self::assertSame([], $this->secOps()->bans);
        self::assertFalse($this->items(self::BASE.'/decisions?active=false', $this->operator)[0]['active']);
        self::assertSame($ban['id'], $this->items(self::BASE.'/decisions?active=false', $this->operator)[0]['id']);
        $this->api('POST', self::BASE.'/allowlist', $this->operator, ['cidr' => '192.0.2.0/24', 'note' => 'nochmal']);
        self::assertSame(409, $this->statusCode());
        self::assertContains('ips.allowlist.changed', array_column($this->items('/system/audit?action=ips.allowlist.changed', $this->operator), 'action'));

        // expiry is enforced by the control plane: the entry disappears and nexusd gets the shorter list
        $stored = $this->settings()->getJson('settings.intrusionPrevention');
        $stored['allowlist'][0]['expiresAt'] = gmdate('Y-m-d\TH:i:s\Z', time() - 60);
        $this->settings()->setJson('settings.intrusionPrevention', $stored);
        $after = $this->api('GET', self::BASE.'/allowlist', $this->operator);
        self::assertNotContains('192.0.2.0/24', array_column($after['items'], 'cidr'));
        self::assertNotContains('192.0.2.0/24', $this->secOps()->ips['allowlist']);

        $again = $this->api('POST', self::BASE.'/allowlist', $this->operator, ['cidr' => '192.0.2.0/24', 'note' => 'wieder']);
        $this->api('DELETE', self::BASE."/allowlist/{$again['id']}", $this->operator);
        self::assertSame(204, $this->statusCode());
        self::assertNotContains('192.0.2.0/24', $this->secOps()->ips['allowlist']);
    }

    public function testTrustShortcutLiftsTheBanAndTrustsTheTarget(): void
    {
        $ban = $this->ban('192.0.2.60');
        $entry = $this->api('POST', self::BASE."/decisions/{$ban['id']}/trust", $this->operator, ['note' => 'Kunde meldet Fehlalarm']);
        self::assertSame(201, $this->statusCode(), json_encode($entry));
        self::assertSame(['192.0.2.60', 'trusted_from_ban', true], [$entry['cidr'], $entry['source'], $entry['removable']]);
        self::assertSame([], $this->secOps()->bans);
        self::assertContains('192.0.2.60', $this->secOps()->ips['allowlist']);
        self::assertSame(0, $this->api('GET', self::BASE.'/decisions', $this->operator)['total']);
        $this->api('POST', self::BASE.'/decisions/unknown/trust', $this->operator);
        self::assertProblem(404, 'ips_decision.not_found');
    }

    public function testSettingsEnrollmentKeyIsWriteOnlyAndEngineNeedsTheSwitch(): void
    {
        $s = $this->api('GET', self::BASE, $this->operator);
        $this->api('PATCH', self::BASE, $this->operator, ['version' => $s['version'], 'changes' => ['engine' => 'fail2ban']]);
        self::assertProblem(422, 'ips.use_switch_engine');
        $after = $this->api('PATCH', self::BASE, $this->operator, ['version' => $s['version'], 'changes' => ['console' => ['enabled' => true, 'enrollmentKey' => 'geheim-key'], 'allowlist' => [['cidr' => '192.0.2.0/24', 'note' => 'Büro']]]]);
        self::assertSame(200, $this->statusCode(), json_encode($after));
        self::assertTrue($after['console']['enrollmentKeySet']);
        self::assertStringNotContainsString('geheim-key', json_encode($after));
        self::assertStringNotContainsString('geheim-key', json_encode($this->api('GET', self::BASE, $this->operator)));
        self::assertSame('geheim-key', $this->secOps()->ips['console']['enrollmentKey']);
        self::assertStringNotContainsString('geheim-key', json_encode(self::getContainer()->get(\App\System\Settings::class)->getJson('settings.intrusionPrevention')), 'enrollment key must be encrypted at rest');
        self::assertStringNotContainsString('geheim-key', json_encode($this->items('/system/audit?action=settings.section.changed', $this->operator)));
        // the floor stays when a form sends the whole list without it
        $cidrs = array_column($after['allowlist'], 'cidr');
        self::assertContains('127.0.0.1', $cidrs);
        $this->api('PATCH', self::BASE, $this->operator, ['version' => $after['version'], 'changes' => ['allowlist' => []]]);
        self::assertContains('127.0.0.1', $this->secOps()->ips['allowlist']);
        self::assertNotContains('192.0.2.0/24', $this->secOps()->ips['allowlist']);
    }

    public function testEngineSwitchPlanThenConfirmAndScenarios(): void
    {
        $this->ipsSimulate();
        $scenarios = $this->api('GET', self::BASE.'/scenarios', $this->operator);
        self::assertSame('scenario', $scenarios['items'][0]['kind']);
        $this->api('PATCH', self::BASE.'/scenarios/ssh-bf', $this->operator, ['findTimeSeconds' => 100]);
        self::assertProblem(422, 'ips.field_unsupported');
        $this->api('PATCH', self::BASE.'/scenarios/nope', $this->operator, ['enabled' => false]);
        self::assertProblem(404, 'ips_scenario.not_found');
        $one = $this->api('PATCH', self::BASE.'/scenarios/ssh-bf', $this->operator, ['maxRetry' => 3, 'enabled' => false]);
        self::assertSame([3, false], [$one['maxRetry'], $one['enabled']]);
        self::assertContains('ips.scenario.updated', array_column($this->items('/system/audit?action=ips.scenario.updated', $this->operator), 'action'));

        $this->api('POST', self::BASE.'/engine', $this->operator, ['engine' => 'crowdsec']);
        self::assertProblem(409, 'ips.engine_unchanged');
        $plan = $this->api('POST', self::BASE.'/engine', $this->operator, ['engine' => 'fail2ban']);
        self::assertSame(200, $this->statusCode());
        $keys = array_column($plan['steps'], 'key');
        self::assertSame(['plan.ips_switch_engine', 'plan.ips_decisions_carried', 'plan.ips_features_lost', 'plan.ips_gap_seconds'], $keys);
        self::assertGreaterThan(0, $plan['steps'][1]['params']['count']);
        self::assertSame('crowdsec', $this->api('GET', self::BASE, $this->operator)['engine'], 'a plan changes nothing');

        $job = $this->api('POST', self::BASE.'/engine', $this->operator, ['engine' => 'fail2ban', 'confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame('fail2ban', $this->api('GET', self::BASE, $this->operator)['engine']);
        self::assertSame('fail2ban', $this->secOps()->ips['engine']);
        self::assertNull($this->secOps()->ips['console']);
        $jails = $this->api('GET', self::BASE.'/scenarios', $this->operator);
        self::assertSame('jail', $jails['items'][0]['kind']);
        self::assertContains('sshd', array_column($jails['items'], 'id'));
        $ok = $this->api('PATCH', self::BASE.'/scenarios/sshd', $this->operator, ['findTimeSeconds' => 300, 'banDurationSeconds' => 7200]);
        self::assertSame([300, 7200], [$ok['findTimeSeconds'], $ok['banDurationSeconds']]);
        self::assertSame([], array_filter($this->items(self::BASE.'/decisions?origin=community', $this->operator)), 'community bans end with CrowdSec');

        $status = $this->api('GET', self::BASE.'/status', $this->operator, [], self::CALLER);
        self::assertSame('198.51.100.9', $status['yourIp']);
        self::assertSame(['fail2ban', true], [$status['nodes'][0]['engine'], $status['nodes'][0]['healthy']]);
        $stats = $this->api('GET', self::BASE.'/stats?range=7d', $this->operator);
        self::assertSame(7, count($stats['timeline']));
        self::assertArrayHasKey('community', $stats['newBans']);
    }

    private function ipsSimulate(): void
    {
        self::assertSame(60, static::getContainer()->get(IpsSimulator::class)->run(60, 7, 2));
    }
}
