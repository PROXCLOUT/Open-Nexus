<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A Cloudflare Tunnel of an account (a `DnsProvider` with `accountId`), read from the provider and optionally assigned to a customer or subscription (ADR-0025 §6). */
#[ORM\Entity]
#[ORM\Table(name: 'dns_tunnels')]
#[ORM\UniqueConstraint(columns: ['provider_id', 'tunnel_id'])]
class DnsTunnel
{
    public const STATUSES = ['healthy', 'degraded', 'down', 'inactive', 'unknown'];

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column(length: 12)]
    private string $status = 'unknown';

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $customerId = null;

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $subscriptionId = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastSyncAt = null;

    /** Problem code of the last failed read, never provider text */
    #[ORM\Column(length: 60, nullable: true)]
    private ?string $lastError = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private DnsProvider $provider,
        /** The tunnel's UUID at Cloudflare */
        #[ORM\Column(length: 36)]
        private string $tunnelId,
        #[ORM\Column(length: 120)]
        private string $name,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getProvider(): DnsProvider
    {
        return $this->provider;
    }

    public function getTunnelId(): string
    {
        return $this->tunnelId;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getCustomerId(): ?string
    {
        return $this->customerId;
    }

    public function getSubscriptionId(): ?string
    {
        return $this->subscriptionId;
    }

    /** `<uuid>.cfargotunnel.com`: what a hostname's CNAME points to */
    public function cnameTarget(): string
    {
        return strtolower($this->tunnelId).'.cfargotunnel.com';
    }

    public function assign(?string $customerId, ?string $subscriptionId): void
    {
        [$this->customerId, $this->subscriptionId] = [$customerId, $subscriptionId];
    }

    public function observed(string $name, string $status): void
    {
        [$this->name, $this->status, $this->lastSyncAt, $this->lastError] = [$name, in_array($status, self::STATUSES, true) ? $status : 'unknown', new \DateTimeImmutable(), null];
    }

    public function failed(string $code): void
    {
        [$this->lastError, $this->lastSyncAt] = [$code, new \DateTimeImmutable()];
    }

    public function markUnknown(): void
    {
        $this->status = 'unknown';
    }

    /**
     * @param list<array<string, mixed>> $hostnames
     * @param list<string>               $permissions
     *
     * @return array<string, mixed>
     */
    public function toArray(array $hostnames, array $permissions): array
    {
        return [
            'id' => $this->id, 'providerId' => $this->provider->getId(), 'tunnelId' => $this->tunnelId, 'name' => $this->name, 'status' => $this->status, 'cnameTarget' => $this->cnameTarget(),
            'customerId' => $this->customerId, 'subscriptionId' => $this->subscriptionId, 'hostnames' => $hostnames, 'lastSyncAt' => Wire::iso($this->lastSyncAt), 'lastError' => $this->lastError,
            'permissions' => $permissions, 'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
