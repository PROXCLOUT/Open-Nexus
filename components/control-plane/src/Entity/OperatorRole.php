<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A custom operator role (ADR-0021): a named set of capabilities from the operator catalog. The built-in roles live in code (`OperatorRoles::BUILTIN`). */
#[ORM\Entity]
#[ORM\Table(name: 'operator_roles')]
class OperatorRole
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /**
     * @param list<string> $capabilities
     */
    public function __construct(
        #[ORM\Column(length: 60)]
        private string $name,
        #[ORM\Column(length: 300, nullable: true)]
        private ?string $description,
        #[ORM\Column(type: 'json')]
        private array $capabilities,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    /** @return list<string> */
    public function getCapabilities(): array
    {
        return $this->capabilities;
    }

    /** @param list<string> $capabilities */
    public function update(string $name, ?string $description, array $capabilities): void
    {
        $this->name = $name;
        $this->description = $description;
        $this->capabilities = $capabilities;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
