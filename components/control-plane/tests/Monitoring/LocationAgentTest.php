<?php

declare(strict_types=1);

namespace App\Tests\Monitoring;

use App\Entity\Monitor;
use App\Monitoring\Locations;
use App\Monitoring\ProbeResult;
use App\Monitoring\Results;

/** Check locations, the agent token (hash only, shown once), the two agent calls, batches, majority over locations and silence. */
final class LocationAgentTest extends MonitoringTestCase
{
    /** @return array<string, mixed> */
    private function agent(string $name = 'Frankfurt'): array
    {
        $location = $this->api('POST', '/system/monitoring/locations', $this->operator, ['name' => $name, 'kind' => 'agent', 'region' => 'eu']);
        self::assertSame(201, $this->statusCode(), json_encode($location));

        return $location;
    }

    private function agentMonitor(array $location, array $override = []): array
    {
        return $this->http($this->owner, $override + ['locations' => ['builtin', $location['id']]]);
    }

    private function iso(int $ts): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $ts);
    }

    public function testTheBuiltinLocationExistsAndOnlyOperatorsSeeLocations(): void
    {
        $list = $this->api('GET', '/system/monitoring/locations', $this->operator);
        self::assertSame(1, $list['total']);
        self::assertSame('builtin', $list['items'][0]['id']);
        self::assertSame('builtin', $list['items'][0]['kind']);
        self::assertFalse($list['items'][0]['external']);
        self::assertSame('ok', $list['items'][0]['status']);
        $this->api('GET', '/system/monitoring/locations', $this->owner);
        self::assertSame(403, $this->statusCode());
        $this->api('POST', '/system/monitoring/locations', $this->owner, ['name' => 'X', 'kind' => 'agent']);
        self::assertSame(403, $this->statusCode());
        $this->api('DELETE', '/system/monitoring/locations/builtin', $this->operator);
        $this->assertProblem(409, 'monitor_location.builtin');
    }

    public function testTheAgentTokenIsShownOnceAndOnlyItsHashIsStored(): void
    {
        $created = $this->agent();
        self::assertStringStartsWith('nxca_', $created['agentToken']);
        self::assertSame(substr($created['agentToken'], 0, 13), $created['tokenPrefix']);
        self::assertSame('agent', $created['kind']);
        self::assertTrue($created['external']);
        self::assertSame('unknown', $created['status']);

        $db = $this->em->getConnection();
        self::assertSame(hash('sha256', $created['agentToken']), $db->fetchOne('SELECT token_hash FROM monitor_locations WHERE id = ?', [$created['id']]));
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM monitor_locations WHERE token_hash = ? OR token_prefix = ?', [$created['agentToken'], $created['agentToken']]));
        foreach (['/system/monitoring/locations', '/system/monitoring/locations?q=Frank'] as $path) {
            $listing = $this->api('GET', $path, $this->operator);
            self::assertStringNotContainsString($created['agentToken'], json_encode($listing));
        }
        // the token appears in no audit entry either
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM audit_events WHERE body LIKE ?', ['%'.$created['agentToken'].'%']));
        self::assertGreaterThan(0, (int) $db->fetchOne("SELECT COUNT(*) FROM audit_events WHERE action = 'monitor_location.created'"));

        $patched = $this->api('PATCH', '/system/monitoring/locations/'.$created['id'], $this->operator, ['region' => 'us']);
        self::assertNull($patched['agentToken'], 'only a rotation shows a token');
        self::assertSame('us', $patched['region']);
    }

    public function testRotatingTheTokenInvalidatesTheOldOne(): void
    {
        $created = $this->agent();
        $this->apiWithToken('GET', '/monitoring/agent/checks', $created['agentToken']);
        self::assertSame(200, $this->statusCode());

        $rotated = $this->api('PATCH', '/system/monitoring/locations/'.$created['id'], $this->operator, ['rotateToken' => true]);
        self::assertNotSame($created['agentToken'], $rotated['agentToken']);
        $this->apiWithToken('GET', '/monitoring/agent/checks', $created['agentToken']);
        self::assertSame(401, $this->statusCode());
        $this->apiWithToken('GET', '/monitoring/agent/checks', $rotated['agentToken']);
        self::assertSame(200, $this->statusCode());
    }

    public function testTheAgentTokenOpensNothingButTheTwoAgentCalls(): void
    {
        $created = $this->agent();
        foreach ([['GET', '/monitors'], ['GET', '/me'], ['GET', '/system/monitoring/locations'], ['POST', '/monitors']] as [$method, $path]) {
            $this->apiWithToken($method, $path, $created['agentToken']);
            self::assertSame(401, $this->statusCode(), "{$method} {$path}");
        }
        // and a user's session is no agent
        $session = $this->login($this->operator);
        foreach ([['GET', '/monitoring/agent/checks'], ['POST', '/monitoring/agent/results']] as [$method, $path]) {
            $this->apiWithToken($method, $path, $session, ['results' => []]);
            self::assertSame(401, $this->statusCode());
        }
        $this->rawApi('GET', '/monitoring/agent/checks');
        self::assertSame(401, $this->statusCode(), 'no token at all');
        // a disabled location is rejected too
        $this->api('PATCH', '/system/monitoring/locations/'.$created['id'], $this->operator, ['enabled' => false]);
        $this->apiWithToken('GET', '/monitoring/agent/checks', $created['agentToken']);
        self::assertSame(401, $this->statusCode());
    }

    public function testTheAgentGetsOnlyTheChecksOfItsLocationWithoutSecrets(): void
    {
        $a = $this->agent('A');
        $b = $this->agent('B');
        $mine = $this->agentMonitor($a);
        $this->agentMonitor($b, ['name' => 'Anderer']);
        $this->http($this->owner, ['name' => 'Nur intern', 'locations' => ['builtin', $a['id']], 'paused' => true]);

        $checks = $this->apiWithToken('GET', '/monitoring/agent/checks', $a['agentToken']);
        self::assertSame(200, $this->statusCode());
        self::assertCount(1, $checks['checks'], 'paused monitors and monitors of other locations are not handed out');
        self::assertSame($mine['id'], $checks['checks'][0]['monitorId']);
        self::assertSame(['monitorId', 'type', 'spec', 'intervalSeconds'], array_keys($checks['checks'][0]));
        self::assertSame('https://www.demo-site.test/', $checks['checks'][0]['spec']['url']);
        self::assertArrayHasKey('etag', $checks);
        self::assertSame('ok', $this->api('GET', '/system/monitoring/locations', $this->operator)['items'][1]['status'], 'a pull counts as seen');
    }

    public function testResultsOfTheAgentAreAcceptedOnlyForItsOwnMonitors(): void
    {
        $a = $this->agent('A');
        $b = $this->agent('B');
        $mine = $this->agentMonitor($a);
        $foreign = $this->agentMonitor($b, ['name' => 'Anderer']);
        $now = time();

        $this->apiWithToken('POST', '/monitoring/agent/results', $a['agentToken'], ['results' => [
            ['monitorId' => $mine['id'], 'time' => $this->iso($now - 30), 'ok' => true, 'responseMs' => 55, 'statusCode' => 200],
            ['monitorId' => $foreign['id'], 'time' => $this->iso($now - 30), 'ok' => true, 'responseMs' => 55, 'statusCode' => 200],
            ['monitorId' => 'nonexistent', 'time' => $this->iso($now - 30), 'ok' => true],
        ]], ['HTTP_IDEMPOTENCY_KEY' => 'batch-1']);
        self::assertSame(202, $this->statusCode());
        self::assertSame(1, $this->api('GET', '/monitors/'.$mine['id'].'/results', $this->owner)['total']);
        self::assertSame(0, $this->api('GET', '/monitors/'.$foreign['id'].'/results', $this->owner)['total'], 'a monitor of another location gets nothing');
        $result = $this->api('GET', '/monitors/'.$mine['id'].'/results', $this->owner)['items'][0];
        self::assertSame($a['id'], $result['locationId']);
        self::assertSame(55, $result['responseMs']);
    }

    public function testBatchesAreIdempotentLimitedAndCheckedForClockSkew(): void
    {
        $a = $this->agent('A');
        $mine = $this->agentMonitor($a);
        $now = time();
        $item = ['monitorId' => $mine['id'], 'time' => $this->iso($now - 10), 'ok' => true, 'responseMs' => 10];

        foreach ([1, 2] as $_) { // the agent repeats the same batch
            $this->apiWithToken('POST', '/monitoring/agent/results', $a['agentToken'], ['results' => [$item]], ['HTTP_IDEMPOTENCY_KEY' => 'same']);
            self::assertSame(202, $this->statusCode());
        }
        self::assertSame(1, $this->api('GET', '/monitors/'.$mine['id'].'/results', $this->owner)['total']);

        $this->apiWithToken('POST', '/monitoring/agent/results', $a['agentToken'], ['results' => array_fill(0, 501, $item)]);
        self::assertSame(422, $this->statusCode(), 'at most 500 results');
        $this->apiWithToken('POST', '/monitoring/agent/results', $a['agentToken'], ['results' => array_fill(0, 500, $item)]);
        self::assertSame(202, $this->statusCode());

        foreach ([time() - 360, time() + 360] as $time) { // clearly beyond the 300 s limit, even on a slow test host
            $this->apiWithToken('POST', '/monitoring/agent/results', $a['agentToken'], ['results' => [['monitorId' => $mine['id'], 'time' => $this->iso($time), 'ok' => true]]]);
            $this->assertProblem(422, 'monitor.timestamp_skew');
        }
        $this->apiWithToken('POST', '/monitoring/agent/results', $a['agentToken'], ['results' => [['monitorId' => $mine['id'], 'time' => $this->iso($now), 'ok' => 'yes']]]);
        $this->assertProblem(422, 'validation.failed');
        $this->apiWithToken('POST', '/monitoring/agent/results', $a['agentToken'], ['results' => [['monitorId' => $mine['id'], 'time' => $this->iso($now)]]]);
        $this->assertProblem(422, 'validation.failed');
    }

    public function testAnAgentCannotSmuggleABodyIntoTheStore(): void
    {
        $a = $this->agent('A');
        $mine = $this->agentMonitor($a);
        $this->apiWithToken('POST', '/monitoring/agent/results', $a['agentToken'], ['results' => [[
            'monitorId' => $mine['id'], 'time' => $this->iso(time() - 5), 'ok' => false, 'errorKey' => '<script>alert(1)</script>', 'body' => 'SECRET-BODY', 'headers' => ['Set-Cookie' => 'x'],
        ]]]);
        self::assertSame(202, $this->statusCode());
        $item = $this->api('GET', '/monitors/'.$mine['id'].'/results', $this->owner)['items'][0];
        self::assertSame('other', $item['errorKey'], 'unknown error keys collapse to `other`');
        self::assertStringNotContainsString('SECRET-BODY', json_encode($this->em->getConnection()->fetchAllAssociative('SELECT * FROM monitor_results')));
    }

    public function testDownNeedsTheMajorityOfTheLocations(): void
    {
        $a = $this->agent('A');
        $monitor = $this->agentMonitor($a, ['failuresBeforeDown' => 2]);
        $results = static::getContainer()->get(Results::class);
        $now = time();
        $post = fn (int $t, bool $ok) => $this->apiWithToken('POST', '/monitoring/agent/results', $a['agentToken'], ['results' => [['monitorId' => $monitor['id'], 'time' => $this->iso($t), 'ok' => $ok]]]);

        $results->record($this->monitor($monitor['id']), 'builtin', $now - 200, new ProbeResult(true, 10, 200));
        $results->record($this->monitor($monitor['id']), 'builtin', $now - 140, new ProbeResult(true, 10, 200));
        $post($now - 120, false);
        $post($now - 60, false);
        // the agent says down, the builtin location says up: no majority
        self::assertSame('degraded', $this->monitor($monitor['id'])->getStatus());
        self::assertSame(0, $this->api('GET', '/incidents', $this->owner)['total']);
        self::assertSame([], $this->events('monitor.down'));

        // now the control plane fails twice too: both locations down
        $results->record($this->monitor($monitor['id']), 'builtin', $now - 50, $this->failed());
        $results->record($this->monitor($monitor['id']), 'builtin', $now - 40, $this->failed());
        self::assertSame('down', $this->monitor($monitor['id'])->getStatus());
        $incident = $this->api('GET', '/incidents', $this->owner)['items'][0];
        self::assertEqualsCanonicalizing(['builtin', $a['id']], $incident['affectedLocations']);
        self::assertCount(1, $this->events('monitor.down'));
    }

    public function testASingleExternalLocationIsRequiredWhenOneIsConfigured(): void
    {
        $this->http(); // no external location yet: the control plane alone is accepted
        $a = $this->agent();
        $this->api('POST', '/monitors', $this->owner, ['name' => 'X', 'type' => 'http', 'scope' => ['type' => 'domain', 'id' => $this->domain->getId()], 'spec' => ['url' => 'https://www.demo-site.test/'], 'locations' => ['builtin']]);
        $this->assertProblem(422, 'monitor.external_location_required');
        $this->api('POST', '/monitors', $this->owner, ['name' => 'X', 'type' => 'http', 'scope' => ['type' => 'domain', 'id' => $this->domain->getId()], 'spec' => ['url' => 'https://www.demo-site.test/'], 'locations' => ['builtin', 'nope']]);
        $this->assertProblem(422, 'validation.failed');
        self::assertSame(201, $this->api('POST', '/monitors', $this->owner, ['name' => 'Y', 'type' => 'http', 'scope' => ['type' => 'domain', 'id' => $this->domain->getId()], 'spec' => ['url' => 'https://www.demo-site.test/'], 'locations' => [$a['id']]]) ? $this->statusCode() : 0);
    }

    public function testALocationInUseCannotBeDeleted(): void
    {
        $a = $this->agent('A');
        $b = $this->agent('B');
        $only = $this->http($this->owner, ['name' => 'Nur A', 'locations' => [$a['id']]]);
        $both = $this->http($this->owner, ['name' => 'A und B', 'locations' => ['builtin', $a['id'], $b['id']]]);

        $this->api('DELETE', '/system/monitoring/locations/'.$a['id'], $this->operator);
        $this->assertProblem(409, 'monitor_location.in_use');
        $this->api('DELETE', '/system/monitoring/locations/'.$b['id'], $this->operator);
        self::assertSame(204, $this->statusCode(), 'the others still have A');
        self::assertSame(['builtin', $a['id']], $this->monitor($both['id'])->getLocations());
        $this->apiWithToken('GET', '/monitoring/agent/checks', $b['agentToken']);
        self::assertSame(401, $this->statusCode(), 'the token died with the location');

        $this->api('DELETE', '/monitors/'.$only['id'], $this->owner);
        $this->api('PATCH', '/monitors/'.$both['id'], $this->owner, ['locations' => ['builtin', $a['id']]]);
        $this->api('DELETE', '/monitors/'.$both['id'], $this->owner);
        $this->api('DELETE', '/system/monitoring/locations/'.$a['id'], $this->operator);
        self::assertSame(204, $this->statusCode());
        $this->api('DELETE', '/system/monitoring/locations/'.$a['id'], $this->operator);
        $this->assertProblem(404, 'monitor_location.not_found');
    }

    public function testASilentAgentIsReportedOncePerSilence(): void
    {
        $a = $this->agent('Berlin');
        $this->agentMonitor($a, ['intervalSeconds' => 60]);
        $locations = static::getContainer()->get(Locations::class);
        $now = new \DateTimeImmutable();

        self::assertSame(0, $locations->detectSilence($now->modify('+1 minute')), 'within 2 x the interval');
        self::assertSame(1, $locations->detectSilence($now->modify('+4 minutes')));
        self::assertSame(0, $locations->detectSilence($now->modify('+5 minutes')), 'once per silence');
        $events = $this->events('monitor.location_silent');
        self::assertCount(1, $events);
        self::assertSame('Berlin', $events[0]->getParams()['location']);
        self::assertSame(['operator'], $events[0]->getAudiences());
        self::assertSame('silent', $this->api('GET', '/system/monitoring/locations', $this->operator)['items'][1]['status']);

        // reporting again ends the silence
        $this->apiWithToken('GET', '/monitoring/agent/checks', $a['agentToken']);
        self::assertSame('ok', $this->api('GET', '/system/monitoring/locations', $this->operator)['items'][1]['status']);
        self::assertSame(1, $locations->detectSilence((new \DateTimeImmutable())->modify('+10 minutes')));
        self::assertCount(2, $this->events('monitor.location_silent'));
    }

    public function testCreationIsValidated(): void
    {
        $this->api('POST', '/system/monitoring/locations', $this->operator, ['name' => 'X', 'kind' => 'builtin']);
        self::assertSame(422, $this->statusCode());
        $this->agent('Dup');
        $this->api('POST', '/system/monitoring/locations', $this->operator, ['name' => 'dup', 'kind' => 'agent']);
        $this->assertProblem(409, 'monitor_location.exists');
        $third = $this->api('POST', '/system/monitoring/locations', $this->operator, ['name' => 'Fremd', 'kind' => 'third_party', 'thirdParty' => ['service' => 'x', 'inboundToken' => 'inbound-token-0123456789']]);
        self::assertSame(201, $this->statusCode());
        self::assertNull($third['agentToken']);
        self::assertSame(Monitor::class, Monitor::class);
    }
}
