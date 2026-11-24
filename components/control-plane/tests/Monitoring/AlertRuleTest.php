<?php

declare(strict_types=1);

namespace App\Tests\Monitoring;

use App\Entity\Webhook;
use App\Event\Events;
use App\Metrics\MetricStore;
use App\Monitoring\AlertEvaluator;
use App\Notification\Delivery\DeliverWebhook;
use App\Notification\Delivery\SendNotificationMail;

/** Alert rules: validation and scope authorization, evaluation (metric, event, monitor), channels, quiet hours, test endpoint, isolation. */
final class AlertRuleTest extends MonitoringTestCase
{
    private function metricBody(array $override = []): array
    {
        return $override + [
            'name' => 'CPU hoch', 'severity' => 'warning', 'channels' => [['type' => 'inbox']],
            'condition' => ['kind' => 'metric', 'scope' => ['type' => 'environment', 'id' => $this->environment->getId()], 'metric' => 'cpu', 'operator' => 'gt', 'threshold' => 80, 'forSeconds' => 120],
        ];
    }

    private function rule(array $override = [], ?\App\Entity\User $as = null): array
    {
        $rule = $this->api('POST', '/alert-rules', $as ?? $this->owner, $this->metricBody($override));
        self::assertSame(201, $this->statusCode(), json_encode($rule));

        return $rule;
    }

    private function cpu(float $value, int $ts): void
    {
        static::getContainer()->get(MetricStore::class)->write([['scope' => 'environment', 'target' => $this->environment->getId(), 'metric' => 'cpu', 'ts' => $ts, 'value' => $value]]);
    }

    private function evaluate(int $now): array
    {
        return static::getContainer()->get(AlertEvaluator::class)->run($now);
    }

    /** @return list<object> */
    private function sent(string $class): array
    {
        $sent = static::getContainer()->get('messenger.transport.delivery')->getSent();

        return array_values(array_map(static fn ($e) => $e->getMessage(), array_filter($sent, static fn ($e) => $e->getMessage() instanceof $class)));
    }

    public function testCreateReturnsTheContractShapeAndIsAudited(): void
    {
        $rule = $this->rule();
        foreach (['id', 'name', 'condition', 'channels', 'state'] as $key) {
            self::assertArrayHasKey($key, $rule);
        }
        self::assertSame('ok', $rule['state']);
        self::assertSame(60, $rule['repeatMinutes']);
        self::assertSame($this->environment->getSubscription()->getId(), $rule['subscriptionId']);
        self::assertSame($rule['id'], $this->api('GET', '/alert-rules/'.$rule['id'], $this->owner)['id']);
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM audit_events WHERE action = 'alert.rule.created'"));
        $this->api('PATCH', '/alert-rules/'.$rule['id'], $this->owner, ['name' => 'Neu', 'enabled' => false]);
        self::assertSame('muted', $this->api('GET', '/alert-rules/'.$rule['id'], $this->owner)['state']);
        self::assertSame(1, $this->api('GET', '/alert-rules?state=muted', $this->owner)['total']);
        self::assertSame(0, $this->api('GET', '/alert-rules?enabled=true', $this->owner)['total']);
        $this->api('DELETE', '/alert-rules/'.$rule['id'], $this->owner);
        self::assertSame(204, $this->statusCode());
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM audit_events WHERE action = 'alert.rule.deleted'"));
    }

    public function testScopeAuthorization(): void
    {
        $node = $this->metricBody(['condition' => ['kind' => 'metric', 'scope' => ['type' => 'node', 'id' => $this->local->getId()], 'metric' => 'cpu', 'operator' => 'gt', 'threshold' => 90]]);
        $this->api('POST', '/alert-rules', $this->owner, $node);
        self::assertSame(403, $this->statusCode(), 'node scope: operators only');
        $platform = $this->api('POST', '/alert-rules', $this->operator, $node);
        self::assertSame(201, $this->statusCode(), json_encode($platform));
        self::assertNull($platform['subscriptionId']);

        $foreign = $this->metricBody(['condition' => ['kind' => 'metric', 'scope' => ['type' => 'environment', 'id' => $this->foreign->getId()], 'metric' => 'cpu', 'operator' => 'gt', 'threshold' => 90]]);
        $this->api('POST', '/alert-rules', $this->owner, $foreign);
        self::assertSame(404, $this->statusCode(), 'a foreign scope does not exist for the customer');
        $this->api('POST', '/alert-rules', $this->owner, $this->metricBody(['subscriptionId' => $this->foreign->getSubscription()->getId()]));
        self::assertSame(404, $this->statusCode());
        $this->api('POST', '/alert-rules', $this->owner, $this->metricBody(['condition' => ['kind' => 'metric', 'scope' => ['type' => 'environment', 'id' => $this->environment->getId()], 'metric' => 'cpu', 'operator' => 'gt', 'threshold' => 1, 'forSeconds' => 30]]));
        $this->assertProblem(422, 'validation.failed');
        $this->api('POST', '/alert-rules', $this->owner, $this->metricBody(['condition' => ['kind' => 'metric', 'scope' => ['type' => 'environment', 'id' => $this->environment->getId()], 'metric' => 'ai_tokens', 'operator' => 'gt', 'threshold' => 1]]));
        self::assertSame(422, $this->statusCode());
        $this->api('POST', '/alert-rules', $this->owner, ['name' => 'E', 'channels' => [['type' => 'inbox']], 'condition' => ['kind' => 'event', 'eventKey' => 'backup.failed', 'withinSeconds' => 300]]);
        $this->assertProblem(422, 'validation.failed');
        $this->api('POST', '/alert-rules', $this->owner, $this->metricBody(['channels' => [['type' => 'webhook', 'target' => 'missing']]]));
        $this->assertProblem(422, 'validation.failed');
    }

    public function testRulesOfOtherCustomersAreInvisible(): void
    {
        $rule = $this->rule();
        $platform = $this->api('POST', '/alert-rules', $this->operator, ['name' => 'Plattform', 'channels' => [['type' => 'inbox']], 'condition' => ['kind' => 'event', 'eventKey' => 'node.*', 'withinSeconds' => 300]]);
        self::assertSame(201, $this->statusCode(), json_encode($platform));
        foreach ([['GET', ''], ['PATCH', ''], ['DELETE', ''], ['POST', '/test']] as [$method, $suffix]) {
            $this->api($method, '/alert-rules/'.$rule['id'].$suffix, $this->other, $method === 'PATCH' ? ['name' => 'x'] : []);
            self::assertSame(404, $this->statusCode(), $method.$suffix);
            $this->api($method, '/alert-rules/'.$platform['id'].$suffix, $this->owner, $method === 'PATCH' ? ['name' => 'x'] : []);
            self::assertSame(404, $this->statusCode(), 'platform rule: '.$method.$suffix);
        }
        self::assertSame(0, $this->api('GET', '/alert-rules', $this->other)['total']);
        self::assertSame(1, $this->api('GET', '/alert-rules', $this->owner)['total']);
        self::assertSame(2, $this->api('GET', '/alert-rules', $this->operator)['total']);
    }

    public function testAMetricRuleFiresAfterForSecondsRepeatsAndResolves(): void
    {
        $rule = $this->rule(['repeatMinutes' => 5, 'channels' => [['type' => 'inbox'], ['type' => 'email']]]);
        $member = $this->user('dev@example.test');
        $this->member($member, $this->environment->getSubscription(), \App\Security\Role::Developer);
        $t = time();

        $this->cpu(95, $t);
        self::assertSame(0, $this->evaluate($t)['fired'], 'the clock starts');
        $this->cpu(95, $t + 60);
        self::assertSame(0, $this->evaluate($t + 60)['fired']);
        $this->cpu(40, $t + 90);
        $this->evaluate($t + 90); // fine again: the clock restarts
        $this->cpu(95, $t + 100);
        $this->evaluate($t + 100);
        $this->cpu(95, $t + 200);
        self::assertSame(0, $this->evaluate($t + 200)['fired']);
        $this->cpu(95, $t + 230);
        self::assertSame(1, $this->evaluate($t + 230)['fired'], '120 s in a row');
        $mails = count($this->sent(SendNotificationMail::class)); // read before the next request resets the in-memory transport

        self::assertSame('firing', $this->api('GET', '/alert-rules/'.$rule['id'], $this->owner)['state']);
        self::assertNotNull($this->api('GET', '/alert-rules/'.$rule['id'], $this->owner)['lastFiredAt']);
        $incident = $this->api('GET', '/incidents?sourceType=alert_rule', $this->owner)['items'][0];
        self::assertSame($rule['id'], $incident['sourceId']);
        self::assertSame('open', $incident['state']);
        $fired = $this->events('alert.fired');
        self::assertCount(1, $fired);
        self::assertSame(95.0, (float) $fired[0]->getParams()['value']);
        self::assertSame($incident['id'], $fired[0]->getIds()['incidentId']);
        self::assertSame(2, $mails, 'owner and developer');
        // the inbox shows it
        $inbox = $this->api('GET', '/notifications', $this->owner);
        self::assertContains('alert.fired', array_column($inbox['items'] ?? [], 'key'));

        // still breaching: repeat only after repeatMinutes
        $this->cpu(95, $t + 300);
        self::assertSame(0, $this->evaluate($t + 300)['repeated']);
        $this->cpu(95, $t + 540);
        self::assertSame(1, $this->evaluate($t + 540)['repeated']);
        self::assertCount(2, $this->events('alert.fired'));

        // acknowledged incidents stop repeating
        $this->api('POST', '/incidents/'.$incident['id'].'/acknowledge', $this->owner, ['note' => 'kümmere mich']);
        self::assertSame('acknowledged', $this->api('GET', '/incidents/'.$incident['id'], $this->owner)['state']);
        $this->cpu(95, $t + 900);
        self::assertSame(0, $this->evaluate($t + 900)['repeated']);

        $this->cpu(10, $t + 930);
        self::assertSame(1, $this->evaluate($t + 930)['resolved']);
        self::assertSame('ok', $this->api('GET', '/alert-rules/'.$rule['id'], $this->owner)['state']);
        self::assertSame('resolved', $this->api('GET', '/incidents/'.$incident['id'], $this->owner)['state']);
        $resolved = $this->events('alert.resolved');
        self::assertCount(1, $resolved);
        self::assertSame(700, $resolved[0]->getParams()['durationSeconds']);
    }

    public function testNoMeasurementNeverFiresAndLessThanWorks(): void
    {
        $this->rule(['name' => 'Tief', 'condition' => ['kind' => 'metric', 'scope' => ['type' => 'environment', 'id' => $this->environment->getId()], 'metric' => 'cpu', 'operator' => 'lt', 'threshold' => 5, 'forSeconds' => 60]]);
        $t = time();
        self::assertSame(0, $this->evaluate($t)['fired'], 'nothing measured');
        $this->cpu(1, $t);
        $this->evaluate($t);
        $this->cpu(1, $t + 70);
        self::assertSame(1, $this->evaluate($t + 70)['fired']);
    }

    public function testEventRulesCountMatchingEventsInTheirWindow(): void
    {
        $rule = $this->api('POST', '/alert-rules', $this->owner, ['name' => 'Backups', 'channels' => [['type' => 'inbox']], 'severity' => 'critical',
            'subscriptionId' => $this->environment->getSubscription()->getId(),
            'condition' => ['kind' => 'event', 'eventKey' => 'backup.*', 'minSeverity' => 'warning', 'count' => 2, 'withinSeconds' => 600]]);
        self::assertSame(201, $this->statusCode(), json_encode($rule));
        $events = static::getContainer()->get(Events::class);
        $ids = ['subscriptionId' => $this->environment->getSubscription()->getId(), 'customerId' => $this->environment->customerId()];
        $foreign = ['subscriptionId' => $this->foreign->getSubscription()->getId(), 'customerId' => $this->foreign->customerId()];

        $events->publish('backup.failed', ['environment' => 'x'], $ids);
        $events->publish('backup.failed', ['environment' => 'y'], $foreign); // another subscription: not counted
        self::assertSame(0, $this->evaluate(time())['fired'], 'one of two');
        $events->publish('backup.failed', ['environment' => 'z'], $ids);
        self::assertSame(1, $this->evaluate(time())['fired']);
        self::assertSame(0, $this->evaluate(time())['fired'], 'already firing');
        self::assertSame(1, $this->evaluate(time() + 1200)['resolved'], 'the window moved on');
    }

    public function testAMonitorRuleFiresWhileTheMonitorIsDown(): void
    {
        $monitor = $this->http($this->owner, ['failuresBeforeDown' => 1]);
        $rule = $this->api('POST', '/alert-rules', $this->owner, ['name' => 'Site down', 'channels' => [['type' => 'inbox']], 'subscriptionId' => $this->environment->getSubscription()->getId(), 'condition' => ['kind' => 'monitor', 'monitorId' => $monitor['id']]]);
        self::assertSame(201, $this->statusCode(), json_encode($rule));
        self::assertSame(0, $this->evaluate(time())['fired']);
        $this->probe->everything($this->failed());
        static::getContainer()->get(\App\Monitoring\MonitorRunner::class)->run(time());
        self::assertSame(1, $this->evaluate(time())['fired']);
        $this->api('POST', '/alert-rules', $this->other, ['name' => 'x', 'channels' => [['type' => 'inbox']], 'subscriptionId' => $this->foreign->getSubscription()->getId(), 'condition' => ['kind' => 'monitor', 'monitorId' => $monitor['id']]]);
        self::assertSame(404, $this->statusCode(), 'a foreign monitor');
    }

    public function testChannelsDeliverOnlyWhereTheRuleSaysSo(): void
    {
        $webhook = new Webhook($this->environment->getSubscription()->getId(), 'https://hooks.example.org/x', 'secret', ['*']);
        $this->em->persist($webhook);
        $this->em->flush();
        $rule = $this->rule(['channels' => [['type' => 'webhook', 'target' => $webhook->getId()]]]);
        $t = time();
        $this->cpu(95, $t);
        $this->evaluate($t);
        $this->cpu(95, $t + 130);
        $this->evaluate($t + 130);

        self::assertCount(1, $this->sent(DeliverWebhook::class));
        self::assertSame([], $this->sent(SendNotificationMail::class), 'no e-mail channel, no e-mail');
        self::assertSame([], $this->api('GET', '/notifications', $this->owner)['items'] ?? [], 'no inbox channel, nothing in the inbox');
        self::assertSame($rule['id'], $this->api('GET', '/alert-rules', $this->owner)['items'][0]['id']);
    }

    public function testQuietHoursHoldBackEverythingButCriticalAndTheInbox(): void
    {
        $notifier = static::getContainer()->get(\App\Monitoring\AlertNotifier::class);
        $quiet = ['enabled' => true, 'timezone' => 'UTC', 'from' => '00:00', 'to' => '23:59', 'days' => [], 'allowCritical' => true];
        $warning = $this->rule(['name' => 'W', 'channels' => [['type' => 'inbox'], ['type' => 'email']], 'quietHours' => $quiet]);
        $critical = $this->rule(['name' => 'C', 'severity' => 'critical', 'channels' => [['type' => 'email']], 'quietHours' => $quiet]);
        $rules = $this->em->getRepository(\App\Entity\AlertRule::class);
        $now = new \DateTimeImmutable('2030-01-02 12:00:00 UTC');

        $result = $notifier->notify($rules->find($warning['id']), 'alert.fired', ['rule' => 'W'], [], $now);
        self::assertSame(['inbox'], $result['sent'], 'e-mail held back, inbox kept');
        self::assertCount(0, $this->sent(SendNotificationMail::class));
        $result = $notifier->notify($rules->find($critical['id']), 'alert.fired', ['rule' => 'C'], [], $now);
        self::assertSame(['email'], $result['sent'], 'critical rings through');
        self::assertCount(1, $this->sent(SendNotificationMail::class));
        // a day filter that excludes the day lifts the quiet period; allowCritical false holds critical back
        $on = $this->api('PATCH', '/alert-rules/'.$critical['id'], $this->owner, ['quietHours' => ['allowCritical' => false] + $quiet]);
        self::assertFalse($on['quietHours']['allowCritical']);
        $held = $notifier->notify($this->em->getRepository(\App\Entity\AlertRule::class)->find($critical['id']), 'alert.fired', [], [], $now);
        self::assertSame([], $held['sent']);
        $other = $this->api('PATCH', '/alert-rules/'.$critical['id'], $this->owner, ['quietHours' => ['days' => [1, 7]] + $quiet]);
        self::assertSame([1, 7], $other['quietHours']['days']);
        $free = $notifier->notify($this->em->getRepository(\App\Entity\AlertRule::class)->find($critical['id']), 'alert.fired', [], [], $now); // 2030-01-02 is a Wednesday
        self::assertSame(['email'], $free['sent']);
    }

    public function testTheTestEndpointSendsATestMessageWithoutIncidentOrAlert(): void
    {
        $rule = $this->rule(['channels' => [['type' => 'inbox'], ['type' => 'email'], ['type' => 'automation']]]);
        $t = time();
        $this->cpu(97, $t);
        $result = $this->api('POST', '/alert-rules/'.$rule['id'].'/test', $this->owner);
        $mails = count($this->sent(SendNotificationMail::class));
        self::assertSame(200, $this->statusCode());
        self::assertEqualsCanonicalizing(['inbox', 'email'], $result['sent']);
        self::assertTrue($result['wouldFire']);
        self::assertSame(97.0, (float) $result['currentValue']);
        self::assertSame([['channel' => 'automation', 'code' => 'feature.not_available']], $result['failed']);
        self::assertSame(0, $this->api('GET', '/incidents', $this->owner)['total']);
        self::assertSame([], $this->events('alert.fired'));
        $test = $this->events('alert.test');
        self::assertCount(1, $test);
        self::assertTrue($test[0]->getParams()['test']);
        self::assertSame('ok', $this->api('GET', '/alert-rules/'.$rule['id'], $this->owner)['state']);
        self::assertGreaterThanOrEqual(1, $mails);

        $this->cpu(1, $t + 10);
        self::assertFalse($this->api('POST', '/alert-rules/'.$rule['id'].'/test', $this->owner)['wouldFire']);
    }

    public function testIncidentsCanBeAcknowledgedOnceAndNotAfterResolution(): void
    {
        $monitor = $this->http($this->owner, ['failuresBeforeDown' => 1]);
        $this->probe->everything($this->failed());
        $runner = static::getContainer()->get(\App\Monitoring\MonitorRunner::class);
        $runner->run(time() - 200);
        $id = $this->api('GET', '/incidents', $this->owner)['items'][0]['id'];
        $ack = $this->api('POST', '/incidents/'.$id.'/acknowledge', $this->owner, ['note' => 'Ich bin dran']);
        self::assertSame(200, $this->statusCode());
        self::assertSame('acknowledged', $ack['state']);
        self::assertSame('Ich bin dran', $ack['note']);
        self::assertSame($this->owner->getId(), $ack['acknowledgedBy']);
        $this->api('POST', '/incidents/'.$id.'/acknowledge', $this->owner);
        $this->assertProblem(409, 'incident.already_acknowledged');
        $this->probe->everything(new \App\Monitoring\ProbeResult(true, 5, 200));
        $runner->run(time() - 100);
        self::assertSame('resolved', $this->api('GET', '/incidents/'.$id, $this->owner)['state'], 'an acknowledged incident closes itself on recovery');
        $this->api('POST', '/incidents/'.$id.'/acknowledge', $this->owner);
        $this->assertProblem(409, 'incident.already_resolved');
        self::assertSame(1, $this->api('GET', '/incidents?state=resolved&sourceType=monitor&subscriptionId='.$this->environment->getSubscription()->getId(), $this->owner)['total']);
        self::assertSame($monitor['id'], $this->api('GET', '/incidents?from='.rawurlencode(gmdate('Y-m-d\TH:i:s\Z', time() - 3600)), $this->owner)['items'][0]['sourceId']);
    }
}
