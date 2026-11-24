<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Where the records of a zone go: the own PowerDNS (`p-dns`), Cloudflare, Hetzner, or `manual` (display only). Operators manage them; the token is write-only. */
#[ORM\Entity]
#[ORM\Table(name: 'dns_providers')]
class DnsProvider
{
    public const TYPES = ['powerdns-local', 'cloudflare', 'hetzner', 'manual'];

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    /** unchecked, ok, error */
    #[ORM\Column(length: 20)]
    private string $status = 'unchecked';

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $diagnosis = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastCheckedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /**
     * @param string|null  $apiToken          encrypted (`Secrets`), never returned
     * @param list<string> $secondaryNodeIds
     * @param list<string> $nameservers
     */
    public function __construct(
        #[ORM\Column(length: 80)]
        private string $name,
        #[ORM\Column(length: 20)]
        private string $type,
        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $apiToken = null,
        #[ORM\Column(length: 8, nullable: true)]
        private ?string $tokenPrefix = null,
        #[ORM\Column(length: 100, nullable: true)]
        private ?string $accountId = null,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $primaryNodeId = null,
        #[ORM\Column(type: 'json')]
        private array $secondaryNodeIds = [],
        #[ORM\Column(type: 'json')]
        private array $nameservers = [],
        #[ORM\Column(nullable: true)]
        private ?int $defaultTtl = null,
        #[ORM\Column]
        private bool $isDefault = false,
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

    public function getType(): string
    {
        return $this->type;
    }

    public function getApiToken(): ?string
    {
        return $this->apiToken;
    }

    public function getAccountId(): ?string
    {
        return $this->accountId;
    }

    public function getPrimaryNodeId(): ?string
    {
        return $this->primaryNodeId;
    }

    /** @return list<string> */
    public function getSecondaryNodeIds(): array
    {
        return $this->secondaryNodeIds;
    }

    /** @return list<string> */
    public function getNameservers(): array
    {
        return $this->nameservers;
    }

    public function getDefaultTtl(): ?int
    {
        return $this->defaultTtl;
    }

    public function isDefault(): bool
    {
        return $this->isDefault;
    }

    public function isPowerDns(): bool
    {
        return $this->type === 'powerdns-local';
    }

    /**
     * @param list<string> $secondaryNodeIds
     * @param list<string> $nameservers
     */
    public function change(string $name, string $type, ?string $accountId, ?string $primaryNodeId, array $secondaryNodeIds, array $nameservers, ?int $defaultTtl, bool $isDefault): void
    {
        [$this->name, $this->type, $this->accountId, $this->primaryNodeId, $this->secondaryNodeIds, $this->nameservers, $this->defaultTtl, $this->isDefault] = [$name, $type, $accountId, $primaryNodeId, $secondaryNodeIds, $nameservers, $defaultTtl, $isDefault];
    }

    /** `null` clears the token */
    public function setToken(?string $encrypted, ?string $prefix): void
    {
        [$this->apiToken, $this->tokenPrefix] = [$encrypted, $prefix];
    }

    /** @param array<string, mixed>|null $diagnosis */
    public function recordCheck(bool $ok, ?array $diagnosis): void
    {
        $this->status = $ok ? 'ok' : 'error';
        $this->diagnosis = $ok ? null : $diagnosis;
        $this->lastCheckedAt = new \DateTimeImmutable();
    }

    /** @return array<string, mixed> */
    public function toArray(int $zoneCount): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'type' => $this->type,
            'status' => $this->status,
            'diagnosis' => $this->diagnosis,
            'apiTokenSet' => $this->apiToken !== null,
            'tokenPrefix' => $this->tokenPrefix,
            'accountId' => $this->accountId,
            'primaryNodeId' => $this->primaryNodeId,
            'secondaryNodeIds' => $this->secondaryNodeIds,
            'nameservers' => $this->nameservers,
            'defaultTtl' => $this->defaultTtl,
            'isDefault' => $this->isDefault,
            'zoneCount' => $zoneCount,
            'lastCheckedAt' => Wire::iso($this->lastCheckedAt),
            'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
