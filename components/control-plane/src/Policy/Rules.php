<?php

declare(strict_types=1);

namespace App\Policy;

use App\Api\ProblemException;
use App\Entity\PolicyException;
use App\Entity\Project;
use App\Entity\RuleOverride;
use App\Entity\Subscription;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The 34 fixed security rules of contracts/security-rules.md, in code (no rule language): layer, kind, who enforces, check interval, default mode,
 * allowed modes, whether an exception is ever acceptable, and the actions a finding of the rule recommends (only those the control plane can carry out).
 * Modes rise: observe < warn < enforce < quarantine. The effective mode is the strictest of default, server, subscription and project level (ceiling principle):
 * it can only be tightened; loosening is an exception (owner, reason, expiry), never a mode change.
 */
final class Rules
{
    public const MODES = ['observe' => 0, 'warn' => 1, 'enforce' => 2, 'quarantine' => 3];
    public const LAYERS = ['server', 'subscription', 'project'];

    /**
     * id => [layer, kind, enforcedBy, check interval in minutes (null = preventive or per deployment), default mode, allowed modes, exception allowed, recommended actions]
     *
     * @var array<string, array{string, string, list<string>, int|null, string, list<string>, bool, list<string>}>
     */
    private const CATALOG = [
        // server (10)
        'node.baseline_passed' => ['server', 'detective', ['control_plane', 'nexusd'], 60, 'enforce', ['warn', 'enforce'], true, []],
        'node.unexpected_ports' => ['server', 'detective', ['nexusd'], 15, 'warn', ['observe', 'warn', 'enforce'], true, []],
        'node.image_verified' => ['server', 'detective', ['nexusd'], 60, 'enforce', ['warn', 'enforce'], false, []],
        'node.management_isolated' => ['server', 'detective', ['nexusd'], 60, 'enforce', ['warn', 'enforce'], false, []],
        'node.identity_pinned' => ['server', 'detective', ['control_plane'], 5, 'enforce', ['warn', 'enforce'], false, []],
        'egress.port25_blocked' => ['server', 'preventive', ['control_plane', 'nexusd', 'edge'], null, 'enforce', ['enforce', 'quarantine'], false, []],
        'egress.default_web_dns_only' => ['server', 'preventive', ['control_plane', 'nexusd'], null, 'enforce', ['warn', 'enforce'], true, ['egress.tighten']],
        'update.security_applied' => ['server', 'detective', ['control_plane'], 360, 'warn', ['observe', 'warn'], true, []],
        'audit.chain_intact' => ['server', 'detective', ['control_plane'], 15, 'enforce', ['enforce', 'quarantine'], false, []],
        'audit.offsite_copy' => ['server', 'detective', ['control_plane'], 15, 'warn', ['warn', 'enforce'], true, []],
        // subscription (6)
        'mfa.required_for_admins' => ['subscription', 'detective', ['control_plane'], 60, 'warn', ['observe', 'warn', 'enforce'], true, []],
        'session.max_age' => ['subscription', 'preventive', ['control_plane'], null, 'enforce', ['warn', 'enforce'], true, ['session.revoke']],
        'token.max_ttl' => ['subscription', 'preventive', ['control_plane'], null, 'enforce', ['warn', 'enforce'], true, ['token.rotate']],
        'support.access_time_limited' => ['subscription', 'preventive', ['control_plane'], null, 'enforce', ['enforce'], false, []],
        'member.removed_rotates_secrets' => ['subscription', 'preventive', ['control_plane'], null, 'enforce', ['warn', 'enforce'], true, ['token.rotate']],
        'quota.within_limits' => ['subscription', 'detective', ['control_plane', 'nexusd'], 15, 'warn', ['observe', 'warn', 'enforce'], true, []],
        // project (18)
        'compose.no_privileged' => ['project', 'preventive', ['control_plane', 'nexusd'], null, 'enforce', ['warn', 'enforce'], true, []],
        'compose.no_host_network' => ['project', 'preventive', ['control_plane', 'nexusd'], null, 'enforce', ['warn', 'enforce'], true, []],
        'compose.no_host_mounts' => ['project', 'preventive', ['control_plane', 'nexusd'], null, 'enforce', ['warn', 'enforce'], true, []],
        'compose.no_added_caps' => ['project', 'preventive', ['control_plane', 'nexusd'], null, 'enforce', ['warn', 'enforce'], true, []],
        'container.no_devices' => ['project', 'preventive', ['control_plane', 'nexusd'], null, 'enforce', ['enforce'], false, []],
        'container.no_nesting' => ['project', 'preventive', ['control_plane', 'nexusd'], null, 'enforce', ['enforce'], false, []],
        'container.config_forbidden' => ['project', 'preventive', ['nexusd'], null, 'enforce', ['enforce'], false, []],
        'compose.no_public_db_ports' => ['project', 'preventive', ['control_plane', 'nexusd'], null, 'enforce', ['warn', 'enforce'], true, []],
        'db.never_public' => ['project', 'detective', ['nexusd', 'edge'], 15, 'enforce', ['enforce', 'quarantine'], false, ['cell.quarantine']],
        'tls.required' => ['project', 'detective', ['edge'], 60, 'warn', ['warn', 'enforce'], true, []],
        'backup.recent_and_tested' => ['project', 'detective', ['control_plane'], 360, 'warn', ['observe', 'warn', 'enforce'], true, []],
        'secrets.not_in_logs' => ['project', 'preventive', ['control_plane', 'nexusd'], null, 'enforce', ['enforce'], false, []],
        'secrets.repo_scan' => ['project', 'detective', ['control_plane'], null, 'warn', ['observe', 'warn', 'enforce', 'quarantine'], true, []],
        'deploy.provenance_recorded' => ['project', 'preventive', ['control_plane'], null, 'enforce', ['warn', 'enforce'], true, []],
        'preview.no_prod_secrets' => ['project', 'preventive', ['control_plane', 'nexusd'], null, 'enforce', ['enforce'], false, []],
        'runtime.supported' => ['project', 'detective', ['control_plane'], 1440, 'warn', ['observe', 'warn', 'enforce'], true, []],
        'findings.no_critical_open' => ['project', 'detective', ['control_plane'], 60, 'warn', ['observe', 'warn'], true, ['cell.quarantine']],
        'extension.pinned_and_trusted' => ['project', 'detective', ['control_plane'], 60, 'warn', ['warn', 'enforce'], true, ['extension.disable']],
    ];

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** @return list<string> */
    public static function ids(): array
    {
        return array_keys(self::CATALOG);
    }

    public static function exists(string $id): bool
    {
        return isset(self::CATALOG[$id]);
    }

    /** @return array{id: string, layer: string, kind: string, enforcedBy: list<string>, checkIntervalMinutes: int|null, defaultMode: string, allowedModes: list<string>, exceptionAllowed: bool, actions: list<string>} */
    public static function get(string $id): array
    {
        $r = self::CATALOG[$id] ?? throw ProblemException::notFound('rule.not_found');

        return ['id' => $id, 'layer' => $r[0], 'kind' => $r[1], 'enforcedBy' => $r[2], 'checkIntervalMinutes' => $r[3], 'defaultMode' => $r[4], 'allowedModes' => $r[5], 'exceptionAllowed' => $r[6], 'actions' => $r[7]];
    }

    /** @return list<string> detective rule ids of a layer */
    public static function detective(string $layer): array
    {
        return array_keys(array_filter(self::CATALOG, static fn (array $r) => $r[0] === $layer && $r[1] === 'detective'));
    }

    /** A check result is fresh for twice its interval, at most 24 hours; rules without an interval (per deployment): 24 hours */
    public static function freshnessMinutes(string $id): int
    {
        return min(1440, 2 * (self::CATALOG[$id][3] ?? 720));
    }

    /**
     * The mode in force: the strictest of the default and the overrides of server, subscription and project; an active exception for the scope
     * lowers it to `observe` (the rule is switched off there, visibly: the check shows `exception`).
     *
     * @return array{mode: string, from: string} `from`: default | server | subscription | project | exception
     */
    public function effective(string $id, ?Subscription $subscription = null, ?Project $project = null): array
    {
        $rule = self::get($id);
        $mode = $rule['defaultMode'];
        $from = 'default';
        foreach ($this->em->getRepository(RuleOverride::class)->findBy(['ruleId' => $id]) as $override) {
            $applies = match ($override->getScopeType()) {
                'server' => true,
                'subscription' => $subscription !== null && $override->getScopeId() === $subscription->getId(),
                'project' => $project !== null && $override->getScopeId() === $project->getId(),
                default => false,
            };
            if ($applies && self::MODES[$override->getMode()] > self::MODES[$mode]) {
                [$mode, $from] = [$override->getMode(), $override->getScopeType()];
            }
        }
        if ($this->activeException($id, $subscription, $project) !== null) {
            return ['mode' => 'observe', 'from' => 'exception'];
        }

        return ['mode' => $mode, 'from' => $from];
    }

    /** The active exception that covers the scope, if any (server-wide, subscription, project) */
    public function activeException(string $id, ?Subscription $subscription = null, ?Project $project = null): ?PolicyException
    {
        foreach ($this->em->getRepository(PolicyException::class)->findBy(['ruleId' => $id]) as $exception) {
            if (!$exception->isActive()) {
                continue;
            }
            $covers = match ($exception->getScopeType()) {
                'server', 'node' => true,
                'subscription' => $subscription !== null && $exception->getScopeId() === $subscription->getId(),
                'project' => $project !== null && $exception->getScopeId() === $project->getId(),
                'environment' => false,
                default => false,
            };
            if ($covers) {
                return $exception;
            }
        }

        return null;
    }

    /**
     * Sets the mode of a rule for a scope. Only stricter than what is in force now, and only a mode the rule allows.
     *
     * @throws ProblemException 422 security.rule_mode_not_allowed, 409 security.loosening_forbidden
     */
    public function tighten(string $id, string $scopeType, ?string $scopeId, string $mode, string $by, ?Subscription $subscription, ?Project $project): void
    {
        $rule = self::get($id);
        isset(self::MODES[$mode]) || throw ProblemException::invalid('mode', 'observe, warn, enforce or quarantine');
        in_array($mode, $rule['allowedModes'], true) || throw new ProblemException(422, 'security.rule_mode_not_allowed', ['rule' => $id, 'mode' => $mode]);
        $current = $this->effective($id, $subscription, $project);
        $current['from'] === 'exception' || self::MODES[$mode] >= self::MODES[$current['mode']] || throw ProblemException::conflict('security.loosening_forbidden');
        $existing = $this->em->getRepository(RuleOverride::class)->findOneBy(['ruleId' => $id, 'scopeType' => $scopeType, 'scopeId' => (string) $scopeId]);
        if ($existing === null) {
            $this->em->persist(new RuleOverride($id, $scopeType, (string) $scopeId, $mode, $by));
        } else {
            self::MODES[$mode] >= self::MODES[$existing->getMode()] || throw ProblemException::conflict('security.loosening_forbidden');
            $existing->setMode($mode);
        }
        $this->em->flush();
    }
}
