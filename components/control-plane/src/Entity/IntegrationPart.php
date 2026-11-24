<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** What routes, actions, subscriptions and cards of an integration have in common: a key (unique per integration) and the definition as JSON. */
#[ORM\MappedSuperclass]
abstract class IntegrationPart
{
    #[ORM\Id, ORM\Column(length: 26)]
    public string $id;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column]
    public \DateTimeImmutable $updatedAt;

    /** @param array<string, mixed> $def */
    public function __construct(
        #[ORM\Column(length: 26)]
        public string $integrationId,
        #[ORM\Column(name: 'item_key', length: 31)]
        public string $key,
        #[ORM\Column(type: 'json')]
        public array $def,
        #[ORM\Column]
        public bool $enabled = true,
    ) {
        $this->id = Wire::id();
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
    }

    /** @param array<string, mixed> $def */
    public function replace(array $def, bool $enabled): void
    {
        $this->def = $def;
        $this->enabled = $enabled;
        $this->updatedAt = new \DateTimeImmutable();
    }
}
