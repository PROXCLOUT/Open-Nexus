<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * An integration (ADR-0013): a codeless connector to an external system, defined by an operator. The definition (connection, auth, limits) lives
 * in typed columns and JSON; routes, actions, subscriptions and cards are separate rows. Secrets are never part of it (`IntegrationSecret`).
 */
#[ORM\Entity]
#[ORM\Table(name: 'integrations')]
#[ORM\UniqueConstraint(columns: ['item_key'])]
class Integration
{
    #[ORM\Id, ORM\Column(length: 26)]
    public string $id;

    #[ORM\Column]
    public int $version = 1;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column]
    public \DateTimeImmutable $updatedAt;

    /** `unknown`, `ok`, `error`, `disabled` */
    #[ORM\Column(length: 12)]
    public string $state = 'unknown';

    /** @var array<string, mixed> `{lastCheckAt, lastSuccessAt, lastError, consecutiveFailures}` */
    #[ORM\Column(type: 'json')]
    public array $statusData = [];

    /**
     * @param array<string, mixed>  $auth
     * @param list<string>          $egress
     * @param array<string, string> $defaultHeaders
     * @param array<string, mixed>  $rateLimit
     * @param array<string, mixed>  $sso
     */
    public function __construct(
        #[ORM\Column(name: 'item_key', length: 31)]
        public string $key,
        #[ORM\Column(length: 80)]
        public string $name,
        #[ORM\Column(length: 1000, nullable: true)]
        public ?string $description,
        #[ORM\Column(length: 60, nullable: true)]
        public ?string $templateId,
        #[ORM\Column(length: 2048)]
        public string $baseUrl,
        #[ORM\Column(length: 500, nullable: true)]
        public ?string $healthPath,
        #[ORM\Column(type: 'json')]
        public array $egress,
        #[ORM\Column(type: 'json')]
        public array $auth,
        #[ORM\Column(type: 'json')]
        public array $defaultHeaders,
        #[ORM\Column]
        public int $timeoutSeconds,
        #[ORM\Column(type: 'json')]
        public array $rateLimit,
        #[ORM\Column]
        public int $retentionDays,
        #[ORM\Column(type: 'json')]
        public array $sso,
        #[ORM\Column]
        public bool $enabled,
        #[ORM\Column(length: 180)]
        public string $createdBy,
    ) {
        $this->id = Wire::id();
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
    }

    public function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }
}
