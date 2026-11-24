<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\InProject;
use Doctrine\ORM\Mapping as ORM;

/** A typed exception of one CRS rule (id, id range or tag) for a part of one website, with reason and expiry. The control plane turns it into `ctl:ruleRemove…`; nobody writes SecLang. */
#[ORM\Entity]
#[ORM\Table(name: 'waf_exclusions')]
#[ORM\Index(columns: ['domain_id'])]
class WafExclusion implements InProject
{
    #[ORM\Id, ORM\Column(length: 26)]
    public readonly string $id;

    public function __construct(
        #[ORM\Column(length: 26)]
        public readonly string $domainId,
        #[ORM\Column(length: 26)]
        private readonly string $customer,
        #[ORM\Column(length: 26)]
        private readonly string $subscription,
        #[ORM\Column(length: 26)]
        private readonly string $project,
        #[ORM\Column(nullable: true)]
        public ?int $ruleId,
        #[ORM\Column(nullable: true)]
        public ?int $rangeFrom,
        #[ORM\Column(nullable: true)]
        public ?int $rangeTo,
        #[ORM\Column(length: 64, nullable: true)]
        public ?string $ruleTag,
        #[ORM\Column(length: 256, nullable: true)]
        public ?string $pathPrefix,
        /** ARGS, REQUEST_COOKIES, REQUEST_HEADERS */
        #[ORM\Column(length: 20, nullable: true)]
        public ?string $variable,
        #[ORM\Column(length: 64, nullable: true)]
        public ?string $name,
        #[ORM\Column(type: 'text')]
        public string $reason,
        #[ORM\Column]
        public \DateTimeImmutable $expiresAt,
        #[ORM\Column(length: 100)]
        public readonly string $createdBy,
        #[ORM\Column]
        public bool $enabled = true,
        #[ORM\Column]
        public readonly \DateTimeImmutable $createdAt = new \DateTimeImmutable(),
    ) {
        $this->id = Wire::id();
    }

    public function customerId(): string
    {
        return $this->customer;
    }

    public function subscriptionId(): ?string
    {
        return $this->subscription;
    }

    public function projectId(): string
    {
        return $this->project;
    }

    /** active, expired (no longer effective, stays visible) or disabled */
    public function status(?\DateTimeImmutable $now = null): string
    {
        return $this->expiresAt <= ($now ?? new \DateTimeImmutable()) ? 'expired' : ($this->enabled ? 'active' : 'disabled');
    }
}
