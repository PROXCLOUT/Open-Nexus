<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Variable shared by all services of an environment. A service can override a key with its own variable. Secret values are
 * stored encrypted and never leave the control plane except towards nexusd.
 */
#[ORM\Entity]
#[ORM\Table(name: 'environment_vars')]
#[ORM\UniqueConstraint(columns: ['environment_id', 'name'])]
class EnvironmentVar
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Environment $environment,
        #[ORM\Column(length: 128)]
        private string $name,
        /** Plain text, or ciphertext when `secret` */
        #[ORM\Column(type: 'text')]
        private string $value,
        #[ORM\Column]
        private bool $secret,
        /** Secret without a value (after cloning an environment): services that use it do not start until it is set */
        #[ORM\Column]
        private bool $missing = false,
    ) {
        $this->id = Wire::id();
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getValue(): string
    {
        return $this->value;
    }

    public function isSecret(): bool
    {
        return $this->secret;
    }

    public function isMissing(): bool
    {
        return $this->missing;
    }

    public function set(string $value, bool $secret): void
    {
        [$this->value, $this->secret, $this->missing, $this->updatedAt] = [$value, $secret, false, new \DateTimeImmutable()];
    }

    /** @return array<string, mixed> never carries a secret value */
    public function toArray(): array
    {
        return [
            'key' => $this->name,
            'value' => $this->secret ? null : $this->value,
            'secret' => $this->secret,
            'missing' => $this->missing,
            'updatedAt' => Wire::iso($this->updatedAt),
        ];
    }
}
