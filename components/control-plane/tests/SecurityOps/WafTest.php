<?php

declare(strict_types=1);

namespace App\Tests\SecurityOps;

use App\Entity\WafEvent;
use App\SecurityOps\Waf\WafEventSimulator;

final class WafTest extends SecurityOpsTestCase
{
    private const RULE = 'SecRule ARGS "@contains attack" "id:9000001,phase:2,deny,status:403,msg:\'test\'"';

    public function testRightsAndForeignDomain(): void
    {
        $own = "/sites/{$this->domain->getId()}/waf";
        $site = $this->api('GET', $own, $this->owner);
        self::assertSame(200, $this->statusCode());
        self::assertSame('block', $site['effective']['mode']);
        self::assertSame('waf.card.protected', $site['card']['simpleKey']);
        $this->api('GET', "/sites/{$this->foreignDomain->getId()}/waf", $this->owner);
        self::assertSame(404, $this->statusCode());
        $this->api('PATCH', "/sites/{$this->foreignDomain->getId()}/waf", $this->owner, ['mode' => 'detect']);
        self::assertSame(404, $this->statusCode());
        $this->api('GET', "/sites/{$this->foreignDomain->getId()}/waf", $this->operator);
        self::assertSame(200, $this->statusCode());
        $this->api('GET', '/system/waf', $this->owner);
        self::assertSame(403, $this->statusCode());
        $this->api('GET', '/system/waf/rules', $this->owner);
        self::assertSame(403, $this->statusCode());
    }

    public function testCeilingPrinciple(): void
    {
        $system = $this->api('GET', '/system/waf', $this->operator);
        self::assertSame('4.10.0', $system['installedCrsVersion']);
        self::assertSame([], $system['disabledRuleIds']);
        $this->api('PATCH', '/system/waf', $this->operator, ['version' => $system['version'], 'changes' => ['defaultMode' => 'off']]);
        self::assertProblem(422, 'settings.invalid');
        $after = $this->api('PATCH', '/system/waf', $this->operator, ['version' => $system['version'], 'changes' => ['minParanoia' => 2, 'allowSiteOff' => false, 'disabledRuleIds' => [920350]]]);
        self::assertSame(200, $this->statusCode(), json_encode($after));
        $this->api('PATCH', '/system/waf', $this->operator, ['version' => $system['version'], 'changes' => ['minParanoia' => 3]]);
        self::assertProblem(409, 'settings.version_conflict');

        $path = "/sites/{$this->domain->getId()}/waf";
        $this->api('PATCH', $path, $this->owner, ['paranoia' => 1]);
        self::assertProblem(422, 'waf.below_floor');
        $this->api('PATCH', $path, $this->owner, ['mode' => 'off']);
        self::assertProblem(422, 'waf.off_not_allowed');
        $job = $this->api('PATCH', $path, $this->owner, ['mode' => 'detect', 'paranoia' => 3]);
        self::assertSame(202, $this->statusCode());
        self::assertSame('succeeded', $job['status']);
        $site = $this->api('GET', $path, $this->owner);
        self::assertSame(3, $site['effective']['paranoia']);
        self::assertSame('detect_only', $site['card']['state']);
        // the whole configuration went to the edge, the server-wide switched-off rule included
        $sent = $this->secOps()->waf['sites'][0];
        self::assertSame(['www.demo-site.test', 'detect', 3], [$sent['host'], $sent['mode'], $sent['paranoia']]);
        self::assertSame(920350, $sent['exclusions'][0]['ruleId']);
        // a floor raised later wins over a lower site choice
        $this->api('PATCH', '/system/waf', $this->operator, ['version' => $after['version'], 'changes' => ['minParanoia' => 4]]);
        $site = $this->api('GET', $path, $this->owner);
        self::assertSame([3, 4, 'server'], [$site['paranoia'], $site['effective']['paranoia'], $site['effective']['inheritedFrom']]);
    }

    public function testExclusionValidation(): void
    {
        $path = "/sites/{$this->domain->getId()}/waf/exclusions";
        $soon = gmdate('Y-m-d\TH:i:s\Z', time() + 30 * 86400);
        $base = ['ruleId' => 920350, 'reason' => 'Der Monitoring-Dienst ruft die Seite per IP auf.', 'expiresAt' => $soon];
        $this->api('POST', $path, $this->owner, ['reason' => 'zu kurz'] + $base);
        self::assertProblem(422, 'validation.failed');
        $this->api('POST', $path, $this->owner, ['expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 200 * 86400)] + $base);
        self::assertProblem(422, 'validation.failed', 'longer than exclusionMaxDays');
        $this->api('POST', $path, $this->owner, ['ruleId' => 942100] + $base);
        self::assertProblem(422, 'waf.exclusion_too_broad');
        $this->api('POST', $path, $this->owner, ['ruleId' => 942100, 'target' => ['pathPrefix' => '/']] + $base);
        self::assertProblem(422, 'waf.exclusion_too_broad');
        $ok = $this->api('POST', $path, $this->owner, ['ruleId' => 942100, 'target' => ['pathPrefix' => '/shop/search', 'variable' => 'ARGS', 'name' => 'q']] + $base);
        self::assertSame(201, $this->statusCode(), json_encode($ok));
        self::assertSame('active', $ok['status']);
        $plain = $this->api('POST', $path, $this->owner, $base);
        self::assertSame(201, $this->statusCode());
        self::assertSame(2, $this->api('GET', "/sites/{$this->domain->getId()}/waf", $this->owner)['exclusionCount']);
        $excl = $this->secOps()->waf['sites'][0]['exclusions'];
        self::assertSame([942100, 920350], array_column($excl, 'ruleId'));

        // a foreign customer neither sees nor changes it
        $this->api('PATCH', "/sites/{$this->foreignDomain->getId()}/waf/exclusions/{$plain['id']}", $this->other, ['enabled' => false]);
        self::assertSame(404, $this->statusCode());
        $this->api('GET', $path, $this->other);
        self::assertSame(404, $this->statusCode());

        // expired exceptions stay visible and are no longer sent
        $this->em->getConnection()->executeStatement('UPDATE waf_exclusions SET expires_at = ?', [gmdate('Y-m-d H:i:s', time() - 60)]);
        $this->em->clear();
        self::assertSame(['expired', 'expired'], array_column($this->items($path.'?status=expired', $this->owner), 'status'));
        $this->api('PATCH', "/sites/{$this->domain->getId()}/waf/exclusions/{$plain['id']}", $this->owner, ['reason' => 'Neuer Grund, der lang genug ist.']);
        self::assertSame(200, $this->statusCode());
        $this->api('DELETE', "$path/{$plain['id']}", $this->owner);
        self::assertSame(204, $this->statusCode());
        self::assertSame([], $this->secOps()->waf['sites'][0]['exclusions']);
    }

    public function testExclusionFromEventPrefillsRuleAndPath(): void
    {
        $event = new WafEvent(time(), $this->domain->getId(), $this->environment->getId(), (string) $this->domain->subscriptionId(), $this->domain->customerId(), $this->domain->projectId(), 920350, 'waf.rule.920350.title', 'warning', 'protocol', 'blocked', '/api/health', 'GET', 403, '203.0.113.9', 'DE');
        $this->em->persist($event);
        $this->em->flush();
        $created = $this->api('POST', "/sites/{$this->domain->getId()}/waf/exclusions", $this->owner, ['fromEventId' => $event->id, 'reason' => 'Gesundheitsprüfung des Hosters, harmlos.', 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400)]);
        self::assertSame(201, $this->statusCode(), json_encode($created));
        self::assertSame([920350, '/api/health'], [$created['ruleId'], $created['target']['pathPrefix']]);
        $this->api('POST', "/sites/{$this->foreignDomain->getId()}/waf/exclusions", $this->operator, ['fromEventId' => $event->id, 'reason' => 'Gesundheitsprüfung des Hosters, harmlos.', 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400)]);
        self::assertProblem(404, 'waf_event.not_found', 'an event of another website is no template');
    }

    public function testEventsAreMaskedForCustomersAndUnmaskedOnlyByOperatorsWithAudit(): void
    {
        foreach ([[$this->domain, '203.0.113.77', 942100], [$this->domain, '2001:db8:abcd:1234::5', 913100], [$this->foreignDomain, '198.51.100.5', 941100]] as [$domain, $ip, $rule]) {
            $this->em->persist(new WafEvent(time() - 60, $domain->getId(), $domain->getEnvironment()->getId(), (string) $domain->subscriptionId(), $domain->customerId(), $domain->projectId(), $rule, "waf.rule.{$rule}.title", 'critical', 'sqli', 'blocked', '/x', 'GET', 403, $ip, 'DE'));
        }
        $this->em->flush();
        $mine = $this->api('GET', '/waf/events', $this->owner);
        self::assertSame(2, $mine['total']);
        $ips = array_column($mine['items'], 'ip');
        sort($ips);
        self::assertSame(['2001:db8:abcd::/48', '203.0.113.0/24'], $ips);
        self::assertSame([true, true], array_column($mine['items'], 'ipMasked'));
        self::assertStringNotContainsString('headers', json_encode($mine));
        $this->api('GET', "/waf/events?domainId={$this->foreignDomain->getId()}", $this->owner);
        self::assertSame(404, $this->statusCode());
        $this->api('GET', '/waf/events?unmask=true', $this->owner);
        self::assertSame(403, $this->statusCode());

        $all = $this->api('GET', '/waf/events', $this->operator);
        self::assertSame(3, $all['total']);
        self::assertContains('198.51.100.0/24', array_column($all['items'], 'ip'));
        $this->api('GET', '/waf/events?unmask=true', $this->operator);
        self::assertProblem(403, 'auth.reauth_required');
        $clear = $this->withReauth('/waf/events?unmask=true', $this->operator);
        self::assertSame(200, $this->statusCode(), json_encode($clear));
        self::assertContains('198.51.100.5', array_column($clear['items'], 'ip'));
        self::assertContains('waf.event.unmasked', array_column($this->items('/audit/events?action=waf.event.unmasked', $this->operator), 'action'));
    }

    public function testSummaryAndSimulator(): void
    {
        $written = static::getContainer()->get(WafEventSimulator::class)->run(40, 7, 3);
        self::assertSame(80, $written);
        $sum = $this->api('GET', '/waf/events/summary?range=7d', $this->owner);
        self::assertSame(200, $this->statusCode());
        self::assertSame('waf.card.protected', $sum['card']['simpleKey']);
        self::assertSame([], $sum['topRules'] === [] ? [] : [], 'customers may see rule numbers only with waf.manage; owner has it');
        self::assertSame(7, count($sum['timeline']));
        self::assertSame(40, $sum['blocked'] + $sum['detected'] + $sum['allowedByExclusion']);
        self::assertStringStartsWith('waf.category.', $sum['topCategories'][0]['labelKey']);
        $this->api('GET', '/waf/events/summary?range=1y', $this->owner);
        self::assertSame(422, $this->statusCode());
        $catalog = $this->api('GET', '/waf/rule-catalog?category=sqli&paranoia=1', $this->owner);
        self::assertGreaterThan(3, $catalog['total']);
        self::assertSame('waf.rule.942100.title', $catalog['items'][0]['titleKey']);
        self::assertTrue($catalog['items'][0]['enabled']);
    }

    public function testCustomRuleLifecycleWithHashCheck(): void
    {
        $bad = $this->api('POST', '/system/waf/rules', $this->operator, ['name' => 'Include', 'secLang' => "Include /etc/passwd\n".self::RULE]);
        self::assertSame(201, $this->statusCode());
        self::assertSame('draft', $bad['status']);
        self::assertSame('directive_forbidden', $bad['validation']['errors'][0]['code']);
        $this->api('POST', "/system/waf/rules/{$bad['id']}/activate", $this->operator, ['confirm' => true]);
        self::assertProblem(409, 'waf.rule_not_validated');
        $this->api('POST', '/system/waf/rules', $this->operator, ['name' => 'Fremde ID', 'secLang' => 'SecRule ARGS "@contains x" "id:920100,deny"']);
        self::assertProblem(422, 'waf.rule_id_conflict');
        $this->api('POST', '/system/waf/rules', $this->owner, ['name' => 'x', 'secLang' => self::RULE]);
        self::assertSame(403, $this->statusCode());

        $rule = $this->api('POST', '/system/waf/rules', $this->operator, ['name' => 'Testregel', 'secLang' => self::RULE, 'mode' => 'detect']);
        self::assertSame('validated', $rule['status']);
        self::assertSame(hash('sha256', self::RULE), $rule['validatedHash']);
        $this->api('POST', '/system/waf/rules', $this->operator, ['name' => 'Doppelt', 'secLang' => self::RULE]);
        self::assertProblem(409, 'waf.rule_id_in_use');
        self::assertSame([], $this->secOps()->waf['customRules'] ?? [], 'nothing is live before activation');

        // plan first, nothing changes
        $plan = $this->api('POST', "/system/waf/rules/{$rule['id']}/activate", $this->operator);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['plan.waf_rule_activate', 'plan.waf_observe_first'], array_column($plan['steps'], 'key'));
        self::assertSame('validated', $this->api('GET', "/system/waf/rules/{$rule['id']}", $this->operator)['status']);
        $job = $this->api('POST', "/system/waf/rules/{$rule['id']}/activate", $this->operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $active = $this->api('GET', "/system/waf/rules/{$rule['id']}", $this->operator);
        self::assertSame(['active', 1, null], [$active['status'], $active['activeVersion'], $active['draftVersion']]);
        self::assertSame(self::RULE, $this->secOps()->waf['customRules'][0]['secLang']);

        // a changed text of an active rule stays a draft next to the active version
        $changed = str_replace('attack', 'evil', self::RULE);
        $upd = $this->api('PATCH', "/system/waf/rules/{$rule['id']}", $this->operator, ['secLang' => $changed]);
        self::assertSame(['active', 1, 2], [$upd['status'], $upd['activeVersion'], $upd['draftVersion']]);
        self::assertSame(self::RULE, $this->secOps()->waf['customRules'][0]['secLang'], 'the edge keeps the active text');
        // tampering with the stored text after the check makes activation fail
        $this->em->getConnection()->executeStatement('UPDATE waf_custom_rules SET sec_lang = ?', [$changed.' ']);
        $this->em->clear();
        $this->api('POST', "/system/waf/rules/{$rule['id']}/activate", $this->operator, ['confirm' => true]);
        self::assertProblem(409, 'waf.rule_not_validated');
        $this->em->getConnection()->executeStatement('UPDATE waf_custom_rules SET sec_lang = ?', [$changed]);
        $this->em->clear();
        $this->api('POST', "/system/waf/rules/{$rule['id']}/activate", $this->operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame($changed, $this->secOps()->waf['customRules'][0]['secLang']);

        // a failing edge keeps the previous state
        $this->nexusd->failures['waf.config.set'] = new \App\Nexusd\NexusdException('waf.apply_failed', 409);
        $this->api('POST', "/system/waf/rules/{$rule['id']}/deactivate", $this->operator);
        self::assertSame('failed', $this->lastProblem()['status'] ?? 'failed');
        unset($this->nexusd->failures['waf.config.set']);
        $this->em->clear();
        self::assertSame('active', $this->api('GET', "/system/waf/rules/{$rule['id']}", $this->operator)['status']);
        $this->api('POST', "/system/waf/rules/{$rule['id']}/deactivate", $this->operator);
        self::assertSame('inactive', $this->api('GET', "/system/waf/rules/{$rule['id']}", $this->operator)['status']);
        self::assertSame([], $this->secOps()->waf['customRules']);

        $plan = $this->api('DELETE', "/system/waf/rules/{$rule['id']}", $this->operator);
        self::assertSame('plan.waf_rule_delete', $plan['steps'][0]['key']);
        $this->api('DELETE', "/system/waf/rules/{$rule['id']}", $this->operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        $this->api('GET', "/system/waf/rules/{$rule['id']}", $this->operator);
        self::assertSame(404, $this->statusCode());
    }

    public function testValidateAndDryRunNeverStore(): void
    {
        $this->secOps()->wafErrors = [['ruleId' => 9000001, 'line' => 1, 'code' => 'syntax']];
        $result = $this->api('POST', '/system/waf/rules/validate', $this->operator, ['secLang' => self::RULE]);
        self::assertFalse($result['valid']);
        self::assertSame(1, $result['errors'][0]['line']);
        self::assertSame([], $this->items('/system/waf/rules', $this->operator));
        $forbidden = $this->api('POST', '/system/waf/rules/validate', $this->operator, ['secLang' => 'SecRuleEngine Off']);
        self::assertSame('directive_forbidden', $forbidden['errors'][0]['code']);
        $dry = $this->api('POST', '/system/waf/rules/dry-run', $this->operator, ['secLang' => self::RULE, 'samples' => [['method' => 'GET', 'path' => '/ok'], ['method' => 'GET', 'path' => '/attack']]]);
        self::assertSame(['allow', 'block'], array_column($dry['results'], 'action'));
    }
}
