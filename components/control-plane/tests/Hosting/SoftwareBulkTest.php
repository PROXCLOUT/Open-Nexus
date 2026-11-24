<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Entity\Event;
use App\Entity\Service;
use App\Nexusd\NexusdException;
use App\Software\SoftwareMaintenance;
use App\System\Settings;

final class SoftwareBulkTest extends HostingTestCase
{
    /** @return string id of a running PHP website that still runs an old patch level */
    private function phpSite(string $name = 'web', string $patch = '8.3.7'): string
    {
        $job = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => $name, 'kind' => 'website', 'website' => ['runtime' => 'php', 'php' => ['version' => '8.3']]]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $service = $this->em->find(Service::class, $job['resource']['id']);
        $spec = $service->getSpec();
        $spec['phpState'] = ['patch' => $patch];
        $service->setSpec($spec);
        $this->em->flush();

        return $service->getId();
    }

    private function sites(int $n): array
    {
        return array_map(fn (int $i) => $this->service($this->environment, 'site'.$i)->getId(), range(1, $n));
    }

    // ───────── software update centre ─────────

    public function testInventoryIsForOperatorsAndListsVersionsInUseWithWhatIsAvailable(): void
    {
        $id = $this->phpSite();
        $this->phpSite('second', '8.3.28'); // current
        $inv = $this->api('GET', '/system/software?kind=runtime', $this->operator);
        self::assertSame(200, $this->statusCode(), json_encode($inv));
        $php = array_column($inv['items'], null, 'id')['php'];
        self::assertSame(['8.3.28', '8.3.7'], array_column($php['installed'], 'version'));
        self::assertSame([1, true, '8.3.28', 'patch'], [$php['updatesAvailable'], $php['security'], $php['latest']['version'], $php['latest']['level']]);
        self::assertSame(1, $php['affectedServices']);
        self::assertContains('platform', array_column($this->api('GET', '/system/software', $this->operator)['items'], 'id'));
        $this->api('GET', '/system/software', $this->owner);
        self::assertSame(403, $this->statusCode());
        self::assertSame($id, $this->api('GET', '/software/updates?security=true', $this->operator)['items'][0]['targetId']);
    }

    public function testUpdatesAreScopedAndCustomerFriendly(): void
    {
        $id = $this->phpSite();
        $own = $this->api('GET', '/software/updates', $this->owner);
        self::assertSame(1, $own['total']);
        $u = $own['items'][0];
        self::assertSame([$id, 'service', 'runtime', '8.3.7', '8.3.28', 'patch', true, false, true], [$u['targetId'], $u['targetType'], $u['componentKind'], $u['fromVersion'], $u['toVersion'], $u['level'], $u['security'], $u['breaking'], $u['applicable']]);
        self::assertSame('software.summary.security_fix', $u['summaryKey']);
        self::assertTrue($u['autoEligible']); // security fix, default policy security_only
        self::assertSame([], $this->api('GET', '/software/updates', $this->other)['items']);
        self::assertSame(0, $this->api('GET', '/software/updates?breaking=true', $this->owner)['total']);
    }

    public function testApplyIsPlannedThenConfirmedWithTheHashAndRunsAsParentAndChild(): void
    {
        $id = $this->phpSite();
        $body = ['items' => [['targetId' => $id, 'toVersion' => '8.3.28']]];
        $plan = $this->api('POST', '/software/updates/apply', $this->owner, $body);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame('software', $plan['resource']);
        self::assertSame(['total' => 1, 'wouldChange' => 1, 'skipped' => 0, 'forbidden' => 0], $plan['totals']);
        self::assertSame(['8.3.7', '8.3.28'], [$plan['items'][0]['preview']['from'], $plan['items'][0]['preview']['to']]);
        self::assertSame('8.3.7', $this->api('GET', "/services/{$id}/php", $this->owner)['patchVersion']); // nothing changed yet

        $this->api('POST', '/software/updates/apply', $this->owner, $body + ['confirm' => true]);
        self::assertSame(422, $this->statusCode()); // the plan hash is required
        $this->api('POST', '/software/updates/apply', $this->owner, $body + ['confirm' => true, 'planHash' => str_repeat('a', 64)]);
        self::assertProblem(409, 'bulk.plan_changed');

        $parent = $this->api('POST', '/software/updates/apply', $this->owner, $body + ['confirm' => true, 'planHash' => $plan['planHash']]);
        self::assertSame(202, $this->statusCode(), json_encode($parent));
        self::assertSame('succeeded', $parent['status'], json_encode($parent));
        self::assertSame('8.3.28', $this->api('GET', "/services/{$id}/php", $this->owner)['patchVersion']);

        $op = $this->api('GET', '/bulk/operations/'.$parent['id'], $this->owner);
        self::assertSame(['software', 'apply', 'succeeded', 1], [$op['resource'], $op['action'], $op['status'], $op['totals']['succeeded']]);
        self::assertSame('succeeded', $op['items'][0]['status']);
        $child = $this->api('GET', '/jobs/'.$op['items'][0]['jobId'], $this->owner);
        self::assertSame([$parent['id'], 'php.apply'], [$child['parentJobId'], $child['type']]);
        self::assertCount(1, $this->em->getRepository(Event::class)->findBy(['dedupeKey' => 'software.update_applied:'.$op['items'][0]['jobId']]));
        self::assertSame(['bulk.run'], array_unique(array_column($this->api('GET', '/jobs?type=bulk.run', $this->operator)['items'], 'type')) ?: ['bulk.run']);

        // nothing left: a second plan has no change and cannot be confirmed
        $again = $this->api('POST', '/software/updates/apply', $this->owner, $body);
        self::assertSame('skipped', $again['items'][0]['outcome']);
        self::assertSame('software.target_not_found', $again['items'][0]['reason']['code']);
        $this->api('POST', '/software/updates/apply', $this->owner, $body + ['confirm' => true, 'planHash' => $again['planHash']]);
        self::assertProblem(409, 'bulk.nothing_to_do');
    }

    public function testApplyRefusesWhatTheSingleActionWouldRefuse(): void
    {
        $id = $this->phpSite();
        $mismatch = $this->api('POST', '/software/updates/apply', $this->owner, ['items' => [['targetId' => $id, 'toVersion' => '8.3.20']]]);
        self::assertSame(['skipped', 'update.version_changed'], [$mismatch['items'][0]['outcome'], $mismatch['items'][0]['reason']['code']]);
        $down = $this->api('POST', '/software/updates/apply', $this->owner, ['items' => [['targetId' => $id, 'toVersion' => '8.3.1']]]);
        self::assertSame('software.downgrade_forbidden', $down['items'][0]['reason']['code']);
        $trial = $this->api('POST', '/software/updates/apply', $this->owner, ['items' => [['targetId' => $id, 'toVersion' => '8.3.28']], 'trialInStaging' => true]);
        self::assertSame('software.trial_unavailable', $trial['items'][0]['reason']['code']);
        // a customer who sees nothing of it: not found, never "forbidden" (no existence leak)
        $foreign = $this->api('POST', '/software/updates/apply', $this->other, ['items' => [['targetId' => $id, 'toVersion' => '8.3.28']]]);
        self::assertSame(['skipped', 'software.target_not_found'], [$foreign['items'][0]['outcome'], $foreign['items'][0]['reason']['code']]);
        // the platform is never mixed with customer targets
        $this->api('POST', '/software/updates/apply', $this->operator, ['items' => [['targetId' => 'platform', 'toVersion' => '9.9.9'], ['targetId' => $id, 'toVersion' => '8.3.28']]]);
        self::assertProblem(422, 'software.platform_not_batchable');
        // pins hold automatic updates and need a deliberate override
        $this->api('PUT', "/subscriptions/{$this->subscription->getId()}/update-policy", $this->owner, ['pins' => [['componentId' => 'php', 'version' => '8.3.*']]]);
        self::assertSame(200, $this->statusCode());
        $pinned = $this->api('POST', '/software/updates/apply', $this->owner, ['items' => [['targetId' => $id, 'toVersion' => '8.3.28']]]);
        self::assertSame('software.pinned', $pinned['items'][0]['reason']['code']);
        $override = $this->api('POST', '/software/updates/apply', $this->owner, ['items' => [['targetId' => $id, 'toVersion' => '8.3.28']], 'overridePins' => true]);
        self::assertSame('would_change', $override['items'][0]['outcome']);
        self::assertFalse($this->api('GET', '/software/updates', $this->owner)['items'][0]['autoEligible']);
    }

    public function testPoliciesInheritTheStricterLevelAndStayUnderTheCeiling(): void
    {
        $sid = $this->subscription->getId();
        $view = $this->api('GET', "/subscriptions/{$sid}/update-policy", $this->owner);
        self::assertSame(200, $this->statusCode());
        self::assertSame([null, 'security_only', 'server', 'security_only'], [$view['policy']['auto'], $view['effective']['auto'], $view['effective']['inheritedFrom'], $view['ceiling']]);
        $this->api('PUT', "/subscriptions/{$sid}/update-policy", $this->owner, ['auto' => 'minor']);
        self::assertProblem(422, 'software.policy_exceeds_ceiling');
        $off = $this->api('PUT', "/subscriptions/{$sid}/update-policy", $this->owner, ['auto' => 'off', 'notifyDaysBefore' => 7]);
        self::assertSame(['off', 'subscription', 7], [$off['effective']['auto'], $off['effective']['inheritedFrom'], $off['policy']['notifyDaysBefore']]);

        $project = $this->environment->getProject()->getId();
        $this->api('PUT', "/projects/{$project}/update-policy", $this->owner, ['auto' => 'security_only']);
        self::assertProblem(422, 'software.policy_exceeds_ceiling'); // a project may only be stricter than its subscription
        $view = $this->api('GET', "/projects/{$project}/update-policy", $this->owner);
        self::assertSame('off', $view['effective']['auto']);

        // the operator raises the ceiling; the customer may then choose minor on purpose
        $section = $this->api('GET', '/system/settings/updates', $this->operator);
        $this->api('PATCH', '/system/settings/updates', $this->operator, ['version' => $section['version'], 'changes' => ['customerAutoMax' => 'minor']]);
        self::assertSame(200, $this->statusCode());
        $minor = $this->api('PUT', "/subscriptions/{$sid}/update-policy", $this->owner, ['auto' => 'minor']);
        self::assertSame('minor', $minor['effective']['auto']);
        $this->api('PUT', "/subscriptions/{$sid}/update-policy", $this->other, ['auto' => 'off']);
        self::assertSame(404, $this->statusCode());
        $this->api('PUT', "/subscriptions/{$sid}/update-policy", $this->owner, ['auto' => 'sometimes']);
        self::assertSame(422, $this->statusCode());
    }

    public function testPolicyDrivenUpdateIsAnnouncedFirstAndAppliedInTheWindowAfterTheNoticeTime(): void
    {
        $id = $this->phpSite();
        $this->api('PUT', '/system/maintenance', $this->operator, ['window' => ['weekday' => null, 'start' => '00:00', 'durationMinutes' => 1440, 'timezone' => 'UTC'], 'autoApplySecurity' => true]);
        self::assertSame(200, $this->statusCode());
        $maintenance = static::getContainer()->get(SoftwareMaintenance::class);
        self::assertGreaterThanOrEqual(1, $maintenance->announce());
        self::assertCount(1, $this->em->getRepository(Event::class)->findBy(['key' => 'software.update_auto_scheduled']));
        self::assertSame(0, $maintenance->autoUpdate()); // the customer has three days
        self::assertSame('8.3.7', $this->api('GET', "/services/{$id}/php", $this->owner)['patchVersion']);

        static::getContainer()->get(Settings::class)->set('software.announced.'.$id.':8.3.28', gmdate('Y-m-d\TH:i:s\Z', time() - 4 * 86400));
        self::assertSame(1, $maintenance->autoUpdate());
        self::assertSame('8.3.28', $this->api('GET', "/services/{$id}/php", $this->owner)['patchVersion']);
        self::assertSame(0, $maintenance->autoUpdate()); // done, not repeated
    }

    // ───────── bulk actions ─────────

    public function testBulkStopPlansEachItemAndRunsOneChildJobPerItem(): void
    {
        [$a, $b] = $this->sites(2);
        $this->api('POST', "/services/{$b}/stop", $this->owner, ['confirm' => true]);
        $body = ['action' => 'stop', 'ids' => [$a, $b, 'UNKNOWN']];
        $plan = $this->api('POST', '/bulk/services', $this->owner, $body);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame(['total' => 3, 'wouldChange' => 1, 'skipped' => 2, 'forbidden' => 0], $plan['totals']);
        self::assertSame(['would_change', 'skipped', 'skipped'], array_column($plan['items'], 'outcome'));
        self::assertSame(['service.not_running', 'service.not_found'], [$plan['items'][1]['reason']['code'], $plan['items'][2]['reason']['code']]);
        self::assertSame(200, $this->statusCode());
        self::assertSame('online', $this->api('GET', "/services/{$a}", $this->owner)['status']); // a plan changes nothing

        $parent = $this->api('POST', '/bulk/services', $this->owner, $body + ['confirm' => true, 'planHash' => $plan['planHash']]);
        self::assertSame(202, $this->statusCode(), json_encode($parent));
        self::assertSame('bulk.run', $parent['type']);
        $op = $this->api('GET', '/bulk/operations/'.$parent['id'], $this->owner);
        self::assertSame(['succeeded', 3, 1, 2], [$op['status'], $op['totals']['total'], $op['totals']['succeeded'], $op['totals']['skipped']]);
        self::assertSame('stopped', $this->api('GET', "/services/{$a}", $this->owner)['status']);
        $child = $this->api('GET', '/jobs/'.$op['items'][0]['jobId'], $this->owner);
        self::assertSame([$parent['id'], 'service.stop'], [$child['parentJobId'], $child['type']]);
        self::assertSame($op['id'], $this->api('GET', '/bulk/operations', $this->owner)['items'][0]['id']);
        self::assertSame(1, $this->api('GET', '/bulk/operations?resource=services&status=succeeded', $this->owner)['total']);
        self::assertSame(0, $this->api('GET', '/bulk/operations', $this->other)['total']); // not somebody else's

        $this->api('GET', '/bulk/operations/'.$parent['id'], $this->other);
        self::assertSame(404, $this->statusCode());
        $this->api('POST', '/bulk/operations/'.$parent['id'].'/cancel', $this->owner);
        self::assertProblem(409, 'bulk.not_cancelable');
        $this->api('POST', '/bulk/operations/'.$parent['id'].'/retry-failed', $this->owner);
        self::assertProblem(409, 'bulk.not_retryable');
    }

    public function testBulkNeverReachesWhatThePersonCannotSeeOrDo(): void
    {
        [$a] = $this->sites(1);
        $plan = $this->api('POST', '/bulk/services', $this->other, ['action' => 'stop', 'ids' => [$a]]);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['skipped', 'service.not_found'], [$plan['items'][0]['outcome'], $plan['items'][0]['reason']['code']]);
        $this->api('POST', '/bulk/services', $this->other, ['action' => 'stop', 'ids' => [$a], 'confirm' => true, 'planHash' => $plan['planHash']]);
        self::assertProblem(409, 'bulk.nothing_to_do');

        // a read-only member sees the service but may not stop it: forbidden in the plan, not for the whole batch
        $viewer = $this->user('viewer@example.test');
        $this->member($viewer, $this->subscription, \App\Security\Role::Readonly);
        $forbidden = $this->api('POST', '/bulk/services', $viewer, ['action' => 'stop', 'ids' => [$a]]);
        self::assertSame(['forbidden', 'auth.forbidden'], [$forbidden['items'][0]['outcome'], $forbidden['items'][0]['reason']['code']]);
        self::assertSame(1, $forbidden['totals']['forbidden']);

        $this->api('POST', '/bulk/services', $this->owner, ['action' => 'format_disk', 'ids' => [$a]]);
        self::assertProblem(422, 'bulk.action_not_allowed');
        $this->api('POST', '/bulk/services', $this->owner, ['action' => 'stop']);
        self::assertSame(422, $this->statusCode()); // ids or filter
        $this->api('POST', '/bulk/services', $this->owner, ['action' => 'stop', 'ids' => [$a], 'filter' => ['kind' => 'website']]);
        self::assertSame(422, $this->statusCode());
        $this->api('POST', '/bulk/services', $this->owner, ['action' => 'stop', 'ids' => range(1, 201)]);
        self::assertSame(422, $this->statusCode());
    }

    public function testBulkByFilterResolvesVisibleItemsOnly(): void
    {
        $this->sites(2);
        $foreign = $this->service($this->foreign, 'theirs')->getId();
        $plan = $this->api('POST', '/bulk/services', $this->owner, ['action' => 'stop', 'filter' => ['kind' => 'website']]);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame(2, $plan['totals']['total']);
        self::assertNotContains($foreign, array_column($plan['items'], 'id'));
        $none = $this->api('POST', '/bulk/services', $this->owner, ['action' => 'stop', 'filter' => ['kind' => 'database']]);
        self::assertProblem(409, 'bulk.nothing_to_do');
        self::assertNull($none['items'] ?? null);
    }

    public function testPartialFailureKeepsGoingAndRetryAndStopBehaveAsDocumented(): void
    {
        [$a, $b, $c] = $this->sites(3);
        $this->nexusd->failures['workload.stop'] = new NexusdException('policy.violation', 400);
        $body = ['action' => 'stop', 'ids' => [$a, $b, $c]];
        $plan = $this->api('POST', '/bulk/services', $this->owner, $body);
        $parent = $this->api('POST', '/bulk/services', $this->owner, $body + ['confirm' => true, 'planHash' => $plan['planHash'], 'idempotencyKey' => 'k1']);
        self::assertSame('failed', $parent['status'], json_encode($parent));
        $op = $this->api('GET', '/bulk/operations/'.$parent['id'], $this->owner);
        self::assertSame(['failed', 3, 0], [$op['status'], $op['totals']['failed'], $op['totals']['succeeded']]);
        self::assertSame('policy.violation', $op['items'][0]['error']['code']);
        self::assertNotNull($op['items'][0]['diagnosis']);

        // the same key returns the same operation
        $same = $this->api('POST', '/bulk/services', $this->owner, $body + ['confirm' => true, 'planHash' => $plan['planHash'], 'idempotencyKey' => 'k1']);
        self::assertSame($parent['id'], $same['id']);

        // retry: a new operation only for the failed items, rights and state checked again
        unset($this->nexusd->failures['workload.stop']);
        $retry = $this->api('POST', '/bulk/operations/'.$parent['id'].'/retry-failed', $this->owner);
        self::assertSame(202, $this->statusCode(), json_encode($retry));
        $new = $this->api('GET', '/bulk/operations/'.$retry['id'], $this->owner);
        self::assertSame(['succeeded', $parent['id'], 3], [$new['status'], $new['retryOf'], $new['totals']['succeeded']]);
        self::assertSame('stopped', $this->api('GET', "/services/{$c}", $this->owner)['status']);
    }

    public function testStopOnErrorDoesNotStartTheRestAndItIsReportedAsCanceled(): void
    {
        [$a, $b, $c] = $this->sites(3);
        $this->nexusd->failures['workload.restart'] = new NexusdException('policy.violation', 400);
        $body = ['action' => 'restart', 'ids' => [$a, $b, $c], 'onError' => 'stop'];
        $plan = $this->api('POST', '/bulk/services', $this->owner, $body);
        $parent = $this->api('POST', '/bulk/services', $this->owner, $body + ['confirm' => true, 'planHash' => $plan['planHash']]);
        $op = $this->api('GET', '/bulk/operations/'.$parent['id'], $this->owner);
        self::assertSame([1, 2, 'stop'], [$op['totals']['failed'], $op['totals']['canceled'], $op['onError']]);
        self::assertSame(['failed', 'canceled', 'canceled'], array_column($op['items'], 'status'));
    }

    public function testSubscriptionsCanBeSuspendedAndResumedTogetherAndOperatorsAreNeededForCustomers(): void
    {
        $other = $this->subscription($this->customerA, 'second');
        $ids = [$this->subscription->getId(), $other->getId()];
        $plan = $this->api('POST', '/bulk/subscriptions', $this->operator, ['action' => 'suspend', 'ids' => $ids]);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame(2, $plan['totals']['wouldChange']);
        $parent = $this->api('POST', '/bulk/subscriptions', $this->operator, ['action' => 'suspend', 'ids' => $ids, 'confirm' => true, 'planHash' => $plan['planHash']]);
        self::assertSame('succeeded', $parent['status'], json_encode($parent));
        self::assertSame('suspended', $this->api('GET', "/subscriptions/{$ids[1]}", $this->operator)['status']);
        $again = $this->api('POST', '/bulk/subscriptions', $this->operator, ['action' => 'suspend', 'ids' => $ids]);
        self::assertSame('subscription.suspended', $again['items'][0]['reason']['code']);
        $resume = $this->api('POST', '/bulk/subscriptions', $this->operator, ['action' => 'resume', 'ids' => $ids]);
        self::assertSame(2, $resume['totals']['wouldChange']);

        // the owner of the customer may not suspend (operator capability): forbidden per item
        $owner = $this->api('POST', '/bulk/subscriptions', $this->owner, ['action' => 'suspend', 'ids' => [$ids[1]]]);
        self::assertSame('forbidden', $owner['items'][0]['outcome']);
        $customers = $this->api('POST', '/bulk/customers', $this->owner, ['action' => 'suspend', 'ids' => [$this->customerA->getId()]]);
        self::assertSame('forbidden', $customers['items'][0]['outcome']);
        $ops = $this->api('POST', '/bulk/customers', $this->operator, ['action' => 'suspend', 'ids' => [$this->customerA->getId()]]);
        self::assertSame('would_change', $ops['items'][0]['outcome']);
    }

    public function testBulkUpdatePolicyOfManySubscriptionsAndPlanChangeValidation(): void
    {
        $other = $this->subscription($this->customerA, 'second');
        $ids = [$this->subscription->getId(), $other->getId()];
        $body = ['action' => 'set_update_policy', 'ids' => $ids, 'params' => ['policy' => ['auto' => 'off']]];
        $plan = $this->api('POST', '/bulk/subscriptions', $this->owner, $body);
        self::assertSame(2, $plan['totals']['wouldChange'], json_encode($plan));
        $parent = $this->api('POST', '/bulk/subscriptions', $this->owner, $body + ['confirm' => true, 'planHash' => $plan['planHash']]);
        self::assertSame('succeeded', $parent['status']);
        self::assertSame('off', $this->api('GET', "/subscriptions/{$ids[1]}/update-policy", $this->owner)['effective']['auto']);

        $tooHigh = $this->api('POST', '/bulk/subscriptions', $this->owner, ['action' => 'set_update_policy', 'ids' => $ids, 'params' => ['policy' => ['auto' => 'minor']]]);
        self::assertSame('software.policy_exceeds_ceiling', $tooHigh['items'][0]['reason']['code']);

        $this->api('POST', '/bulk/subscriptions', $this->owner, ['action' => 'change_plan', 'ids' => $ids]);
        self::assertSame(422, $this->statusCode()); // planId is required
        $this->api('POST', '/bulk/subscriptions', $this->owner, ['action' => 'change_plan', 'ids' => $ids, 'params' => ['planId' => 'NOPE']]);
        self::assertSame(404, $this->statusCode());
        $this->api('POST', '/bulk/subscriptions', $this->owner, ['action' => 'suspend', 'ids' => $ids, 'params' => ['planId' => 'x']]);
        self::assertSame(422, $this->statusCode()); // a parameter of another action
    }

    public function testDomainsAreVerifiedTogether(): void
    {
        $domain = $this->api('POST', "/environments/{$this->environment->getId()}/domains", $this->owner, ['hostname' => 'shop.alpha.example']);
        self::assertSame(201, $this->statusCode(), json_encode($domain));
        $plan = $this->api('POST', '/bulk/domains', $this->owner, ['action' => 'verify', 'ids' => [$domain['id']]]);
        self::assertSame(1, $plan['totals']['wouldChange'], json_encode($plan));
        $parent = $this->api('POST', '/bulk/domains', $this->owner, ['action' => 'verify', 'ids' => [$domain['id']], 'confirm' => true, 'planHash' => $plan['planHash']]);
        self::assertSame(202, $this->statusCode(), json_encode($parent));
        self::assertSame('domain.verify', $this->api('GET', '/jobs/'.$this->api('GET', '/bulk/operations/'.$parent['id'], $this->owner)['items'][0]['jobId'], $this->owner)['type']);
    }
}
