<?php

declare(strict_types=1);

namespace App\SecurityOps\Waf;

use App\Api\Body;
use App\Api\ProblemException;
use App\Entity\Domain;
use App\Entity\User;
use App\Entity\WafCustomRule;
use App\Entity\Wire;
use App\SecurityOps\SecAudit;
use Doctrine\ORM\EntityManagerInterface;

/** Own SecLang rules of the operator: text check (pre-check here, Coraza in the edge cell), lifecycle draft -> validated -> active <-> inactive, versions. */
final readonly class CustomRules
{
    public function __construct(private EntityManagerInterface $em, private WafConfig $config, private SecAudit $audit)
    {
    }

    public static function hash(string $secLang): string
    {
        return hash('sha256', $secLang);
    }

    /**
     * Checks a text without storing anything.
     *
     * @return array<string, mixed> `WafRuleValidation`
     */
    public function validate(string $secLang, string $mode = 'detect'): array
    {
        $pre = SecLangGuard::check($secLang);
        $errors = $pre['errors'];
        $warnings = $pre['warnings'];
        $core = null;
        if ($errors === [] && trim($secLang) !== '') {
            $result = $this->config->check($secLang, $mode);
            $errors = array_map(self::issue(...), (array) ($result['errors'] ?? []));
            $warnings = [...$warnings, ...array_map(self::issue(...), (array) ($result['warnings'] ?? []))];
            $core = is_string($result['coreVersion'] ?? null) ? $result['coreVersion'] : null;
        } elseif (trim($secLang) === '') {
            $errors[] = ['line' => 1, 'code' => 'syntax', 'params' => ['reason' => 'empty']];
        }

        return [
            'valid' => $errors === [], 'errors' => $errors, 'warnings' => $warnings, 'ruleIds' => $pre['ruleIds'],
            'hash' => self::hash($secLang), 'coreVersion' => $core ?? WafSettings::CORAZA_VERSION,
        ];
    }

    public function create(Body $body, User $user): WafCustomRule
    {
        $secLang = $body->string('secLang', 1, 16384);
        $mode = $body->optionalString('mode', 1, 10) ?? 'detect';
        in_array($mode, ['detect', 'block'], true) || throw ProblemException::invalid('mode', 'detect or block');
        [$scope, $domainIds] = $this->scope($body->optionalObject('scope'));
        $validation = $this->validate($secLang, $mode);
        foreach ($validation['errors'] as $error) {
            $error['code'] === 'rule_id_conflict' && throw new ProblemException(422, 'waf.rule_id_conflict', ['ruleId' => $error['params']['ruleId'] ?? null]);
        }
        $this->assertIdsFree($validation['ruleIds'], null);
        $rule = new WafCustomRule($body->string('name', 1, 80), $secLang, $scope, $domainIds, $mode, $user->getEmail(), $this->expiry($body));
        $this->checked($rule, $validation);
        $rule->draftVersion = $rule->version;
        $this->em->persist($rule);
        $this->em->flush();
        $this->audit->log($user, 'waf.rule.created', $rule->id, ['name' => $rule->name, 'hash' => self::hash($secLang), 'version' => $rule->version]);
        $validation['valid'] && $this->audit->log($user, 'waf.rule.validated', $rule->id, ['hash' => self::hash($secLang), 'version' => $rule->version]);

        return $rule;
    }

    public function update(WafCustomRule $rule, Body $body, User $user): WafCustomRule
    {
        $changedLive = false;
        $text = $body->optionalString('secLang', 1, 16384);
        $mode = $body->optionalString('mode', 1, 10) ?? $rule->mode;
        in_array($mode, ['detect', 'block'], true) || throw ProblemException::invalid('mode', 'detect or block');
        $scope = $body->has('scope') ? $this->scope($body->optionalObject('scope')) : [$rule->scopeType, $rule->domainIds];
        $before = [$rule->mode, $rule->scopeType, $rule->domainIds, $rule->expiresAt];
        $rule->name = $body->optionalString('name', 1, 80) ?? $rule->name;
        $rule->mode = $mode;
        [$rule->scopeType, $rule->domainIds] = $scope;
        $body->has('expiresAt') && $rule->expiresAt = $this->expiry($body);
        $changedLive = $rule->status === 'active' && $before !== [$rule->mode, $rule->scopeType, $rule->domainIds, $rule->expiresAt];
        if ($text !== null && $text !== $rule->secLang) {
            $validation = $this->validate($text, $rule->mode);
            foreach ($validation['errors'] as $error) {
                $error['code'] === 'rule_id_conflict' && throw new ProblemException(422, 'waf.rule_id_conflict', ['ruleId' => $error['params']['ruleId'] ?? null]);
            }
            $this->assertIdsFree($validation['ruleIds'], $rule->id);
            $rule->secLang = $text;
            ++$rule->version;
            $rule->draftVersion = $rule->version;
            $this->checked($rule, $validation, $rule->status === 'active');
            $this->audit->log($user, 'waf.rule.updated', $rule->id, ['hash' => self::hash($text), 'version' => $rule->version]);
            $validation['valid'] && $this->audit->log($user, 'waf.rule.validated', $rule->id, ['hash' => self::hash($text), 'version' => $rule->version]);
        } else {
            $this->audit->log($user, 'waf.rule.updated', $rule->id, ['hash' => self::hash($rule->secLang), 'version' => $rule->version]);
        }
        $rule->updatedAt = new \DateTimeImmutable();
        $this->em->flush();
        if ($changedLive) { // a change of mode, scope or expiry of a live rule reaches the edge at once; if that fails the old state is kept
            try {
                $this->config->apply('waf-rule-'.$rule->id.'-'.bin2hex(random_bytes(4)));
            } catch (\Throwable $e) {
                $this->em->refresh($rule);
                throw $e;
            }
        }

        return $rule;
    }

    /** @return array<string, mixed> `WafCustomRule` */
    public function view(WafCustomRule $rule, bool $withText = true): array
    {
        return [
            'id' => $rule->id,
            'name' => $rule->name,
            'secLang' => $rule->secLang,
            'scope' => ['type' => $rule->scopeType, 'domainIds' => $rule->domainIds],
            'mode' => $rule->mode,
            'status' => $rule->status,
            'validation' => $rule->validation,
            'validatedHash' => $rule->validatedHash,
            'activeVersion' => $rule->activeVersion,
            'draftVersion' => $rule->draftVersion,
            'version' => $rule->version,
            'expiresAt' => Wire::iso($rule->expiresAt),
            'createdBy' => $rule->createdBy,
            'createdAt' => Wire::iso($rule->createdAt),
            'updatedAt' => Wire::iso($rule->updatedAt),
        ];
    }

    /** Whether the newest text is checked, unchanged since, and may go live. */
    public function activatable(WafCustomRule $rule): bool
    {
        return in_array($rule->status, ['validated', 'inactive', 'active'], true)
            && ($rule->validation['valid'] ?? false) === true
            && $rule->validatedHash !== null
            && hash_equals($rule->validatedHash, self::hash($rule->secLang))
            && ($rule->status !== 'active' || $rule->draftVersion !== null);
    }

    /** @param array<string, mixed> $validation */
    private function checked(WafCustomRule $rule, array $validation, bool $keepStatus = false): void
    {
        $rule->validation = $validation;
        $rule->validatedHash = $validation['valid'] ? $validation['hash'] : null;
        $keepStatus || $rule->status = $validation['valid'] ? 'validated' : 'draft';
    }

    /** @param list<int> $ids */
    private function assertIdsFree(array $ids, ?string $except): void
    {
        /** @var WafCustomRule $other */
        foreach ($this->em->getRepository(WafCustomRule::class)->findAll() as $other) {
            if ($other->id === $except || !($other->validation['valid'] ?? false)) {
                continue;
            }
            $taken = array_intersect($ids, array_map('intval', (array) ($other->validation['ruleIds'] ?? [])));
            $taken === [] || throw ProblemException::conflict('waf.rule_id_in_use', ['ruleId' => reset($taken)]);
        }
    }

    /** @return array{string, list<string>} */
    private function scope(?array $scope): array
    {
        $type = $scope['type'] ?? 'server';
        in_array($type, ['server', 'domain'], true) || throw ProblemException::invalid('scope.type', 'server or domain');
        $ids = array_values(array_unique(array_filter((array) ($scope['domainIds'] ?? []), 'is_string')));
        if ($type === 'server') {
            return ['server', []];
        }
        $ids !== [] && count($ids) <= 100 || throw ProblemException::invalid('scope.domainIds', 'list of 1-100 domains');
        foreach ($ids as $id) {
            $this->em->find(Domain::class, $id) !== null || throw ProblemException::invalid('scope.domainIds', 'unknown domain');
        }

        return ['domain', $ids];
    }

    private function expiry(Body $body): ?\DateTimeImmutable
    {
        $raw = $body->optionalString('expiresAt', 1, 40);

        return $raw === null ? null : (\DateTimeImmutable::createFromFormat(DATE_ATOM, $raw) ?: throw ProblemException::invalid('expiresAt', 'date-time'));
    }

    /** @param array<string, mixed> $issue @return array<string, mixed> */
    private static function issue(array $issue): array
    {
        return ['line' => (int) ($issue['line'] ?? 0), 'code' => (string) ($issue['code'] ?? 'syntax')] + (isset($issue['ruleId']) ? ['params' => ['ruleId' => $issue['ruleId']]] : []);
    }
}
