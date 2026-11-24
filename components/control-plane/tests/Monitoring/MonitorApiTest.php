<?php

declare(strict_types=1);

namespace App\Tests\Monitoring;

use App\Entity\Domain;
use App\Entity\Monitor;
use App\Monitoring\MonitorRunner;
use App\Monitoring\Results;
use App\System\Settings;

/** Monitors: CRUD, ownership of targets, managed monitors, run-now, results and uptime, retention, isolation between customers. */
final class MonitorApiTest extends MonitoringTestCase
{
    public function testCreateHttpMonitorOnOwnDomainHasTheContractShape(): void
    {
        $monitor = $this->http();

        foreach (['id', 'name', 'type', 'spec', 'status', 'intervalSeconds', 'locations'] as $required) {
            self::assertArrayHasKey($required, $monitor);
        }
        self::assertSame('http', $monitor['type']);
        self::assertSame('unknown', $monitor['status']);
        self::assertFalse($monitor['managed']);
        self::assertFalse($monitor['paused']);
        self::assertSame(['builtin'], $monitor['locations'], 'without external locations only the control plane checks');
        self::assertSame(['type' => 'domain', 'id' => $this->domain->getId()], $monitor['scope']);
        self::assertSame($this->environment->getSubscription()->getId(), $monitor['subscriptionId']);
        self::assertSame([200], $monitor['spec']['expectedStatus']);
        self::assertSame(10, $monitor['spec']['timeoutSeconds']);
        self::assertNull($monitor['uptime24h']);
        self::assertSame('monitor.summary.unknown', $monitor['summaryKey']['key']);

        self::assertSame($monitor['id'], $this->api('GET', '/monitors/'.$monitor['id'], $this->owner)['id']);
        self::assertSame(1, $this->api('GET', '/monitors?type=http&status=unknown', $this->owner)['total']);
    }

    public function testATargetOutsideTheAreaIsRefused(): void
    {
        foreach ([['https://example.org/'], ['https://www.fremd-site.test/'], ['https://169.254.169.254/']] as [$url]) {
            $this->api('POST', '/monitors', $this->owner, ['name' => 'X', 'type' => 'http', 'scope' => ['type' => 'domain', 'id' => $this->domain->getId()], 'spec' => ['url' => $url]]);
            $this->assertProblem(422, 'monitor.target_not_owned', $url);
        }
        $this->api('POST', '/monitors', $this->owner, ['name' => 'X', 'type' => 'tcp', 'scope' => ['type' => 'environment', 'id' => $this->environment->getId()], 'spec' => ['host' => 'example.org', 'port' => 443]]);
        $this->assertProblem(422, 'monitor.target_not_owned');
        // the host of a verified domain of the environment is fine, with any port
        $this->api('POST', '/monitors', $this->owner, ['name' => 'Port', 'type' => 'tcp', 'scope' => ['type' => 'environment', 'id' => $this->environment->getId()], 'spec' => ['host' => $this->domain->getHostname(), 'port' => 443]]);
        self::assertSame(201, $this->statusCode());
    }

    public function testAnUnverifiedDomainCannotBeMonitored(): void
    {
        $pending = $this->domain($this->environment, 'neu.demo-site.test', verified: false);
        $this->api('POST', '/monitors', $this->owner, ['name' => 'X', 'type' => 'http', 'scope' => ['type' => 'domain', 'id' => $pending->getId()], 'spec' => ['url' => 'https://neu.demo-site.test/']]);
        $this->assertProblem(422, 'monitor.target_not_owned');
    }

    public function testAForeignScopeIsNotFound(): void
    {
        $this->api('POST', '/monitors', $this->owner, ['name' => 'X', 'type' => 'http', 'scope' => ['type' => 'domain', 'id' => $this->foreignDomain->getId()], 'spec' => ['url' => 'https://www.fremd-site.test/']]);
        $this->assertProblem(404, 'domain.not_found');
    }

    public function testIntervalMustReachTheMinimumAndInputIsValidated(): void
    {
        $this->api('POST', '/monitors', $this->owner, ['name' => 'X', 'type' => 'http', 'scope' => ['type' => 'domain', 'id' => $this->domain->getId()], 'spec' => ['url' => 'https://www.demo-site.test/'], 'intervalSeconds' => 30]);
        $this->assertProblem(422, 'validation.failed');
        self::assertSame('intervalSeconds', $this->lastProblem()['params']['field'] ?? null);
        $this->api('POST', '/monitors', $this->owner, ['name' => 'X', 'type' => 'http', 'scope' => ['type' => 'domain', 'id' => $this->domain->getId()], 'spec' => ['url' => 'ftp://www.demo-site.test/']]);
        $this->assertProblem(422, 'validation.failed');
        $this->api('POST', '/monitors', $this->owner, ['name' => 'X', 'type' => 'http', 'scope' => ['type' => 'domain', 'id' => $this->domain->getId()], 'spec' => ['url' => 'https://u:p@www.demo-site.test/']]);
        $this->assertProblem(422, 'validation.failed');
    }

    public function testDnsMonitorsAreNotSupportedYet(): void
    {
        $this->api('POST', '/monitors', $this->owner, ['name' => 'DNS', 'type' => 'dns', 'scope' => ['type' => 'domain', 'id' => $this->domain->getId()], 'spec' => ['host' => 'www.demo-site.test', 'dnsRecordType' => 'A']]);
        $this->assertProblem(422, 'monitor.type_unsupported');
    }

    public function testPlatformTargetsAreForOperatorsOnly(): void
    {
        $body = ['name' => 'Node', 'type' => 'tcp', 'scope' => ['type' => 'platform'], 'spec' => ['host' => '10.0.0.5', 'port' => 22]];
        $this->api('POST', '/monitors', $this->owner, $body);
        self::assertSame(403, $this->statusCode());
        $monitor = $this->api('POST', '/monitors', $this->operator, $body);
        self::assertSame(201, $this->statusCode());
        self::assertNull($monitor['subscriptionId']);
        // customers never see it
        self::assertSame(0, $this->api('GET', '/monitors', $this->owner)['total']);
        $this->api('GET', '/monitors/'.$monitor['id'], $this->owner);
        self::assertSame(404, $this->statusCode());
        self::assertSame(1, $this->api('GET', '/monitors', $this->operator)['total']);
        // the probe may reach private addresses for platform monitors only
        static::getContainer()->get(MonitorRunner::class)->run(time());
        self::assertTrue(array_values(array_filter($this->probe->calls, static fn (array $c) => ($c['spec']['host'] ?? '') === '10.0.0.5'))[0]['allowPrivate']);
    }

    public function testManagedMonitorsAppearForRoutedDomainsAndCannotBeDeleted(): void
    {
        $this->managedMonitors(true);
        $runner = static::getContainer()->get(MonitorRunner::class);
        $runner->run(time());
        $managed = array_values(array_filter($this->items('/monitors?domainId='.$this->domain->getId(), $this->owner), static fn (array $m) => $m['managed']));
        self::assertCount(1, $managed, 'created from the reconcile run');
        self::assertSame('www.demo-site.test', $managed[0]['name']);
        $runner->run(time() + 5);
        self::assertSame(1, $this->api('GET', '/monitors?domainId='.$this->domain->getId(), $this->owner)['total'], 'not twice');

        $id = $managed[0]['id'];
        $this->api('DELETE', '/monitors/'.$id, $this->owner);
        $this->assertProblem(409, 'monitor.managed');
        $this->api('PATCH', '/monitors/'.$id, $this->owner, ['name' => 'Anders']);
        $this->assertProblem(422, 'validation.failed');
        $this->api('PATCH', '/monitors/'.$id, $this->owner, ['spec' => ['url' => 'https://www.demo-site.test/other']]);
        $this->assertProblem(422, 'validation.failed');
        $paused = $this->api('PATCH', '/monitors/'.$id, $this->owner, ['paused' => true, 'intervalSeconds' => 120, 'spec' => ['expectedStatus' => [200, 404]]]);
        self::assertSame(200, $this->statusCode());
        self::assertSame('paused', $paused['status']);
        self::assertSame(120, $paused['intervalSeconds']);
        self::assertSame([200, 404], $paused['spec']['expectedStatus']);

        // a domain without a verified state loses the monitor again
        $this->em->clear();
        $this->em->remove($this->em->find(Domain::class, $this->domain->getId()));
        $this->em->flush();
        $runner->run(time() + 10);
        $this->api('GET', '/monitors/'.$id, $this->owner);
        self::assertSame(404, $this->statusCode());
    }

    public function testAUserMonitorCanBeChangedAndDeletedWithItsHistory(): void
    {
        $monitor = $this->http();
        $runner = static::getContainer()->get(MonitorRunner::class);
        $runner->run(time());
        $updated = $this->api('PATCH', '/monitors/'.$monitor['id'], $this->owner, ['name' => 'Neu', 'failuresBeforeDown' => 3, 'spec' => ['expectedStatus' => [200, 301]]]);
        self::assertSame('Neu', $updated['name']);
        self::assertSame(3, $updated['failuresBeforeDown']);
        self::assertSame([200, 301], $updated['spec']['expectedStatus']);
        self::assertSame('https://www.demo-site.test/', $updated['spec']['url']);
        $this->api('PATCH', '/monitors/'.$monitor['id'], $this->owner, ['spec' => ['url' => 'https://example.org/']]);
        $this->assertProblem(422, 'monitor.target_not_owned');

        self::assertGreaterThan(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM monitor_results WHERE monitor_id = ?', [$monitor['id']]));
        $this->api('DELETE', '/monitors/'.$monitor['id'], $this->owner);
        self::assertSame(204, $this->statusCode());
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM monitor_results WHERE monitor_id = ?', [$monitor['id']]));
    }

    public function testRunNowIsRateLimitedAndNeverOpensAnIncidentByItself(): void
    {
        $monitor = $this->http($this->owner, ['failuresBeforeDown' => 1]);
        $this->probe->everything($this->failed());
        $this->api('POST', '/monitors/'.$monitor['id'].'/run', $this->owner);
        self::assertSame(202, $this->statusCode());
        $this->api('POST', '/monitors/'.$monitor['id'].'/run', $this->owner);
        $this->assertProblem(429, 'monitor.run_rate_limited');
        self::assertArrayHasKey('retryAfter', $this->lastProblem()['params'] ?? []);

        $results = $this->api('GET', '/monitors/'.$monitor['id'].'/results', $this->owner);
        self::assertSame(1, $results['total']);
        self::assertFalse($results['items'][0]['ok']);
        self::assertSame('timeout', $results['items'][0]['errorKey']);
        self::assertSame('unknown', $this->api('GET', '/monitors/'.$monitor['id'], $this->owner)['status']);
        self::assertSame(0, $this->api('GET', '/incidents', $this->owner)['total']);
        self::assertSame([], $this->events('monitor.down'));
    }

    public function testTheStateMachineOpensAndClosesAnIncidentAfterFailuresBeforeDown(): void
    {
        $monitor = $this->http();
        $runner = static::getContainer()->get(MonitorRunner::class);
        $t = time() - 600;

        $this->probe->everything($this->failed());
        $runner->run($t);
        self::assertSame('unknown', $this->monitor($monitor['id'])->getStatus(), 'one failure is not enough');
        $runner->run($t + 60);
        self::assertSame('down', $this->monitor($monitor['id'])->getStatus());
        $down = $this->events('monitor.down');
        self::assertCount(1, $down);
        self::assertSame('critical', $down[0]->getSeverity());
        self::assertSame($monitor['id'], $down[0]->getIds()['monitorId']);
        $runner->run($t + 120);
        self::assertCount(1, $this->events('monitor.down'), 'one event per outage');

        $incidents = $this->api('GET', '/incidents?state=open', $this->owner);
        self::assertSame(1, $incidents['total']);
        $incident = $incidents['items'][0];
        self::assertSame('monitor', $incident['sourceType']);
        self::assertSame($monitor['id'], $incident['sourceId']);
        self::assertSame('critical', $incident['severity']);
        self::assertSame(['builtin'], $incident['affectedLocations']);
        self::assertNull($incident['resolvedAt']);
        self::assertSame('incident.title.monitor_down', $incident['title']['key']);

        $this->probe->everything(new \App\Monitoring\ProbeResult(true, 30, 200));
        $runner->run($t + 180);
        self::assertSame('up', $this->monitor($monitor['id'])->getStatus());
        $up = $this->events('monitor.up');
        self::assertCount(1, $up);
        self::assertSame(120, $up[0]->getParams()['downSeconds'], 'from the incident start (second failure) to the recovery');
        $resolved = $this->api('GET', '/incidents/'.$incident['id'], $this->owner);
        self::assertSame('resolved', $resolved['state']);
        self::assertSame(120, $resolved['durationSeconds']);
    }

    public function testPausingIsNoOutageAndClosesTheIncidentQuietly(): void
    {
        $monitor = $this->http($this->owner, ['failuresBeforeDown' => 1]);
        $this->probe->everything($this->failed());
        $runner = static::getContainer()->get(MonitorRunner::class);
        $runner->run(time() - 300);
        self::assertSame('down', $this->monitor($monitor['id'])->getStatus());

        $paused = $this->api('PATCH', '/monitors/'.$monitor['id'], $this->owner, ['paused' => true]);
        self::assertSame('paused', $paused['status']);
        self::assertSame('resolved', $this->api('GET', '/incidents', $this->owner)['items'][0]['state']);
        self::assertSame([], $this->events('monitor.up'), 'pausing is not a recovery');
        $runner->run(time());
        self::assertCount(1, $this->events('monitor.down'));
        self::assertSame('paused', $this->monitor($monitor['id'])->getStatus(), 'paused monitors are not checked');
    }

    public function testResultsAreFilteredNewestFirstAndNeverCarryABody(): void
    {
        $monitor = $this->http();
        $results = static::getContainer()->get(Results::class);
        $m = $this->monitor($monitor['id']);
        $t = time() - 3600;
        $results->record($m, 'builtin', $t, new \App\Monitoring\ProbeResult(true, 120, 200));
        $results->record($m, 'builtin', $t + 60, \App\Monitoring\ProbeResult::failed('unexpected_status', 80, 503));
        $results->record($m, 'builtin', $t + 120, new \App\Monitoring\ProbeResult(true, 100, 200));

        $all = $this->api('GET', '/monitors/'.$monitor['id'].'/results', $this->owner);
        self::assertSame(3, $all['total']);
        self::assertSame(gmdate('Y-m-d\TH:i:s\Z', $t + 120), $all['items'][0]['time'], 'newest first');
        self::assertEqualsCanonicalizing(['time', 'locationId', 'ok', 'responseMs', 'statusCode', 'errorKey', 'tlsDaysLeft'], array_keys($all['items'][0]));
        $failed = $this->api('GET', '/monitors/'.$monitor['id'].'/results?ok=false', $this->owner);
        self::assertSame(1, $failed['total']);
        self::assertSame(['errorKey' => 'unexpected_status', 'statusCode' => 503], ['errorKey' => $failed['items'][0]['errorKey'], 'statusCode' => $failed['items'][0]['statusCode']]);
        self::assertSame(2, $this->api('GET', '/monitors/'.$monitor['id'].'/results?from='.rawurlencode(gmdate('Y-m-d\TH:i:s\Z', $t + 60)), $this->owner)['total']);
        self::assertSame(0, $this->api('GET', '/monitors/'.$monitor['id'].'/results?locationId=other', $this->owner)['total']);
        self::assertSame(1, $this->api('GET', '/monitors/'.$monitor['id'].'/results?perPage=1&sort=time', $this->owner)['perPage']);

        // the table has no column that could hold anything of the answer
        $columns = array_map(static fn ($c) => $c->getName(), $this->em->getConnection()->createSchemaManager()->listTableColumns('monitor_results'));
        self::assertEqualsCanonicalizing(['id', 'monitor_id', 'location_id', 'ts', 'ok', 'response_ms', 'status_code', 'error_key', 'tls_days_left', 'manual'], array_values($columns));
    }

    public function testUptimeCountsMinutesByMajorityAndReportsOutagesAndResponseTimes(): void
    {
        $monitor = $this->http($this->owner, ['failuresBeforeDown' => 1]);
        $results = static::getContainer()->get(Results::class);
        $m = $this->monitor($monitor['id']);
        $base = (intdiv(time(), 60) * 60) - 3600;
        foreach ([0 => true, 1 => true, 2 => false, 3 => false, 4 => true, 5 => true, 6 => true, 7 => true, 8 => true, 9 => true] as $i => $ok) {
            $results->record($m, 'builtin', $base + $i * 60, $ok ? new \App\Monitoring\ProbeResult(true, 100 + $i * 10, 200) : $this->failed());
        }

        $uptime = $this->api('GET', '/monitors/'.$monitor['id'].'/uptime?range=24h', $this->owner);
        self::assertSame(200, $this->statusCode());
        self::assertSame('24h', $uptime['range']);
        self::assertEquals(80.0, $uptime['uptimePercent'], '8 of 10 minutes');
        self::assertSame(1, $uptime['outages']);
        self::assertGreaterThan(0, $uptime['downSeconds']);
        self::assertEqualsWithDelta(150.0, $uptime['responseMs']['avg'], 0.1);
        self::assertEquals(190.0, $uptime['responseMs']['p95']);
        self::assertGreaterThanOrEqual(24, count($uptime['timeline']));
        self::assertEqualsCanonicalizing(['t', 'uptimePercent', 'responseMs'], array_keys($uptime['timeline'][0]));
        foreach (['7d', '30d', '90d'] as $range) {
            self::assertSame($range, $this->api('GET', '/monitors/'.$monitor['id'].'/uptime?range='.$range, $this->owner)['range']);
        }
        $this->api('GET', '/monitors/'.$monitor['id'].'/uptime?range=1y', $this->owner);
        self::assertSame(422, $this->statusCode());
        self::assertEquals(80.0, $this->api('GET', '/monitors/'.$monitor['id'], $this->owner)['uptime24h']);
    }

    public function testRetentionPrunesOldResultsAndIsConfigurable(): void
    {
        $monitor = $this->http();
        $results = static::getContainer()->get(Results::class);
        $runner = static::getContainer()->get(MonitorRunner::class);
        $m = $this->monitor($monitor['id']);
        $now = time();
        $results->record($m, 'builtin', $now - 40 * 86400, new \App\Monitoring\ProbeResult(true, 1, 200));
        $results->record($m, 'builtin', $now - 20 * 86400, new \App\Monitoring\ProbeResult(true, 1, 200));
        $results->record($m, 'builtin', $now - 3 * 86400, new \App\Monitoring\ProbeResult(true, 1, 200));

        self::assertSame(1, $runner->prune($now), 'default retention 30 days');
        static::getContainer()->get(Settings::class)->setJson('monitoring', ['autoMonitorDomains' => false, 'resultRetentionDays' => 7]);
        self::assertSame(1, $runner->prune($now));
        self::assertSame(1, $this->api('GET', '/monitors/'.$monitor['id'].'/results', $this->owner)['total']);
    }

    public function testTlsExpiryRaisesTheEventOncePerDay(): void
    {
        $monitor = $this->http($this->owner, ['type' => 'tls_expiry', 'name' => 'TLS', 'spec' => ['host' => $this->domain->getHostname(), 'tlsWarnDays' => 14]]);
        self::assertSame(443, $monitor['spec']['port']);
        $results = static::getContainer()->get(Results::class);
        $m = $this->monitor($monitor['id']);
        $day = (int) gmmktime(10, 0, 0, 6, 1, 2030);
        $results->record($m, 'builtin', $day, new \App\Monitoring\ProbeResult(true, 20, null, null, 30));
        self::assertSame([], $this->events('monitor.tls_expiring'), 'plenty of days left');
        $m = $this->monitor($monitor['id']);
        $results->record($m, 'builtin', $day + 60, new \App\Monitoring\ProbeResult(true, 20, null, null, 9));
        $results->record($m, 'builtin', $day + 120, new \App\Monitoring\ProbeResult(true, 20, null, null, 9));
        $events = $this->events('monitor.tls_expiring');
        self::assertCount(1, $events);
        self::assertSame(9, $events[0]->getParams()['days']);
        self::assertSame('www.demo-site.test', $events[0]->getParams()['host']);
        $m = $this->monitor($monitor['id']);
        $results->record($m, 'builtin', $day + 86400, new \App\Monitoring\ProbeResult(true, 20, null, null, 8));
        self::assertCount(2, $this->events('monitor.tls_expiring'), 'again the next day');
    }

    public function testCustomersNeverSeeEachOthersMonitorsResultsOrIncidents(): void
    {
        $monitor = $this->http($this->owner, ['failuresBeforeDown' => 1]);
        $this->probe->everything($this->failed());
        static::getContainer()->get(MonitorRunner::class)->run(time() - 100);
        $incident = $this->api('GET', '/incidents', $this->owner)['items'][0];
        self::assertSame(1, $this->api('GET', '/monitors?perPage=100', $this->owner)['total']);

        foreach ([
            ['GET', '/monitors/'.$monitor['id']], ['PATCH', '/monitors/'.$monitor['id']], ['DELETE', '/monitors/'.$monitor['id']],
            ['GET', '/monitors/'.$monitor['id'].'/results'], ['GET', '/monitors/'.$monitor['id'].'/uptime'], ['POST', '/monitors/'.$monitor['id'].'/run'],
            ['GET', '/incidents/'.$incident['id']], ['POST', '/incidents/'.$incident['id'].'/acknowledge'],
        ] as [$method, $path]) {
            $this->api($method, $path, $this->other, $method === 'PATCH' ? ['name' => 'x'] : []);
            self::assertSame(404, $this->statusCode(), "{$method} {$path}");
        }
        self::assertSame(0, $this->api('GET', '/monitors', $this->other)['total']);
        self::assertSame(0, $this->api('GET', '/incidents', $this->other)['total']);
        self::assertSame(0, $this->api('GET', '/monitors?subscriptionId='.$this->environment->getSubscription()->getId(), $this->other)['total'], 'filters work inside the visible set only');
        self::assertSame(1, $this->api('GET', '/incidents', $this->operator)['total']);
        $this->api('GET', '/monitors/'.$monitor['id'], $this->operator);
        self::assertSame(200, $this->statusCode());
    }

    public function testASubscriptionMemberWithoutManageRightsCanOnlyRead(): void
    {
        $monitor = $this->http();
        $reader = $this->user('reader@example.test');
        $this->member($reader, $this->environment->getSubscription(), \App\Security\Role::Readonly);
        $this->api('GET', '/monitors/'.$monitor['id'], $reader);
        self::assertSame(200, $this->statusCode());
        $this->api('PATCH', '/monitors/'.$monitor['id'], $reader, ['name' => 'x']);
        self::assertSame(403, $this->statusCode());
        $this->api('POST', '/monitors/'.$monitor['id'].'/run', $reader);
        self::assertSame(403, $this->statusCode());
    }

    public function testTheMonitorLimitOfASubscriptionIsEnforced(): void
    {
        static::getContainer()->get(Settings::class)->setJson('monitoring', ['autoMonitorDomains' => false, 'maxMonitorsPerSubscription' => 1]);
        $this->http();
        $this->api('POST', '/monitors', $this->owner, ['name' => 'Zwei', 'type' => 'http', 'scope' => ['type' => 'domain', 'id' => $this->domain->getId()], 'spec' => ['url' => 'https://www.demo-site.test/']]);
        $this->assertProblem(409, 'monitor.limit_reached');
    }
}
