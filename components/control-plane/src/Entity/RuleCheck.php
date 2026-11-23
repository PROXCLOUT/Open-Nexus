<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** The latest result of a detective rule for one scope, with evidence and time: the security overview is green only from a recent `ok` (no security theatre). */
#[ORM\Entity]
#[ORM\Table(name: 'rule_checks')]
#[ORM\UniqueConstraint(columns: ['rule_id', 'scope_type', 'scope_id'])]
class RuleCheck
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $checkedAt;

    /** @param array<string, mixed>|null $evidence `{source, time, text}` */
    public function __construct(
        #[ORM\Column(length: 60)]
        private string $ruleId,
        /** server | subscription | project */
        #[ORM\Column(length: 12)]
        private string $scopeType,
        /** '' for the server layer */
        #[ORM\Column(length: 26)]
        private string $scopeId,
        #[ORM\Column]
        private bool $ok,
        #[ORM\Column(type: 'json', nullable: true)]
        private ?array $evidence,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $findingId = null,
    ) {
        $this->id = Wire::id();
        $this->checkedAt = new \DateTimeImmutable();
    }

    /** @param array<string, mixed>|null $evidence */
    public function record(bool $ok, ?array $evidence, ?string $findingId): void
    {
        [$this->ok, $this->evidence, $this->findingId, $this->checkedAt] = [$ok, $evidence, $findingId, new \DateTimeImmutable()];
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

    public function isOk(): bool
    {
        return $this->ok;
    }

    /** @return array<string, mixed>|null */
    public function getEvidence(): ?array
    {
        return $this->evidence;
    }

    public function getFindingId(): ?string
    {
        return $this->findingId;
    }

    public function getCheckedAt(): \DateTimeImmutable
    {
        return $this->checkedAt;
    }
}
