<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Entity\User;
use App\Hosting\Dns\DnsReconcileSchedule;

/** ADR-0025 phase 2: templates, assignment to zones and subdomains, conflict rules, preview and apply without overwriting manual changes, undo. */
final class DnsTemplateTest extends HostingTestCase
{
    private function serverAddress(string $ipv4 = '8.8.8.8'): void
    {
        $node = $this->api('GET', '/system/nodes', $this->operator)['items'][0];
        $this->api('PATCH', '/system/nodes/'.$node['id'], $this->operator, ['publicIPv4' => $ipv4]);
        self::assertSame(200, $this->statusCode());
    }

    /** @param list<array<string, mixed>> $records @return array<string, mixed> */
    private function template(string $name, array $records, array $more = []): array
    {
        $t = $this->api('POST', '/dns/templates', $this->operator, ['name' => $name, 'records' => $records] + $more);
        self::assertSame(201, $this->statusCode(), json_encode($t));

        return $t;
    }

    /** @return array<string, mixed> */
    private function rule(string $type, string $name, string $content, string $scope = 'apex', array $more = []): array
    {
        return ['type' => $type, 'name' => $name, 'content' => $content, 'scope' => $scope] + $more;
    }

    /** @return array<string, mixed> */
    private function assign(array $zone, array $template, ?string $host = null, string $mode = 'inherit', ?User $as = null): array
    {
        $a = $this->api('POST', "/dns/zones/{$zone['id']}/templates", $as ?? $this->owner, ['templateId' => $template['id'], 'mode' => $mode] + ($host === null ? [] : ['host' => $host]));
        self::assertSame(201, $this->statusCode(), json_encode($a));

        return $a;
    }

    /** @return array<string, mixed> */
    private function preview(array $zone, bool $removeObsolete = false): array
    {
        $p = $this->api('POST', "/dns/zones/{$zone['id']}/template-preview", $this->owner, ['removeObsolete' => $removeObsolete]);
        self::assertSame(200, $this->statusCode(), json_encode($p));

        return $p;
    }

    /** @return array<string, mixed> the finished job */
    private function applyTemplates(array $zone, bool $removeObsolete = false): array
    {
        $job = $this->api('POST', "/dns/zones/{$zone['id']}/apply-template", $this->owner, ['confirm' => true, 'removeObsolete' => $removeObsolete]);
        self::assertSame('succeeded', $job['status'], json_encode($job));

        return $job;
    }

    /** @return list<string> "action type name" of the changes, sorted */
    private function lines(array $preview, ?string $action = null): array
    {
        $lines = [];
        foreach ($preview['changes'] as $c) {
            $action === null || $c['action'] === $action ? $lines[] = $c['action'].($c['reason'] === null ? '' : '('.$c['reason'].')').' '.$c['type'].' '.$c['name'] : null;
        }
        sort($lines);

        return $lines;
    }

    /** @return array<string, array<string, mixed>> "TYPE name" => record */
    private function records(array $zone): array
    {
        $out = [];
        foreach ($this->api('GET', "/dns/zones/{$zone['id']}/records?perPage=100", $this->owner)['items'] as $r) {
            $out[$r['type'].' '.$r['name'].($r['type'] === 'TXT' ? ' '.$r['value'] : '')] = $r;
        }

        return $out;
    }

    public function testBuiltInTemplatesAreVisibleToCustomersAndUnchangeableButCopyable(): void
    {
        $list = $this->api('GET', '/dns/templates', $this->owner);
        self::assertSame(['Cloudflare-Tunnel', 'Mail', 'Standard-Hosting', 'Statische Website', 'WordPress'], array_column($list['items'], 'name'));
        self::assertSame([true, 'global', 1], [$list['items'][0]['isBuiltin'], $list['items'][0]['scope'], $list['items'][0]['version']]);
        self::assertSame(0, $list['items'][2]['zoneCount'], 'customers never see usage counts');

        $this->api('POST', '/dns/templates', $this->owner, ['name' => 'Mine', 'records' => []]);
        self::assertSame(403, $this->statusCode(), 'operators write templates');
        $standard = $list['items'][2];
        $this->api('PATCH', '/dns/templates/'.$standard['id'], $this->operator, ['name' => 'X']);
        $this->assertProblem(409, 'dns.template_builtin');
        $this->api('DELETE', '/dns/templates/'.$standard['id'], $this->operator, ['confirm' => true]);
        $this->assertProblem(409, 'dns.template_builtin');

        $copy = $this->api('POST', "/dns/templates/{$standard['id']}/copy", $this->operator, ['name' => 'Mein Hosting']);
        self::assertSame([201, 'custom', false, false, 1], [$this->statusCode(), $copy['kind'], $copy['isBuiltin'], $copy['isDefault'], $copy['version']]);
        self::assertSame($standard['records'], $copy['records']);
        $this->api('POST', "/dns/templates/{$standard['id']}/copy", $this->operator, ['name' => 'Mein Hosting']);
        $this->assertProblem(409, 'dnstemplate.exists');
    }

    public function testRulesAreValidatedOnTheServer(): void
    {
        $bad = [
            [$this->rule('MX', '@', 'mail.example.org', 'all_subdomains', ['priority' => 10]), 422, 'dns.template_scope_forbidden'],
            [$this->rule('TXT', '@', 'v=spf1 -all', 'all_subdomains'), 422, 'dns.template_scope_forbidden'],
            [$this->rule('A', '@', '{{NOPE}}'), 422, 'dns.template_invalid'],
            [$this->rule('A', '@', '1.2.3.4', 'selected_subdomains'), 422, 'dns.template_invalid'],
            [$this->rule('MX', '@', 'mail.example.org'), 422, 'dns.template_invalid'],
            [$this->rule('BOGUS', '@', 'x'), 422, 'dns.template_invalid'],
            [$this->rule('NS', '@', 'ns.example.org'), 422, 'dns.template_invalid'],
        ];
        foreach ($bad as [$rule, $status, $code]) {
            $this->api('POST', '/dns/templates', $this->operator, ['name' => 'Bad', 'records' => [$rule]]);
            $this->assertProblem($status, $code);
        }
        $this->api('POST', '/dns/templates', $this->operator, ['name' => 'Bad', 'scope' => 'customer', 'records' => []]);
        self::assertSame(422, $this->statusCode(), 'customer scope needs a customer');
        $ok = $this->template('Gut', [$this->rule('A', '@', '{{ SERVER_IPV4 }}'), $this->rule('MX', '@', '{{MAIL_HOST}}', 'apex', ['priority' => 10]), $this->rule('CNAME', 'blog', '{{DOMAIN}}', 'all_subdomains')]);
        self::assertCount(3, $ok['records']);
    }

    public function testPreviewThenApplyCreatesTemplateRecordsAndIsRepeatableWithoutChanges(): void
    {
        $this->serverAddress();
        $zone = $this->zone(template: false);
        $standard = $this->api('GET', '/dns/templates', $this->owner)['items'][2];
        $this->assign($zone, $standard);
        self::assertSame([], array_keys($this->records($zone)) === [] ? [] : array_filter(array_keys($this->records($zone)), static fn (string $k) => !str_starts_with($k, 'NS ')), 'assigning creates nothing');

        $plan = $this->api('POST', "/dns/zones/{$zone['id']}/apply-template", $this->owner);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['plan.dns_template_summary', ['add' => 2, 'update' => 0, 'skip' => 0]], [$plan['steps'][0]['key'], $plan['steps'][0]['params']]);
        $preview = $this->preview($zone);
        self::assertSame(['create A alpha.example', 'create CNAME www.alpha.example'], $this->lines($preview));
        self::assertSame(['create' => 2, 'update' => 0, 'delete' => 0, 'skipped' => 0], $preview['summary']);

        $job = $this->applyTemplates($zone);
        self::assertSame([2, 0, 0], [$job['result']['created'], $job['result']['updated'], $job['result']['deleted']]);
        $records = $this->records($zone);
        self::assertSame(['8.8.8.8', 'template', $standard['id'], 1, false, true], [$records['A alpha.example']['value'], $records['A alpha.example']['origin'], $records['A alpha.example']['templateId'], $records['A alpha.example']['templateVersion'], $records['A alpha.example']['isCustom'], $records['A alpha.example']['syncEnabled']]);
        self::assertSame('alpha.example', $records['CNAME www.alpha.example']['value']);
        self::assertSame('applied', $records['A alpha.example']['state']);
        self::assertArrayHasKey('alpha.example|A', $this->nexusd->hosting->zones['alpha.example']['rrsets'], 'written to the provider');

        self::assertSame(['skipped(exists) A alpha.example', 'skipped(exists) CNAME www.alpha.example'], $this->lines($this->preview($zone)));
        $again = $this->applyTemplates($zone);
        self::assertSame([0, 0, 0, 2], [$again['result']['created'], $again['result']['updated'], $again['result']['deleted'], $again['result']['skipped']]);
    }

    public function testManualChangesLockedAndExcludedRecordsAreNeverOverwrittenAndTheSyncCanBeUndone(): void
    {
        $this->serverAddress();
        $zone = $this->zone(template: false);
        $tpl = $this->template('Web', [$this->rule('A', '@', '203.0.113.10'), $this->rule('A', 'app', '203.0.113.11'), $this->rule('A', 'shop', '203.0.113.12'), $this->rule('A', 'api', '203.0.113.13'), $this->rule('TXT', '@', 'template-owned')]);
        $this->assign($zone, $tpl);
        $this->applyTemplates($zone);
        $records = $this->records($zone);

        // the customer changes one record by hand; the operator locks another and excludes a third
        $custom = $this->api('PATCH', "/dns/zones/{$zone['id']}/records/{$records['A alpha.example']['id']}", $this->owner, ['ttl' => 900]);
        self::assertSame([true, 'template'], [$custom['isCustom'], $custom['origin']]);
        $this->api('PATCH', "/dns/zones/{$zone['id']}/records/{$records['A app.alpha.example']['id']}", $this->operator, ['isLocked' => true]);
        $this->api('PATCH', "/dns/zones/{$zone['id']}/records/{$records['A shop.alpha.example']['id']}", $this->owner, ['syncEnabled' => false]);

        // version 2 of the template: every address changes, one rule is gone
        $v2 = $this->api('PATCH', '/dns/templates/'.$tpl['id'], $this->operator, ['records' => [$this->rule('A', '@', '203.0.113.20'), $this->rule('A', 'app', '203.0.113.21'), $this->rule('A', 'shop', '203.0.113.22'), $this->rule('A', 'api', '203.0.113.23')]]);
        self::assertSame(2, $v2['version']);
        $preview = $this->preview($zone);
        self::assertSame([
            'skipped(excluded) A shop.alpha.example',
            'skipped(locked) A app.alpha.example',
            'skipped(manual_change) A alpha.example',
            'skipped(obsolete_kept) TXT alpha.example',
            'update A api.alpha.example',
        ], $this->lines($preview));
        $before = $this->records($zone);
        $this->applyTemplates($zone);
        $after = $this->records($zone);
        self::assertSame($before['A alpha.example']['value'], $after['A alpha.example']['value'], 'the manual change stays');
        self::assertSame(900, $after['A alpha.example']['ttl']);
        self::assertSame($before['A app.alpha.example']['value'], $after['A app.alpha.example']['value']);
        self::assertSame($before['A shop.alpha.example']['value'], $after['A shop.alpha.example']['value']);
        self::assertSame(['203.0.113.23', 2], [$after['A api.alpha.example']['value'], $after['A api.alpha.example']['templateVersion']]);
        self::assertArrayHasKey('TXT alpha.example template-owned', $after, 'obsolete records stay unless asked');
        self::assertFalse($after['A api.alpha.example']['isCustom'], 'a sync is not a manual change');

        // removing what a template no longer wants needs the explicit flag, and still spares the protected ones
        self::assertSame(['delete TXT alpha.example'], $this->lines($this->preview($zone, true), 'delete'), 'the obsolete record can go with the flag');
        $plan = $this->api('POST', "/dns/zones/{$zone['id']}/apply-template", $this->owner, ['removeObsolete' => true]);
        self::assertSame([true], [$plan['destructive']]);
        $this->applyTemplates($zone, true);
        self::assertArrayNotHasKey('TXT alpha.example template-owned', $this->records($zone));

        // undo: the snapshot before the last sync brings the TXT record back
        $snapshots = $this->api('GET', "/dns/zones/{$zone['id']}/snapshots", $this->owner);
        self::assertSame(['template_sync', 'template_sync', 'template_sync'], array_column($snapshots['items'], 'reason'));
        $job = $this->api('POST', "/dns/zones/{$zone['id']}/snapshots/{$snapshots['items'][0]['id']}/restore", $this->owner, ['confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertArrayHasKey('TXT alpha.example template-owned', $this->records($zone));
    }

    public function testSubdomainsInheritSelectedRulesAndTakeSpecificHostnames(): void
    {
        $this->serverAddress();
        $zone = $this->zone(template: false);
        $tpl = $this->template('Sub', [
            $this->rule('A', '@', '203.0.113.1'),
            $this->rule('CNAME', 'www', '{{ROOT_DOMAIN}}', 'all_subdomains'),
            $this->rule('TXT', '@', 'only-shop', 'selected_subdomains', ['hosts' => ['shop']]),
            $this->rule('A', '@', '203.0.113.9', 'specific_hostname', ['hosts' => ['api', 'beta.alpha.example']]),
        ]);
        $this->assign($zone, $tpl);
        $this->assign($zone, $tpl, 'shop.alpha.example');
        $this->assign($zone, $tpl, 'blog.alpha.example');
        $this->api('POST', "/dns/zones/{$zone['id']}/templates", $this->owner, ['templateId' => $tpl['id'], 'host' => 'blog.alpha.example']);
        $this->assertProblem(409, 'dns.template_assigned');
        $this->api('POST', "/dns/zones/{$zone['id']}/templates", $this->owner, ['templateId' => $tpl['id'], 'host' => 'x.other.example']);
        $this->assertProblem(422, 'validation.failed');

        self::assertSame([
            'create A alpha.example', 'create A api.alpha.example', 'create A beta.alpha.example',
            'create CNAME www.blog.alpha.example', 'create CNAME www.shop.alpha.example', 'create TXT shop.alpha.example',
        ], $this->lines($this->preview($zone)));
        $this->applyTemplates($zone);
        $records = $this->records($zone);
        self::assertSame('alpha.example', $records['CNAME www.shop.alpha.example']['value']);
        self::assertArrayNotHasKey('TXT blog.alpha.example only-shop', $records, 'the other subdomain does not get the selected rule');
        self::assertArrayNotHasKey('CNAME www.alpha.example', $records, 'all_subdomains is not for the apex');

        // unassigning keeps the records
        $assignments = $this->api('GET', "/dns/zones/{$zone['id']}/templates", $this->owner)['items'];
        self::assertCount(3, $assignments);
        $this->api('DELETE', "/dns/zones/{$zone['id']}/templates/{$assignments[2]['id']}", $this->owner);
        self::assertSame(204, $this->statusCode());
        self::assertArrayHasKey('CNAME www.blog.alpha.example', $this->records($zone));
    }

    public function testConflictRulesAreDeterministic(): void
    {
        $this->serverAddress();
        $zone = $this->zone(template: false);
        $inherited = $this->template('Inherited', [$this->rule('A', 'www', '203.0.113.1'), $this->rule('CNAME', 'cdn', 'edge.example.org'), $this->rule('A', 'cdn', '203.0.113.5')]);
        $override = $this->template('Override', [$this->rule('A', 'www', '203.0.113.2')]);
        $this->assign($zone, $inherited);
        $this->assign($zone, $override, null, 'override');
        // a record the customer made by hand beats every template rule
        $this->api('POST', "/dns/zones/{$zone['id']}/records", $this->owner, ['name' => 'manual', 'type' => 'A', 'value' => '203.0.113.7']);
        $byHand = $this->template('ByHand', [$this->rule('A', 'manual', '203.0.113.8'), $this->rule('CNAME', 'manual', 'x.example.org')]);
        $this->assign($zone, $byHand);

        $preview = $this->preview($zone);
        self::assertSame([
            'create A cdn.alpha.example',
            'create A www.alpha.example',
            'skipped(conflict) CNAME cdn.alpha.example',
            'skipped(conflict) CNAME manual.alpha.example',
            'skipped(manual_change) A manual.alpha.example',
            'skipped(overridden) A www.alpha.example',
        ], $this->lines($preview), 'equal rank: the CNAME gives way; an override rule wins; an explicit record wins');
        $www = array_values(array_filter($preview['changes'], static fn (array $c) => $c['name'] === 'www.alpha.example' && $c['action'] === 'create'))[0];
        self::assertSame('203.0.113.2', $www['value']);
        $this->applyTemplates($zone);
        self::assertSame('203.0.113.2', $this->records($zone)['A www.alpha.example']['value']);
        self::assertSame('203.0.113.7', $this->records($zone)['A manual.alpha.example']['value']);
    }

    public function testUnresolvedVariablesStopTheSyncWithAnUnderstandableError(): void
    {
        $zone = $this->zone(template: false);
        $mail = array_values(array_filter($this->api('GET', '/dns/templates', $this->owner)['items'], static fn (array $t) => $t['kind'] === 'mail'))[0];
        $this->assign($zone, $mail);
        $before = count($this->records($zone));
        $this->api('POST', "/dns/zones/{$zone['id']}/template-preview", $this->owner, []);
        $this->assertProblem(422, 'dns.template_variable_unresolved');
        self::assertSame('MAIL_HOST', $this->lastProblem()['params']['variable']);
        $this->api('POST', "/dns/zones/{$zone['id']}/apply-template", $this->owner, ['confirm' => true]);
        $this->assertProblem(422, 'dns.template_variable_unresolved');
        self::assertCount($before, $this->records($zone), 'nothing was changed');
    }

    public function testVisibilityPinnedVersionsAndArchiving(): void
    {
        $this->serverAddress();
        $zone = $this->zone(template: false);
        $mine = $this->template('Alpha only', [$this->rule('A', 'a1', '203.0.113.1')], ['scope' => 'customer', 'customerId' => $this->customerA->getId()]);
        $theirs = $this->template('Beta only', [$this->rule('A', 'b1', '203.0.113.2')], ['scope' => 'customer', 'customerId' => $this->foreign->getSubscription()->customerId()]);
        $names = array_column($this->api('GET', '/dns/templates?perPage=50', $this->owner)['items'], 'name');
        self::assertContains('Alpha only', $names);
        self::assertNotContains('Beta only', $names);
        self::assertContains('Beta only', array_column($this->api('GET', '/dns/templates?perPage=50', $this->operator)['items'], 'name'));
        $this->api('GET', '/dns/templates/'.$theirs['id'], $this->owner);
        self::assertSame(404, $this->statusCode());
        $this->api('POST', "/dns/zones/{$zone['id']}/templates", $this->owner, ['templateId' => $theirs['id']]);
        $this->assertProblem(404, 'dnstemplate.not_found');

        $this->api('PATCH', '/dns/templates/'.$mine['id'], $this->operator, ['records' => [$this->rule('A', 'a1', '203.0.113.1'), $this->rule('A', 'a2', '203.0.113.3')]]);
        $pinned = $this->api('POST', "/dns/zones/{$zone['id']}/templates", $this->owner, ['templateId' => $mine['id'], 'pinnedVersion' => 1]);
        self::assertSame([1, 2], [$pinned['pinnedVersion'], $pinned['templateVersion']]);
        self::assertSame(['create A a1.alpha.example'], $this->lines($this->preview($zone)), 'the pinned version 1 has one rule');
        $this->api('POST', "/dns/zones/{$zone['id']}/templates", $this->owner, ['templateId' => $mine['id'], 'host' => 'sub.alpha.example', 'pinnedVersion' => 9]);
        self::assertSame(422, $this->statusCode());

        $plan = $this->api('DELETE', '/dns/templates/'.$mine['id'], $this->operator);
        self::assertSame(['plan.dns_template_archive', 1], [$plan['steps'][0]['key'], $plan['steps'][0]['params']['zones']]);
        $this->api('DELETE', '/dns/templates/'.$mine['id'], $this->operator, ['confirm' => true]);
        self::assertSame(204, $this->statusCode());
        self::assertNotContains('Alpha only', array_column($this->api('GET', '/dns/templates?perPage=50', $this->owner)['items'], 'name'));
        self::assertCount(1, $this->api('GET', "/dns/zones/{$zone['id']}/templates", $this->owner)['items'], 'existing assignments stay');
        $this->api('GET', "/dns/zones/{$zone['id']}/templates", $this->other);
        self::assertSame(404, $this->statusCode());
    }

    public function testTheDefaultTemplateIsAssignedAndAppliedToNewZones(): void
    {
        $this->serverAddress();
        $this->template('Standard der Anlage', [$this->rule('A', '@', '{{SERVER_IPV4}}'), $this->rule('CNAME', 'www', '{{DOMAIN}}')], ['isDefault' => true]);
        $zone = $this->zone('fresh.example');
        $records = $this->records($zone);
        self::assertSame(['8.8.8.8', 'template'], [$records['A fresh.example']['value'], $records['A fresh.example']['origin']]);
        self::assertCount(1, $this->api('GET', "/dns/zones/{$zone['id']}/templates", $this->owner)['items']);
        $other = $this->template('Zweite Vorgabe', [$this->rule('A', '@', '203.0.113.3')], ['isDefault' => true]);
        $defaults = array_filter($this->api('GET', '/dns/templates?perPage=50', $this->operator)['items'], static fn (array $t) => $t['isDefault']);
        self::assertSame([$other['id']], array_column(array_values($defaults), 'id'), 'only one default');
    }

    public function testThePeriodicAbgleichQueuesOnlyDueZonesOfProvidersWithAnApi(): void
    {
        $this->api('POST', '/dns/providers', $this->operator, ['name' => 'CF', 'type' => 'cloudflare', 'apiToken' => 'cf-token-abcdef', 'isDefault' => true]);
        $job = $this->api('POST', '/dns/zones', $this->owner, ['domain' => 'cf.example', 'subscriptionId' => $this->subscription->getId(), 'applyTemplate' => false]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $schedule = static::getContainer()->get(DnsReconcileSchedule::class);
        self::assertSame(0, $schedule->run(), 'just reconciled by the creation');
        self::assertSame(1, $schedule->run(new \DateTimeImmutable('+7 hours')));
    }
}
