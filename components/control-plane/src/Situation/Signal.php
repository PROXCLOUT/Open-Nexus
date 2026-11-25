<?php

declare(strict_types=1);

namespace App\Situation;

/**
 * One security event in the form every situation function works with (map, origins, anomalies, live stream, report): what happened (`kind`, `action`), where
 * it came from (country, AS; `ip` only ever travels inside the control plane and is masked or dropped before it leaves) and what it hit (target).
 */
final readonly class Signal
{
    public const KINDS = ['waf', 'ips', 'login', 'bot', 'scan', 'malware'];

    public function __construct(
        /** sortable and unique: `<ts, zero padded>-<row id>` */
        public string $id,
        public int $ts,
        /** waf | ips | login | scan | malware (`bot` has no source yet) */
        public string $kind,
        /** blocked | detected | ban | unban | fail | found */
        public string $action,
        /** info | warning | critical */
        public string $severity,
        public ?string $ip,
        public ?string $country,
        public ?int $asn,
        public ?string $asnName,
        /** node | domain | service, null = the platform as a whole */
        public ?string $targetType,
        public ?string $targetId,
        public ?string $targetLabel,
        public ?string $nodeId,
        public ?string $ruleId,
        public ?string $messageKey,
        public ?string $link,
    ) {
    }

    /** `DE-AS24940`, `DE` (AS unknown) or null when the country is unknown */
    public function originId(): ?string
    {
        return $this->country === null ? null : $this->country.($this->asn !== null ? '-AS'.$this->asn : '');
    }

    public function targetKey(): ?string
    {
        return $this->targetType === null ? null : $this->targetType.':'.$this->targetId;
    }
}
