<?php

declare(strict_types=1);

namespace App\Situation;

/** Turns a `Signal` into the `LiveEvent` of the contract (addresses only for operators). */
final class LiveEvents
{
    private const TYPES = [
        'waf:blocked' => 'waf.blocked', 'waf:detected' => 'waf.detected', 'scan:blocked' => 'waf.blocked', 'scan:detected' => 'waf.detected',
        'ips:ban' => 'ips.banned', 'login:fail' => 'login.failed_burst', 'malware:found' => 'malware.found',
    ];

    /** @return array<string, mixed> `LiveEvent` */
    public static function of(Signal $s, bool $operator): array
    {
        $origin = $s->country === null && $s->asn === null && !($operator && $s->ip !== null) ? null : array_filter(
            ['country' => $s->country, 'asn' => $s->asn, 'ip' => $operator ? $s->ip : null],
            static fn ($v) => $v !== null,
        );

        return [
            'type' => self::TYPES[$s->kind.':'.$s->action] ?? 'waf.detected',
            'time' => gmdate('Y-m-d\TH:i:s\Z', $s->ts),
            'severity' => $s->severity,
            'target' => $s->targetType === null ? null : ['type' => $s->targetType, 'id' => (string) $s->targetId, 'label' => (string) $s->targetLabel],
            'origin' => $origin === [] ? null : $origin,
            'ruleId' => $s->ruleId,
            'messageKey' => $s->messageKey,
            'link' => $s->link,
        ];
    }
}
