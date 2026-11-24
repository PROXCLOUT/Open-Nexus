<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A non-human principal (ADR-0013 no. 6). It acts with the capabilities it names, but never with more than its creator holds at the moment of
 * the call, inside the scope it names (`on_behalf_of` = creator).
 */
#[ORM\Entity]
#[ORM\Table(name: 'service_accounts')]
class ServiceAccount
{
    #[ORM\Id, ORM\Column(length: 26)]
    public string $id;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column]
    public \DateTimeImmutable $updatedAt;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $lastUsedAt = null;

    /**
     * @param list<string>         $capabilities
     * @param array<string, mixed> $scope        `{level, ids}`
     * @param list<string>         $ipAllowlist
     */
    public function __construct(
        #[ORM\Column(length: 80)]
        public string $name,
        #[ORM\Column(length: 500, nullable: true)]
        public ?string $description,
        #[ORM\Column(length: 26, nullable: true)]
        public ?string $integrationId,
        #[ORM\Column(type: 'json')]
        public array $capabilities,
        #[ORM\Column(type: 'json')]
        public array $scope,
        #[ORM\Column(type: 'json')]
        public array $ipAllowlist,
        #[ORM\Column]
        public int $tokenTtlMax,
        #[ORM\Column]
        public int $rateLimitPerMinute,
        #[ORM\Column]
        public bool $enabled,
        #[ORM\Column(length: 26)]
        public string $creatorId,
        #[ORM\Column(length: 180)]
        public string $createdBy,
    ) {
        $this->id = Wire::id();
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
    }
}
