<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\Environment;
use App\Entity\User;
use App\Policy\ChecksRunner;
use App\Policy\Findings;
use App\Policy\Rules;
use App\Policy\SecurityMaintenance;
use App\Security\Role;
use App\Tests\ApiTestCase;
use Symfony\Component\Yaml\Yaml;

/** Rules (31, tighten only), overview (green only from fresh evidence), findings, exceptions, quarantine, isolation between customers. */
final class SecurityCentreTest extends ApiTestCase
{
    private User $owner;
    private User $operator;
    private Environment $environment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('owner@example.test');
        $this->operator = $this->user('op@example.test', operator: true);
        $this->environment = $this->environment($this->customer('Sec GmbH', $this->owner), 'shop');
    }

    private function runner(): ChecksRunner
    {
        return static::getContainer()->get(ChecksRunner::class);
    }

    private function layer(array $overview, string $layer): array
    {
        return array_values(array_filter($overview['layers'], static fn (array $l) => $l['layer'] === $layer))[0];
    }

    public function testTheCatalogIsTheContract(): void
    {
        $doc = file_get_contents(dirname(__DIR__, 4).'/contracts/security-rules.md');
        preg_match_all('/^\| `([a-z0-9_.]+)` \|.*?\| (e|w|o|q) \| ((?:[owe q]+)) \| (ja|nein) \|$/m', $doc, $rows, PREG_SET_ORDER);
        self::assertCount(31, Rules::ids());
        self::assertCount(31, $rows);
        $letters = ['o' => 'observe', 'w' => 'warn', 'e' => 'enforce', 'q' => 'quarantine'];
        foreach ($rows as [, $id, $default, $allowed, $exception]) {
            $rule = Rules::get($id);
            self::assertSame($letters[$default], $rule['defaultMode'], $id);
            self::assertSame(array_map(static fn (string $l) => $letters[$l], explode(' ', trim($allowed))), $rule['allowedModes'], $id);
            self::assertSame($exception === 'ja', $rule['exceptionAllowed'], $id);
        }
        $en = Yaml::parseFile(dirname(__DIR__, 2).'/translations/messages.en.yaml');
        foreach (Rules::ids() as $id) {
            foreach (['security.rule.'.$id.'.title', 'security.rule.'.$id.'.title.simple', 'finding.'.$id.'.title', 'finding.'.$id.'.what', 'finding.'.$id.'.title.simple'] as $key) {
                self::assertArrayHasKey($key, $en);
            }
        }
    }

    public function testModesOnlyTightenAndOnlyWhereAllowed(): void
    {
        $subscription = $this->environment->subscriptionId();
        $rule = fn (string $scope = '') => $this->api('GET', '/security/rules?perPage=100&layer=subscription&subscriptionId='.$subscription, $this->owner)['items'];
        self::assertSame('warn', array_values(array_filter($rule(), static fn (array $r) => $r['id'] === 'mfa.required_for_admins'))[0]['effectiveMode']);
        $set = fn (string $id, array $scope, string $mode, User $as) => $this->api('PUT', "/security/rules/{$id}/mode", $as, ['scope' => $scope, 'mode' => $mode]);
        $set('mfa.required_for_admins', ['type' => 'subscription', 'id' => $subscription], 'enforce', $this->owner);
        self::assertSame(200, $this->statusCode());
        $set('mfa.required_for_admins', ['type' => 'subscription', 'id' => $subscription], 'warn', $this->owner);
        $this->assertProblem(409, 'security.loosening_forbidden');
        $set('audit.chain_intact', ['type' => 'server'], 'observe', $this->operator);
        $this->assertProblem(422, 'security.rule_mode_not_allowed');
        $set('audit.offsite_copy', ['type' => 'server'], 'warn', $this->owner);
        self::assertSame(403, $this->statusCode(), 'only operators set the server level');
        $set('audit.offsite_copy', ['type' => 'server'], 'enforce', $this->operator);
        self::assertSame(200, $this->statusCode());
        $set('audit.offsite_copy', ['type' => 'server'], 'warn', $this->operator);
        $this->assertProblem(409, 'security.loosening_forbidden');
        // the ceiling: the server level reaches every scope, a subscription level only its own
        $other = $this->user('other@example.test');
        $otherSubscription = $this->subscription($this->customer('Other GmbH', $other), 'Other');
        $mine = array_values(array_filter($rule(), static fn (array $r) => $r['id'] === 'mfa.required_for_admins'))[0];
        self::assertSame(['enforce', 'subscription'], [$mine['effectiveMode'], $mine['effectiveFrom']]);
        $theirs = array_values(array_filter($this->api('GET', '/security/rules?perPage=100&subscriptionId='.$otherSubscription->getId(), $other)['items'], static fn (array $r) => $r['id'] === 'mfa.required_for_admins'))[0];
        self::assertSame('warn', $theirs['effectiveMode']);
        $set('mfa.required_for_admins', ['type' => 'subscription', 'id' => $otherSubscription->getId()], 'enforce', $this->owner);
        self::assertSame(404, $this->statusCode(), 'another customer\'s subscription is invisible');
        self::assertContains('policy.rule.mode_changed', array_column($this->items('/system/audit?action=policy.*', $this->operator), 'action'));
    }

    public function testTheOverviewIsGreenOnlyFromFreshEvidence(): void
    {
        $before = $this->api('GET', '/security/overview', $this->operator);
        self::assertSame(['server', 'subscription', 'project'], array_column($before['layers'], 'layer'));
        self::assertSame('unknown', $this->layer($before, 'server')['status'], 'nothing was checked yet');
        $this->runner()->runAll();
        $after = $this->api('GET', '/security/overview', $this->operator);
        $server = $this->layer($after, 'server');
        $checks = array_column($server['checks'], null, 'ruleId');
        self::assertSame('ok', $checks['audit.chain_intact']['status']);
        self::assertNotNull($checks['audit.chain_intact']['evidence']['text']);
        self::assertNotNull($checks['audit.chain_intact']['checkedAt']);
        self::assertSame('warning', $checks['audit.offsite_copy']['status'], 'no copy outside: not green');
        self::assertSame('warning', $server['status']);
        self::assertNotSame('ok', $this->layer($after, 'project')['status'], 'rules without a data source stay unknown, never green');
        // a stale result is unknown again
        $this->em->getConnection()->executeStatement("UPDATE rule_checks SET checked_at = ? WHERE rule_id = 'audit.chain_intact'", [(new \DateTimeImmutable('-3 hours'))->format('Y-m-d H:i:s')]);
        $stale = array_column($this->layer($this->api('GET', '/security/overview', $this->operator), 'server')['checks'], null, 'ruleId');
        self::assertSame('unknown', $stale['audit.chain_intact']['status']);
        // customers see their own layers only
        $customer = $this->api('GET', '/security/overview', $this->owner);
        self::assertSame(['subscription', 'project'], array_column($customer['layers'], 'layer'));
        $this->api('GET', '/security/overview?subscriptionId='.$this->subscription($this->customer('X GmbH', $this->user('x@example.test')), 'X')->getId(), $this->owner);
        self::assertSame(404, $this->statusCode());
    }

    public function testFindingsFollowTheirLifecycleAndCustomersSeeSimpleWording(): void
    {
        $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $this->runner()->runAll();
        $findings = $this->items('/security/findings?ruleId=backup.recent_and_tested', $this->operator);
        self::assertCount(1, $findings, 'a service without a tested backup violates the rule (mode warn: a finding)');
        $finding = $findings[0];
        self::assertSame(['open', 'project', 'warning', 'finding.backup.recent_and_tested.title'], [$finding['status'], $finding['layer'], $finding['severity'], $finding['titleKey']]);
        self::assertNotEmpty($finding['evidence']);
        self::assertGreaterThan(time() + 6 * 86400, strtotime($finding['dueAt'] ?? '+8 days') ?: time() + 8 * 86400);
        self::assertContains('finding.created', array_column($this->items('/notifications', $this->operator), 'key'));
        // the same finding is merged, not duplicated
        $this->runner()->runAll();
        self::assertCount(1, $this->items('/security/findings?ruleId=backup.recent_and_tested', $this->operator));
        self::assertSame(2, $this->api('GET', '/security/findings/'.$finding['id'], $this->operator)['occurrences']);

        $mine = $this->items('/security/findings', $this->owner);
        self::assertSame('finding.backup.recent_and_tested.title.simple', $mine[0]['titleKey']);
        self::assertSame([], $mine[0]['evidence'], 'no internal evidence for customers');
        $stranger = $this->user('stranger@example.test');
        $this->customer('Other GmbH', $stranger);
        self::assertSame([], $this->items('/security/findings', $stranger));
        $this->api('GET', '/security/findings/'.$finding['id'], $stranger);
        self::assertSame(404, $this->statusCode());

        $this->api('POST', '/security/findings/'.$finding['id'].'/acknowledge', $this->owner, ['note' => 'wir kümmern uns']);
        self::assertSame('acknowledged', $this->api('GET', '/security/findings/'.$finding['id'], $this->owner)['status']);
        $this->api('POST', '/security/findings/'.$finding['id'].'/remediate', $this->owner, ['actionId' => 'cell.quarantine']);
        $this->assertProblem(409, 'finding.action_invalid');
        // it closes by itself when the check passes: a backup with a passed restore test
        $backup = $this->api('POST', "/environments/{$this->environment->getId()}/backups", $this->owner, ['label' => 'x']);
        $this->em->getConnection()->executeStatement("UPDATE backups SET restore_test_result = 'passed'");
        $this->runner()->runAll();
        $closed = $this->api('GET', '/security/findings/'.$finding['id'], $this->operator);
        self::assertSame(['resolved', 'auto_cleared'], [$closed['status'], $closed['resolution']], json_encode($backup));
        // manual resolve needs a note
        $manual = static::getContainer()->get(Findings::class)->manual('operator', 'warning', 'project', ['subscriptionId' => $this->environment->subscriptionId(), 'customerId' => $this->environment->customerId()], [], [], 'x');
        $this->api('POST', '/security/findings/'.$manual->getId().'/resolve', $this->owner, ['note' => 'x']);
        self::assertSame(422, $this->statusCode());
        $this->api('POST', '/security/findings/'.$manual->getId().'/resolve', $this->owner, ['note' => 'erledigt']);
        self::assertSame('manual', $this->api('GET', '/security/findings/'.$manual->getId(), $this->owner)['resolution']);
    }

    public function testRemediationRunsTheRecommendedActionAfterAPlan(): void
    {
        $project = $this->environment->getProject();
        $finding = static::getContainer()->get(Findings::class)->report('egress.default_web_dns_only', ['customerId' => $this->environment->customerId(), 'subscriptionId' => $this->environment->subscriptionId(), 'projectId' => $project->getId()], 'warning', [], [['source' => 'test', 'text' => 'x']], 'warn', 'shop');
        $plan = $this->api('POST', '/security/findings/'.$finding->getId().'/remediate', $this->operator, ['actionId' => 'egress.tighten']);
        self::assertSame(200, $this->statusCode());
        self::assertSame('finding.remediate', $plan['action']);
        $job = $this->api('POST', '/security/findings/'.$finding->getId().'/remediate', $this->operator, ['actionId' => 'egress.tighten', 'confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame('strict', $this->api('GET', "/projects/{$project->getId()}/egress", $this->owner)['mode']);
        self::assertSame(['mode' => 'strict', 'allow' => []], array_intersect_key($this->nexusd->callsOf('cell.egress.set')[0], ['mode' => 1, 'allow' => 1]));
        self::assertSame(['resolved', 'remediated'], [$this->api('GET', '/security/findings/'.$finding->getId(), $this->operator)['status'], $this->api('GET', '/security/findings/'.$finding->getId(), $this->operator)['resolution']]);
    }

    public function testExceptionsAreTimeLimitedOwnedAndLoosenOnlyWhereAllowed(): void
    {
        $body = ['ruleId' => 'audit.offsite_copy', 'scope' => ['type' => 'server'], 'reason' => 'Kopie wird nächste Woche eingerichtet', 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 5 * 86400)];
        $this->api('POST', '/system/policy-exceptions', $this->owner, $body);
        self::assertSame(403, $this->statusCode());
        $this->api('POST', '/system/policy-exceptions', $this->operator, ['ruleId' => 'audit.chain_intact'] + $body);
        $this->assertProblem(422, 'exception.not_allowed');
        $this->api('POST', '/system/policy-exceptions', $this->operator, ['expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 91 * 86400)] + $body);
        $this->assertProblem(422, 'exception.expiry_too_far');
        $this->api('POST', '/system/policy-exceptions', $this->operator, ['reason' => 'zu kurz'] + $body);
        self::assertSame(422, $this->statusCode());
        $this->autoReauth = false;
        $this->api('POST', '/system/policy-exceptions', $this->operator, $body + ['confirm' => true]);
        $this->assertProblem(403, 'auth.reauth_required');
        $this->autoReauth = true;

        $this->runner()->runAll();
        self::assertNotEmpty($this->items('/security/findings?ruleId=audit.offsite_copy', $this->operator));
        $plan = $this->api('POST', '/system/policy-exceptions', $this->operator, $body);
        self::assertSame(200, $this->statusCode());
        self::assertTrue($plan['destructive']);
        $job = $this->api('POST', '/system/policy-exceptions', $this->operator, $body + ['confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $exception = $this->items('/system/policy-exceptions?status=active', $this->operator)[0];
        self::assertSame([$this->operator->getId(), 'server'], [$exception['owner']['id'], $exception['scope']['type']]);
        $rule = array_values(array_filter($this->items('/security/rules?layer=server', $this->operator), static fn (array $r) => $r['id'] === 'audit.offsite_copy'))[0];
        self::assertSame([1, 'observe'], [$rule['activeExceptions'], $rule['effectiveMode']]);
        $check = array_column($this->layer($this->api('GET', '/security/overview', $this->operator), 'server')['checks'], null, 'ruleId')['audit.offsite_copy'];
        self::assertSame('exception', $check['status']);
        self::assertSame([], array_filter($this->items('/security/findings?ruleId=audit.offsite_copy', $this->operator), static fn (array $f) => $f['status'] === 'open'), 'the finding closed with the exception');
        self::assertContains('policy.exception_created', array_column($this->items('/notifications', $this->operator), 'key'));

        // revoking restores the rule at once
        $this->api('DELETE', '/system/policy-exceptions/'.$exception['id'], $this->operator, ['confirm' => true]);
        self::assertSame('revoked', $this->api('GET', '/system/policy-exceptions/'.$exception['id'], $this->operator)['status']);
        self::assertNotEmpty(array_filter($this->items('/security/findings?ruleId=audit.offsite_copy', $this->operator), static fn (array $f) => $f['status'] === 'open'));
        // expiry is announced
        $this->api('POST', '/system/policy-exceptions', $this->operator, $body + ['confirm' => true]);
        $this->em->getConnection()->executeStatement('UPDATE policy_exceptions SET expires_at = ?', [(new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s')]);
        $this->em->clear();
        $ran = static::getContainer()->get(SecurityMaintenance::class)->run();
        self::assertSame(1, $ran['exceptions_expired'], json_encode($ran));
        self::assertContains('policy.exception_expired', array_column($this->items('/notifications', $this->operator), 'key'));
        self::assertSame('expired', $this->items('/system/policy-exceptions?ruleId=audit.offsite_copy&status=expired', $this->operator)[0]['status']);
    }

    public function testQuarantineFreezesKeepsEvidenceAndReleasesOnlyAfterADecision(): void
    {
        $project = $this->environment->getProject();
        $token = $this->api('POST', '/me/tokens', $this->owner, ['name' => 'ci', 'capabilities' => ['project.read'], 'subscriptionId' => $this->environment->subscriptionId()]);
        $this->api('POST', "/projects/{$project->getId()}/quarantine", $this->owner, ['reason' => 'verdächtig']);
        self::assertSame(403, $this->statusCode(), 'operators only');
        $plan = $this->api('POST', "/projects/{$project->getId()}/quarantine", $this->operator, ['reason' => 'Verdacht auf Einbruch']);
        self::assertSame(200, $this->statusCode());
        self::assertContains('plan.quarantine_network', array_column($plan['steps'], 'key'));
        $job = $this->api('POST', "/projects/{$project->getId()}/quarantine", $this->operator, ['reason' => 'Verdacht auf Einbruch', 'confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame('quarantined', $this->nexusd->cells[$this->environment->cellId()]['state']);
        self::assertSame('quarantined', $this->api('GET', "/environments/{$this->environment->getId()}", $this->owner)['status']);
        self::assertSame('quarantined', $this->api('GET', "/projects/{$project->getId()}", $this->owner)['status']);
        $this->apiWithToken('GET', '/projects', $token['token']);
        self::assertSame(401, $this->statusCode(), 'tokens of the scope are revoked');
        $this->api('POST', "/projects/{$project->getId()}/quarantine", $this->operator, ['reason' => 'nochmal', 'confirm' => true]);
        $this->assertProblem(409, 'quarantine.already_active');

        $evidence = $this->items('/security/evidence', $this->operator);
        self::assertEqualsCanonicalizing(['filesystem_snapshot', 'memory_dump'], array_column($evidence, 'type'));
        self::assertArrayNotHasKey('content', $evidence[0]);
        $this->api('GET', '/security/evidence', $this->owner);
        self::assertSame(403, $this->statusCode());
        $quarantine = $this->items('/security/quarantines', $this->operator)[0];
        self::assertSame(['active', 2], [$quarantine['status'], $quarantine['evidenceCount']]);
        $mine = $this->items('/security/quarantines', $this->owner)[0];
        self::assertSame([0, []], [$mine['evidenceCount'], $mine['timeline']], 'customers get no evidence details');
        self::assertContains('quarantine.started', array_column($this->items('/notifications', $this->owner), 'key'));
        $stranger = $this->user('stranger@example.test');
        $this->customer('Other GmbH', $stranger);
        $this->api('GET', '/security/quarantines/'.$quarantine['id'], $stranger);
        self::assertSame(404, $this->statusCode());

        // release in place: a request, then a decision by a person; at tier professional another person
        $plan = $this->em->find(\App\Entity\Subscription::class, $this->environment->subscriptionId())->getPlan();
        $plan->replace('Pro', $plan->getLimits(), \App\Entity\Isolation::Standard, false, null, null, 'professional');
        $this->em->flush();
        $job = $this->api('POST', "/projects/{$project->getId()}/quarantine/release", $this->operator, ['inPlace' => true, 'confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame('awaiting_approval', $this->api('GET', '/security/quarantines/'.$quarantine['id'], $this->operator)['status']);
        $this->api('POST', '/security/quarantines/'.$quarantine['id'].'/decision', $this->operator, ['approve' => true]);
        $this->assertProblem(403, 'quarantine.approver_must_differ');
        $second = $this->user('op2@example.test', operator: true);
        $this->autoReauth = false;
        $this->api('POST', '/security/quarantines/'.$quarantine['id'].'/decision', $second, ['approve' => true]);
        $this->assertProblem(403, 'auth.reauth_required');
        $this->autoReauth = true;
        $done = $this->api('POST', '/security/quarantines/'.$quarantine['id'].'/decision', $second, ['approve' => true]);
        self::assertSame('released', $done['status'], json_encode($done));
        self::assertSame('running', $this->nexusd->cells[$this->environment->cellId()]['state']);
        self::assertSame('active', $this->api('GET', "/environments/{$this->environment->getId()}", $this->owner)['status']);
        self::assertContains('quarantine.released', array_column($this->items('/notifications', $this->owner), 'key'));
        $this->api('POST', '/security/quarantines/'.$quarantine['id'].'/decision', $second, ['approve' => true]);
        $this->assertProblem(409, 'quarantine.not_awaiting_approval');
    }

    public function testQuarantineReleaseFromABackupComparesAndTakesOverTheCell(): void
    {
        $project = $this->environment->getProject();
        $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $backup = $this->api('POST', "/environments/{$this->environment->getId()}/backups", $this->owner, ['label' => 'clean']);
        $backupId = $backup['resource']['id'];
        $old = $this->environment->cellId();
        $this->api('POST', "/projects/{$project->getId()}/quarantine", $this->operator, ['reason' => 'Verdacht auf Einbruch', 'confirm' => true, 'evidence' => ['memory' => false]]);
        $this->api('POST', "/projects/{$project->getId()}/quarantine/release", $this->operator, ['confirm' => true]);
        $this->assertProblem(422, 'validation.failed');
        $job = $this->api('POST', "/projects/{$project->getId()}/quarantine/release", $this->operator, ['backupId' => $backupId, 'confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $quarantine = $this->items('/security/quarantines', $this->operator)[0];
        $release = $this->api('GET', '/security/quarantines/'.$quarantine['id'], $this->operator)['release'];
        self::assertSame(2, $release['comparison']['modified']);
        self::assertCount(1, $release['replacementCellIds']);
        $new = $release['replacementCellIds'][0];
        self::assertSame('quarantined', $this->nexusd->cells[$old]['state'], 'the frozen cell stays until the decision');
        $this->api('POST', '/security/quarantines/'.$quarantine['id'].'/decision', $this->user('op2@example.test', operator: true), ['approve' => true]);
        self::assertSame(200, $this->statusCode());
        self::assertSame($new, $this->api('GET', "/environments/{$this->environment->getId()}", $this->owner)['cellId'], 'the replacement cell becomes the environment cell');
        self::assertSame($new, $this->nexusd->callsOf('cell.release')[0]['replacement']);
    }

    public function testNodeIsolationNeedsAPassedBaselineToRelease(): void
    {
        $this->api('POST', '/system/nodes/'.$this->local->getId().'/quarantine', $this->owner, ['reason' => 'Verdacht auf Einbruch', 'confirm' => true]);
        self::assertSame(403, $this->statusCode());
        $job = $this->api('POST', '/system/nodes/'.$this->local->getId().'/quarantine', $this->operator, ['reason' => 'Verdacht auf Einbruch', 'confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertTrue($this->nexusd->isolated);
        self::assertSame('quarantined', $this->api('GET', '/system/nodes/'.$this->local->getId(), $this->operator)['status']);
        $this->nexusd->baselineOk = false;
        $failed = $this->api('POST', '/system/nodes/'.$this->local->getId().'/quarantine/release', $this->operator, ['confirm' => true]);
        self::assertSame(['failed', 'node.baseline_failed'], [$failed['status'], $failed['error']['code']]);
        $this->nexusd->baselineOk = true;
        $this->api('POST', '/system/nodes/'.$this->local->getId().'/quarantine/release', $this->operator, ['confirm' => true]);
        $quarantine = $this->items('/security/quarantines?scopeType=node', $this->operator)[0];
        self::assertSame('awaiting_approval', $quarantine['status']);
        $this->api('POST', '/security/quarantines/'.$quarantine['id'].'/decision', $this->user('op2@example.test', operator: true), ['approve' => true]);
        self::assertFalse($this->nexusd->isolated);
        self::assertSame('online', $this->api('GET', '/system/nodes/'.$this->local->getId(), $this->operator)['status']);
    }

    public function testNoSecurityRoleCrossesCustomers(): void
    {
        $other = $this->user('other@example.test');
        $this->customer('Other GmbH', $other);
        $this->api('POST', "/projects/{$this->environment->projectId()}/quarantine/release", $other, ['inPlace' => true]);
        self::assertSame(403, $this->statusCode());
        $this->api('GET', "/projects/{$this->environment->projectId()}/egress", $other);
        self::assertSame(404, $this->statusCode());
        $developer = $this->user('dev@example.test');
        $this->member($developer, $this->environment->getProject()->getSubscription(), Role::Developer);
        $this->api('PUT', '/security/rules/mfa.required_for_admins/mode', $developer, ['scope' => ['type' => 'subscription', 'id' => $this->environment->subscriptionId()], 'mode' => 'enforce']);
        self::assertSame(403, $this->statusCode(), 'developers read, owners and admins set modes');
    }
}
