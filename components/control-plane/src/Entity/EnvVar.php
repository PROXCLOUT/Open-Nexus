<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Environment variable of a service. Secret values are stored encrypted and never leave the control plane except towards nexusd. */
#[ORM\Entity]
#[ORM\Table(name: 'env_vars')]
#[ORM\UniqueConstraint(columns: ['service_id', 'name'])]
class EnvVar
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Service $service,
        #[ORM\Column(length: 128)]
        private string $name,
        /** Plain text, or ciphertext when `secret` */
        #[ORM\Column(type: 'text')]
        private string $value,
        #[ORM\Column]
        private bool $secret,
        /** Maintained by the system (database connection, catalog inputs), not editable */
        #[ORM\Column]
        private bool $managed = false,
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

    public function isManaged(): bool
    {
        return $this->managed;
    }

    public function set(string $value, bool $secret): void
    {
        [$this->value, $this->secret, $this->updatedAt] = [$value, $secret, new \DateTimeImmutable()];
    }

    public function toArray(): array
    {
        return [
            'key' => $this->name,
            'value' => $this->secret ? null : $this->value,
            'secret' => $this->secret,
            'managed' => $this->managed,
            'updatedAt' => Wire::iso($this->updatedAt),
        ];
    }
}
