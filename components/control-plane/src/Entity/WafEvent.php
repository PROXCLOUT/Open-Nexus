<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\InProject;
use Doctrine\ORM\Mapping as ORM;

/**
 * One WAF hit. Only time, rule, message key, host, path (no query, at most 256 characters), method, status, address, country and action:
 * never header, cookie or body. Kept for `settings.waf.eventRetentionDays`.
 */
#[ORM\Entity]
#[ORM\Table(name: 'waf_events')]
#[ORM\Index(columns: ['ts'])]
#[ORM\Index(columns: ['domain_id', 'ts'])]
#[ORM\Index(columns: ['subscription_id', 'ts'])]
class WafEvent implements InProject
{
    #[ORM\Id, ORM\Column(length: 26)]
    public readonly string $id;

    public function __construct(
        /** unix seconds */
        #[ORM\Column]
        public readonly int $ts,
        #[ORM\Column(length: 26)]
        public readonly string $domainId,
        #[ORM\Column(length: 26)]
        public readonly string $environmentId,
        #[ORM\Column(length: 26)]
        public readonly string $subscriptionId,
        #[ORM\Column(length: 26)]
        public readonly string $customerId,
        #[ORM\Column(length: 26)]
        public readonly string $projectId,
        #[ORM\Column]
        public readonly int $ruleId,
        #[ORM\Column(length: 80)]
        public readonly string $messageKey,
        /** notice, warning, error, critical */
        #[ORM\Column(length: 10)]
        public readonly string $severity,
        /** sqli, xss, rce, lfi, rfi, protocol, scanner, php, java, session, other */
        #[ORM\Column(length: 20)]
        public readonly string $category,
        /** blocked, detected, allowed_by_exclusion */
        #[ORM\Column(length: 24)]
        public readonly string $action,
        #[ORM\Column(length: 256)]
        public readonly string $uri,
        #[ORM\Column(length: 10)]
        public readonly string $method,
        #[ORM\Column(nullable: true)]
        public readonly ?int $status,
        #[ORM\Column(length: 45)]
        public readonly string $ip,
        #[ORM\Column(length: 2, nullable: true)]
        public readonly ?string $country,
    ) {
        $this->id = Wire::id();
    }

    public function customerId(): string
    {
        return $this->customerId;
    }

    public function subscriptionId(): ?string
    {
        return $this->subscriptionId;
    }

    public function projectId(): string
    {
        return $this->projectId;
    }
}
