<?php

declare(strict_types=1);

namespace App\Project;

use App\Api\Body;
use App\Api\ProblemException;
use App\Entity\Environment;
use App\Entity\Project;

/**
 * The egress rule (Ausgangssperre) of projects and environments: validation, the ceiling principle and the effective rule.
 * `default` allows web (80/443) and DNS plus `allow`, `strict` only `allow`; port 25 is never allowed (mail goes through the mail cell).
 * A rule may only be narrower than the one above it; loosening is an exception (Part B, `/system/policy-exceptions`).
 */
final class Egress
{
    /** The rule of the server: what `mode: default` already allows */
    private const SERVER = ['mode' => 'default', 'allow' => []];
    private const WEB_PORTS = [80, 443];

    /**
     * @return array{mode: string, allow: list<string>, inherit: bool} validated input of `EgressPolicyInput`
     *
     * @throws ProblemException 422 validation.failed|egress.port25_forbidden|egress.invalid
     */
    public static function parse(Body $body, bool $environment): array
    {
        $inherit = $environment && ($body->optionalBool('inherit') ?? false);
        if ($inherit) {
            if ($body->has('mode') || $body->has('allow')) {
                throw ProblemException::invalid('inherit', 'must not be combined with mode or allow');
            }

            return ['mode' => 'default', 'allow' => [], 'inherit' => true];
        }
        $mode = $body->string('mode');
        in_array($mode, ['default', 'strict'], true) || throw ProblemException::invalid('mode', 'default or strict');
        $allow = [];
        foreach ($body->optionalList('allow', 0, 100) ?? [] as $i => $entry) {
            is_string($entry) || throw ProblemException::invalid("allow.{$i}", 'string');
            $allow[] = self::entry($entry);
        }

        return ['mode' => $mode, 'allow' => array_values(array_unique($allow)), 'inherit' => false];
    }

    /** @throws ProblemException 422 egress.port25_forbidden|egress.invalid */
    private static function entry(string $entry): string
    {
        preg_match('/^((\*\.)?[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?(\/[0-9]{1,2})?):([0-9*]+(-[0-9]+)?)$/', $entry, $m) === 1 || throw new ProblemException(422, 'egress.invalid', ['entry' => $entry]);
        $port = $m[5];
        if ($port === '*') {
            throw new ProblemException(422, 'egress.port25_forbidden', ['entry' => $entry]);
        }
        [$from, $to] = array_map('intval', explode('-', $port)) + [1 => (int) $port];
        if ($from < 1 || $to > 65535 || $from > $to) {
            throw new ProblemException(422, 'egress.invalid', ['entry' => $entry]);
        }
        $from <= 25 && 25 <= $to && throw new ProblemException(422, 'egress.port25_forbidden', ['entry' => $entry]);

        return $entry;
    }

    /**
     * @param list<string>                                  $allow
     * @param array{mode: string, allow: list<string>}|null $ceiling the rule above; null = the server's
     *
     * @throws ProblemException 409 egress.loosening_forbidden
     */
    public static function assertNarrower(string $mode, array $allow, ?array $ceiling): void
    {
        $ceiling ??= self::SERVER;
        $loosening = match (true) {
            $ceiling['mode'] === 'strict' => $mode !== 'strict' || array_diff($allow, $ceiling['allow']) !== [],
            // default: strict is narrower; default may only add what the web ports allow anyway
            default => $mode === 'default' && array_filter($allow, static fn (string $e) => !in_array((int) substr($e, (int) strrpos($e, ':') + 1), self::WEB_PORTS, true) && !in_array($e, $ceiling['allow'], true)) !== [],
        };
        $loosening && throw ProblemException::conflict('egress.loosening_forbidden');
    }

    /** The rule of a project: its own or the server's @return array{mode: string, allow: list<string>} */
    public static function ofProject(Project $project): array
    {
        $own = $project->getEgress();

        return $own === null ? self::SERVER : ['mode' => $own['mode'], 'allow' => $own['allow']];
    }

    /** The rule that applies to an environment: its own, else the project's @return array{mode: string, allow: list<string>} */
    public static function effective(Environment $environment): array
    {
        $own = $environment->getEgress();

        return $own === null ? self::ofProject($environment->getProject()) : ['mode' => $own['mode'], 'allow' => $own['allow']];
    }

    /** `EgressPolicy` of a project (`$environment` null) or an environment */
    public static function view(Project $project, ?Environment $environment = null): array
    {
        $own = $environment === null ? $project->getEgress() : $environment->getEgress();
        $above = $environment === null ? self::SERVER : self::ofProject($project);
        $rule = $own ?? $above;

        return [
            'mode' => $rule['mode'],
            'allow' => $rule['allow'],
            'inherited' => $own === null,
            'effective' => ['mode' => $rule['mode'], 'allow' => $rule['allow'], 'ceiling' => $environment === null || $project->getEgress() === null ? 'server' : 'project'],
            'updatedAt' => $own['updatedAt'] ?? null,
            'updatedBy' => $own['updatedBy'] ?? null,
        ];
    }
}
