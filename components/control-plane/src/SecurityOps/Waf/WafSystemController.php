<?php

declare(strict_types=1);

namespace App\SecurityOps\Waf;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Entity\User;
use App\Entity\WafCustomRule;
use App\Job\JobQueue;
use App\SecurityOps\SecAudit;
use App\SecurityOps\SectionChanges;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Tag `WAF`, operator side: server defaults and floor, own SecLang rules. */
final class WafSystemController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly WafSettings $settings,
        private readonly SectionChanges $changes,
        private readonly CustomRules $rules,
        private readonly WafConfig $config,
        private readonly JobQueue $jobs,
        private readonly SecAudit $audit,
    ) {
    }

    #[Op('GET', '/system/waf', 'getSystemWaf', 'waf.system.read')]
    public function show(): JsonResponse
    {
        return $this->json($this->settings->view());
    }

    #[Op('PATCH', '/system/waf', 'updateSystemWaf', 'waf.system.manage')]
    public function update(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $view = $this->changes->patch('waf', Body::from($request), $user, fn () => $this->settings->view(), fn (int $version, array $changes) => $this->settings->section()->patch($version, $changes));
        // the floor, exception limit and thresholds apply to all websites at once
        $this->jobs->enqueue('waf.apply', $user, 'waf', []);

        return $this->json($view);
    }

    #[Op('GET', '/system/waf/rules', 'listWafCustomRules', 'waf.system.read')]
    public function list(Request $request): JsonResponse
    {
        $items = $this->em->getRepository(WafCustomRule::class)->findAll();
        foreach (['status' => 'status', 'scope' => 'scopeType'] as $param => $field) {
            if (is_string($value = $request->query->get($param)) && $value !== '') {
                $items = array_filter($items, static fn (WafCustomRule $r) => $r->{$field} === $value);
            }
        }
        $page = Page::from($request);
        $sort = $page->sortField(['name', 'createdAt', 'updatedAt'], 'name');
        $field = ltrim($sort, '-');
        $views = array_map(fn (WafCustomRule $r) => $this->rules->view($r), array_values($items));
        usort($views, static fn (array $a, array $b) => strcmp((string) $a[$field], (string) $b[$field]));
        str_starts_with($sort, '-') && $views = array_reverse($views);

        return $this->json($page->slice($views, static fn (array $r) => $r['name']));
    }

    #[Op('POST', '/system/waf/rules', 'createWafCustomRule', 'waf.system.manage')]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json($this->rules->view($this->rules->create(Body::from($request), $user)), 201);
    }

    #[Op('POST', '/system/waf/rules/validate', 'validateWafCustomRule', 'waf.system.manage')]
    public function validate(Request $request): JsonResponse
    {
        return $this->json($this->rules->validate(Body::from($request)->string('secLang', 1, 16384)));
    }

    #[Op('POST', '/system/waf/rules/dry-run', 'dryRunWafCustomRule', 'waf.system.manage')]
    public function dryRun(Request $request): JsonResponse
    {
        $body = Body::from($request);
        $secLang = $body->string('secLang', 1, 16384);
        $samples = $body->optionalList('samples', 1, 50) ?? throw ProblemException::invalid('samples', 'required');
        foreach ($samples as $i => $sample) {
            is_array($sample) && in_array($sample['method'] ?? null, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'], true) && is_string($sample['path'] ?? null) && mb_strlen($sample['path']) <= 512
                && (!isset($sample['body']) || is_string($sample['body']) && mb_strlen($sample['body']) <= 8192) || throw ProblemException::invalid("samples.{$i}", 'method, path (<= 512), body (<= 8 KiB)');
        }
        $pre = SecLangGuard::check($secLang);
        if ($pre['errors'] !== []) {
            throw new ProblemException(422, 'waf.rule_invalid', ['line' => $pre['errors'][0]['line'], 'code' => $pre['errors'][0]['code']]);
        }
        $result = $this->config->dryRun($secLang, array_values($samples), $body->optionalInt('paranoia', 1, 4) ?? 1, $body->optionalBool('includeCrs') ?? true);

        return $this->json(['results' => array_values((array) ($result['results'] ?? []))]);
    }

    #[Op('GET', '/system/waf/rules/{wafRuleId}', 'getWafCustomRule', 'waf.system.read')]
    public function show1(string $wafRuleId): JsonResponse
    {
        return $this->json($this->rules->view($this->rule($wafRuleId)));
    }

    #[Op('PATCH', '/system/waf/rules/{wafRuleId}', 'updateWafCustomRule', 'waf.system.manage')]
    public function patch(string $wafRuleId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json($this->rules->view($this->rules->update($this->rule($wafRuleId), Body::from($request), $user)));
    }

    #[Op('DELETE', '/system/waf/rules/{wafRuleId}', 'deleteWafCustomRule', 'waf.system.manage')]
    public function delete(string $wafRuleId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $rule = $this->rule($wafRuleId);
        $plan = new Plan('waf.rule.delete', [['plan.waf_rule_delete', ['name' => $rule->name, 'sites' => $this->config->reach($rule)]]]);

        return $this->planOrJob($request, $plan, fn () => $this->jobs->enqueue('waf.apply', $user, $rule->name, ['ruleId' => $rule->id, 'change' => 'delete'], null, ['type' => 'waf_rule', 'id' => $rule->id]));
    }

    #[Op('POST', '/system/waf/rules/{wafRuleId}/activate', 'activateWafCustomRule', 'waf.system.manage')]
    public function activate(string $wafRuleId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $rule = $this->rule($wafRuleId);
        if ($rule->status === 'active' && $rule->draftVersion === null) {
            throw ProblemException::conflict('waf.rule_already_active');
        }
        $this->rules->activatable($rule) || throw ProblemException::conflict('waf.rule_not_validated');
        $plan = new Plan('waf.rule.activate', [['plan.waf_rule_activate', ['name' => $rule->name, 'sites' => $this->config->reach($rule), 'mode' => $rule->mode]], 'plan.waf_observe_first']);

        return $this->planOrJob($request, $plan, fn () => $this->jobs->enqueue('waf.apply', $user, $rule->name, ['ruleId' => $rule->id, 'change' => 'activate'], null, ['type' => 'waf_rule', 'id' => $rule->id]));
    }

    #[Op('POST', '/system/waf/rules/{wafRuleId}/deactivate', 'deactivateWafCustomRule', 'waf.system.manage')]
    public function deactivate(string $wafRuleId, #[CurrentUser] User $user): JsonResponse
    {
        $rule = $this->rule($wafRuleId);
        $rule->status === 'active' || throw ProblemException::conflict('waf.rule_not_active');

        return $this->accepted($this->jobs->enqueue('waf.apply', $user, $rule->name, ['ruleId' => $rule->id, 'change' => 'deactivate'], null, ['type' => 'waf_rule', 'id' => $rule->id]));
    }

    private function rule(string $id): WafCustomRule
    {
        return $this->em->find(WafCustomRule::class, $id) ?? throw ProblemException::notFound('waf_rule.not_found');
    }
}
