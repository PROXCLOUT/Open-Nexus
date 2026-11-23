<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A rule mode set for a scope (server, subscription, project). Only ever stricter than the default: the effective mode is the strictest of all levels. */
#[ORM\Entity]
#[ORM\Table(name: 'rule_overrides')]
#[ORM\UniqueConstraint(columns: ['rule_id', 'scope_type', 'scope_id'])]
class RuleOverride
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\Column(length: 60)]
        private string $ruleId,
        /** server | subscription | project */
        #[ORM\Column(length: 12)]
        private string $scopeType,
        /** '' for server */
        #[ORM\Column(length: 26)]
        private string $scopeId,
        #[ORM\Column(length: 12)]
        private string $mode,
        #[ORM\Column(length: 26)]
        private string $createdBy,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getRuleId(): string
    {
        return $this->ruleId;
    }

    public function getScopeType(): string
    {
        return $this->scopeType;
    }

    public function getScopeId(): string
    {
        return $this->scopeId;
    }

    public function getMode(): string
    {
        return $this->mode;
    }

    public function setMode(string $mode): void
    {
        $this->mode = $mode;
    }
}
