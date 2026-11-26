<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A public hostname of a tunnel. Two separate configurations that are watched separately: the DNS record (`CNAME host → <uuid>.cfargotunnel.com`,
 * `dnsState`) and the route in the tunnel configuration (`ingressState`).
 */
#[ORM\Entity]
#[ORM\Table(name: 'dns_tunnel_hostnames')]
#[ORM\UniqueConstraint(columns: ['hostname'])]
class DnsTunnelHostname
{
    public const STATES = ['ok', 'pending', 'missing', 'drift', 'error'];

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column(length: 10)]
    private string $dnsState = 'pending';

    #[ORM\Column(length: 10)]
    private string $ingressState = 'pending';

    /** The `DnsRecord` of the CNAME (origin `ingress`) */
    #[ORM\Column(length: 26, nullable: true)]
    private ?string $dnsRecordId = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastSyncAt = null;

    #[ORM\Column(length: 60, nullable: true)]
    private ?string $lastError = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private DnsTunnel $tunnel,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private DnsZone $zone,
        #[ORM\Column(length: 253)]
        private string $hostname,
        #[ORM\Column(length: 255)]
        private string $service,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getTunnel(): DnsTunnel
    {
        return $this->tunnel;
    }

    public function getZone(): DnsZone
    {
        return $this->zone;
    }

    public function getHostname(): string
    {
        return $this->hostname;
    }

    public function getService(): string
    {
        return $this->service;
    }

    public function getDnsRecordId(): ?string
    {
        return $this->dnsRecordId;
    }

    public function setDns(string $state, ?string $recordId = null): void
    {
        $this->dnsState = $state;
        $recordId === null || $this->dnsRecordId = $recordId;
    }

    public function setIngress(string $state): void
    {
        $this->ingressState = $state;
    }

    public function checked(?string $error = null): void
    {
        [$this->lastSyncAt, $this->lastError] = [new \DateTimeImmutable(), $error];
    }

    public function failed(string $code): void
    {
        [$this->dnsState, $this->ingressState] = [$this->dnsState === 'ok' ? 'ok' : 'error', $this->ingressState === 'ok' ? 'ok' : 'error'];
        $this->checked($code);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tunnelId' => $this->tunnel->getId(), 'hostname' => $this->hostname, 'zoneId' => $this->zone->getId(), 'service' => $this->service, 'dnsState' => $this->dnsState,
            'ingressState' => $this->ingressState, 'lastSyncAt' => Wire::iso($this->lastSyncAt), 'lastError' => $this->lastError, 'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
