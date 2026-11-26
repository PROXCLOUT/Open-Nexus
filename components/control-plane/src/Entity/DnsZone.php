<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\Scoped;
use Doctrine\ORM\Mapping as ORM;

/** The DNS zone of a domain of a subscription; the records and their state are the desired state, the provider (nexusd or an API) only gets written to. */
#[ORM\Entity]
#[ORM\Table(name: 'dns_zones')]
#[ORM\Index(columns: ['subscription_id'])]
class DnsZone implements Scoped
{
    /** @var array{status: string, found: list<string>, checkedAt: string|null} */
    #[ORM\Column(type: 'json')]
    private array $delegation = ['status' => 'unknown', 'found' => [], 'checkedAt' => null];

    /** @var array{enabled: bool, status: string, dsRecords: list<array<string, mixed>>} */
    #[ORM\Column(type: 'json')]
    private array $dnssec = ['enabled' => false, 'status' => 'off', 'dsRecords' => []];

    #[ORM\Column(nullable: true)]
    private ?int $serial = null;

    /** @var array{status: string, nodes: list<array<string, mixed>>, checkedAt: string|null} */
    #[ORM\Column(type: 'json')]
    private array $sync = ['status' => 'syncing', 'nodes' => [], 'checkedAt' => null];

    /** Same as `sync.status`, a column of its own for filtering */
    #[ORM\Column(length: 20)]
    private string $syncStatus = 'syncing';

    /** provisioning, active, error, deleting */
    #[ORM\Column(length: 20)]
    private string $status = 'provisioning';

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastCheckAt = null;

    /** The zone's id at the provider (Cloudflare); zones are addressed by it, never by name */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $providerZoneId = null;

    /** pending, initializing, active, error, disabled: the state at the provider (`active` is not the registrar delegation) */
    #[ORM\Column(length: 12)]
    private string $providerStatus = 'active';

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastReconciledAt = null;

    /** Problem code of the last failed write or reconcile, never provider text */
    #[ORM\Column(length: 60, nullable: true)]
    private ?string $lastSyncError = null;

    /** @var list<string> ids of the provider records this platform created, adopted or took over: only those are ever deleted there */
    #[ORM\Column(type: 'json')]
    private array $managedProviderIds = [];

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @param list<string> $nameservers the nameservers the customer sets at the registrar */
    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private Subscription $subscription,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private DnsProvider $provider,
        #[ORM\Column(length: 253, unique: true)]
        private string $domain,
        #[ORM\Column(type: 'json')]
        private array $nameservers = [],
        #[ORM\Column]
        private bool $mailManaged = true,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
        $this->delegation['status'] = $provider->getType() === 'cloudflare' ? 'external' : 'unknown';
        $this->sync['status'] = $this->syncStatus = $provider->isPowerDns() ? 'syncing' : 'not_applicable';
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function customerId(): string
    {
        return $this->subscription->customerId();
    }

    public function subscriptionId(): ?string
    {
        return $this->subscription->getId();
    }

    public function getSubscription(): Subscription
    {
        return $this->subscription;
    }

    public function getProvider(): DnsProvider
    {
        return $this->provider;
    }

    public function getDomain(): string
    {
        return $this->domain;
    }

    /** @return list<string> */
    public function getNameservers(): array
    {
        return $this->nameservers;
    }

    public function isMailManaged(): bool
    {
        return $this->mailManaged;
    }

    public function setMailManaged(bool $managed): void
    {
        $this->mailManaged = $managed;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getProviderZoneId(): ?string
    {
        return $this->providerZoneId;
    }

    public function getProviderStatus(): string
    {
        return $this->providerStatus;
    }

    /** @param list<string>|null $nameservers */
    public function setProviderZone(string $id, string $status, ?array $nameservers = null): void
    {
        [$this->providerZoneId, $this->providerStatus] = [$id, $status];
        $nameservers === null || $nameservers === [] || $this->nameservers = $nameservers;
        // `active` at the provider: nothing more to delegate for us; `pending`: the registrar must still point to the nameservers
        $this->delegation['status'] = in_array($status, ['pending', 'initializing'], true) ? 'pending' : ($this->provider->getType() === 'cloudflare' ? 'external' : $this->delegation['status']);
    }

    public function getLastReconciledAt(): ?\DateTimeImmutable
    {
        return $this->lastReconciledAt;
    }

    public function reconciled(): void
    {
        $this->lastReconciledAt = new \DateTimeImmutable();
    }

    public function getLastSyncError(): ?string
    {
        return $this->lastSyncError;
    }

    public function setLastSyncError(?string $code): void
    {
        $this->lastSyncError = $code;
    }

    /** @return list<string> */
    public function getManagedProviderIds(): array
    {
        return $this->managedProviderIds;
    }

    public function manageProviderId(string $id): void
    {
        in_array($id, $this->managedProviderIds, true) || $this->managedProviderIds[] = $id;
    }

    public function releaseProviderId(string $id): void
    {
        $this->managedProviderIds = array_values(array_diff($this->managedProviderIds, [$id]));
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
    }

    public function getLastCheckAt(): ?\DateTimeImmutable
    {
        return $this->lastCheckAt;
    }

    public function touchCheck(): void
    {
        $this->lastCheckAt = new \DateTimeImmutable();
    }

    /** @return array{enabled: bool, status: string, dsRecords: list<array<string, mixed>>} */
    public function getDnssec(): array
    {
        return $this->dnssec;
    }

    /** @param list<array<string, mixed>> $ds */
    public function setDnssec(bool $enabled, string $status, array $ds): void
    {
        $this->dnssec = ['enabled' => $enabled, 'status' => $status, 'dsRecords' => $ds];
    }

    /** @return array{status: string, found: list<string>, checkedAt: string|null} */
    public function getDelegation(): array
    {
        return $this->delegation;
    }

    /** @param array{status: string, found: list<string>, checkedAt: string|null} $delegation */
    public function setDelegation(array $delegation): void
    {
        $this->delegation = $delegation;
    }

    public function getSerial(): ?int
    {
        return $this->serial;
    }

    public function setSerial(?int $serial): void
    {
        $this->serial = $serial;
    }

    /** @param list<array<string, mixed>> $nodes */
    public function setSync(string $status, array $nodes): void
    {
        $this->sync = ['status' => $status, 'nodes' => $nodes, 'checkedAt' => Wire::iso(new \DateTimeImmutable())];
        $this->syncStatus = $status;
    }

    /** @return array<string, mixed> */
    public function toArray(bool $operator, int $recordCount, array $permissions, int $driftCount = 0): array
    {
        return [
            'id' => $this->id,
            'domain' => $this->domain,
            'subscriptionId' => $this->subscription->getId(),
            'customerId' => $this->subscription->customerId(),
            'providerId' => $this->provider->getId(),
            'providerType' => $this->provider->getType(),
            'nameservers' => $this->nameservers,
            'delegation' => $this->delegation,
            'dnssec' => $this->dnssec,
            'serial' => $this->serial,
            'sync' => ['status' => $this->sync['status'], 'checkedAt' => $this->sync['checkedAt']] + ($operator ? ['nodes' => $this->sync['nodes']] : []),
            'mailManaged' => $this->mailManaged,
            'recordCount' => $recordCount,
            'permissions' => $permissions,
            'createdAt' => Wire::iso($this->createdAt),
            'providerZoneId' => $operator ? $this->providerZoneId : null,
            'providerStatus' => $this->providerStatus,
            'lastReconciledAt' => Wire::iso($this->lastReconciledAt),
            'lastSyncError' => $this->lastSyncError,
            'driftCount' => $driftCount,
        ];
    }
}
