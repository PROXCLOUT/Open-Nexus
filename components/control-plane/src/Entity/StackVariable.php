<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A variable of a stack service (ADR-0030 section 5). The value is always stored encrypted (`Secrets`); a secret one is never shown again. */
#[ORM\Entity]
#[ORM\Table(name: 'stack_variables')]
#[ORM\UniqueConstraint(columns: ['stack_id', 'service', 'name'])]
class StackVariable
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Stack $stack,
        #[ORM\Column(length: 31)]
        private string $service,
        #[ORM\Column(length: 64)]
        private string $name,
        #[ORM\Column(name: 'var_value', type: 'text')]
        private string $value,
        #[ORM\Column]
        private bool $secret,
    ) {
        $this->id = Wire::id();
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getStack(): Stack
    {
        return $this->stack;
    }

    public function getService(): string
    {
        return $this->service;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** The encrypted value */
    public function getValue(): string
    {
        return $this->value;
    }

    public function isSecret(): bool
    {
        return $this->secret;
    }

    public function set(string $value, bool $secret): void
    {
        $this->value = $value;
        $this->secret = $secret;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
