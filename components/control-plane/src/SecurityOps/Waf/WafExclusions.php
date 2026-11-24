<?php

declare(strict_types=1);

namespace App\SecurityOps\Waf;

use App\Api\Body;
use App\Api\ProblemException;
use App\Entity\Domain;
use App\Entity\User;
use App\Entity\WafEvent;
use App\Entity\WafExclusion;
use App\Entity\Wire;
use Doctrine\ORM\EntityManagerInterface;

/** Typed exceptions of CRS rules of one website: validation (reason, expiry, narrow path for the group `critical`), view. */
final readonly class WafExclusions
{
    private const PATH = '/^\/[A-Za-z0-9._~\/%-]{0,255}$/';
    private const TAG = '/^[a-zA-Z0-9\/_.-]{1,64}$/';
    private const NAME = '/^[A-Za-z0-9_.-]{1,64}$/';
    private const VARIABLES = ['ARGS', 'REQUEST_COOKIES', 'REQUEST_HEADERS'];
    /** A range wider than this never counts as narrow */
    private const MAX_RANGE = 100;

    public function __construct(private EntityManagerInterface $em, private WafSettings $settings)
    {
    }

    public function create(Domain $domain, Body $body, User $user, ?\DateTimeImmutable $now = null): WafExclusion
    {
        $now ??= new \DateTimeImmutable();
        $ruleId = $body->optionalInt('ruleId', 1);
        $range = $body->optionalObject('ruleIdRange');
        $tag = $body->optionalString('ruleTag', 1, 64);
        $target = $body->optionalObject('target') ?? [];
        $path = isset($target['pathPrefix']) ? $this->path($target['pathPrefix']) : null;
        if ($body->has('fromEventId')) { // pre-fill rule and path from a hit on this website
            $event = $this->em->find(WafEvent::class, $body->string('fromEventId', 1, 26));
            $event !== null && $event->domainId === $domain->getId() || throw ProblemException::notFound('waf_event.not_found');
            $ruleId === null && $range === null && $tag === null && $ruleId = $event->ruleId;
            $path ??= $this->pathFromUri($event->uri);
        }
        $given = ($ruleId !== null ? 1 : 0) + ($range !== null ? 1 : 0) + ($tag !== null ? 1 : 0);
        $given === 1 || throw ProblemException::invalid('ruleId', 'exactly one of ruleId, ruleIdRange, ruleTag');
        $from = $to = null;
        if ($range !== null) {
            $from = $range['from'] ?? null;
            $to = $range['to'] ?? null;
            is_int($from) && is_int($to) && $from >= 1 && $to >= $from || throw ProblemException::invalid('ruleIdRange', 'from <= to, positive integers');
        }
        $tag !== null && preg_match(self::TAG, $tag) === 1 || $tag === null || throw ProblemException::invalid('ruleTag', 'tag');
        $ruleId !== null && $ruleId >= SecLangGuard::ID_MIN && $ruleId <= SecLangGuard::ID_MAX && throw ProblemException::invalid('ruleId', 'a rule of the core rule set');
        $variable = $target['variable'] ?? null;
        $variable === null || in_array($variable, self::VARIABLES, true) || throw ProblemException::invalid('target.variable', 'one of: '.implode(', ', self::VARIABLES));
        $name = $target['name'] ?? null;
        $name === null || is_string($name) && preg_match(self::NAME, $name) === 1 || throw ProblemException::invalid('target.name', 'name');
        $reason = $body->string('reason', 20, 1000);
        $expiresAt = $this->expiry($body, $now);

        $critical = $ruleId !== null ? RuleCatalog::isCritical($ruleId) : ($range !== null ? RuleCatalog::rangeIsCritical($from, $to) : RuleCatalog::tagIsCritical((string) $tag));
        $narrow = $path !== null && $path !== '/' && ($range === null || $to - $from <= self::MAX_RANGE);
        $critical && !$narrow && throw new ProblemException(422, 'waf.exclusion_too_broad');

        $exclusion = new WafExclusion(
            $domain->getId(), $domain->customerId(), (string) $domain->subscriptionId(), $domain->projectId(),
            $ruleId, $from, $to, $tag, $path, $variable, $name, $reason, $expiresAt, $user->getEmail(),
        );
        $this->em->persist($exclusion);
        $this->em->flush();

        return $exclusion;
    }

    public function update(WafExclusion $exclusion, Body $body, ?\DateTimeImmutable $now = null): WafExclusion
    {
        $now ??= new \DateTimeImmutable();
        $body->has('reason') && $exclusion->reason = $body->string('reason', 20, 1000);
        $body->has('expiresAt') && $exclusion->expiresAt = $this->expiry($body, $now);
        ($enabled = $body->optionalBool('enabled')) === null || $exclusion->enabled = $enabled;
        $this->em->flush();

        return $exclusion;
    }

    /** @return array<string, mixed> `WafExclusion` */
    public function view(WafExclusion $x, ?\DateTimeImmutable $now = null): array
    {
        $target = array_filter(['pathPrefix' => $x->pathPrefix, 'variable' => $x->variable, 'name' => $x->name], static fn (?string $v) => $v !== null);

        return array_filter([
            'id' => $x->id,
            'domainId' => $x->domainId,
            'ruleId' => $x->ruleId,
            'ruleIdRange' => $x->rangeFrom === null ? null : ['from' => $x->rangeFrom, 'to' => $x->rangeTo],
            'ruleTag' => $x->ruleTag,
        ], static fn (mixed $v) => $v !== null) + [
            'target' => Wire::object($target),
            'reason' => $x->reason,
            'expiresAt' => Wire::iso($x->expiresAt),
            'status' => $x->status($now),
            'createdBy' => $x->createdBy,
            'createdAt' => Wire::iso($x->createdAt),
        ];
    }

    private function expiry(Body $body, \DateTimeImmutable $now): \DateTimeImmutable
    {
        $raw = $body->string('expiresAt', 10, 40);
        $at = \DateTimeImmutable::createFromFormat(DATE_ATOM, $raw) ?: \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.uP', $raw) ?: throw ProblemException::invalid('expiresAt', 'date-time');
        $max = $this->settings->int('exclusionMaxDays');
        $at > $now && $at <= $now->modify("+{$max} days") || throw ProblemException::invalid('expiresAt', "in the future, at most {$max} days");

        return $at;
    }

    private function path(mixed $path): string
    {
        is_string($path) && preg_match(self::PATH, $path) === 1 || throw ProblemException::invalid('target.pathPrefix', 'path starting with /');

        return $path;
    }

    /** The path of a hit, cut at the first character an exception path cannot hold */
    private function pathFromUri(string $uri): string
    {
        return preg_match('/^\/[A-Za-z0-9._~\/%-]{0,255}/', $uri, $m) === 1 ? $m[0] : '/';
    }
}
