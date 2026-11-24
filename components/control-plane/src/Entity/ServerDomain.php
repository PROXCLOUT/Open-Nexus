<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A domain an operator connected to a server (node): `*.<hostname>` points to the node, one wildcard certificate covers it, and
 * temporary addresses (`<name>.<hostname>`, ADR-0019) are issued below it. Not owned by a customer: operators manage it,
 * `customerSelectable` decides whether customers may issue addresses on it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'server_domains')]
class ServerDomain
{
    public const PURPOSES = ['temporary'];
    /** pending (job queued), verifying (waits for the TXT proof), configuring (record + certificate), ready, error, disconnecting */
    public const STATUSES = ['pending', 'verifying', 'configuring', 'ready', 'error', 'disconnecting'];
    public const CHALLENGE_PREFIX = '_opennexus-challenge.';

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column(length: 20)]
    private string $status = 'pending';

    /** The registrable zone at the provider that carries the wildcard record (found while connecting) */
    #[ORM\Column(length: 253, nullable: true)]
    private ?string $zone = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $verificationToken;

    /** @var array{status: string, checkedAt: string|null, code: string|null} `ok|missing|unknown|error` of the wildcard record */
    #[ORM\Column(type: 'json')]
    private array $record = ['status' => 'unknown', 'checkedAt' => null, 'code' => null];

    /** @var array{status: string, notAfter: string|null, checkedAt: string|null, code: string|null} the wildcard certificate `*.<hostname>` */
    #[ORM\Column(type: 'json')]
    private array $certificate = ['status' => 'none', 'notAfter' => null, 'checkedAt' => null, 'code' => null];

    /** Problem code of the last failed step */
    #[ORM\Column(length: 60, nullable: true)]
    private ?string $lastErrorCode = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $startedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $checkedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Node $node,
        #[ORM\Column(length: 253, unique: true)]
        private string $hostname,
        /** null = `manual`: the operator sets the records at the registrar */
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $dnsProviderId = null,
        #[ORM\Column(length: 20)]
        private string $purpose = 'temporary',
        #[ORM\Column]
        private bool $isDefault = false,
        #[ORM\Column]
        private bool $customerSelectable = false,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
        $this->startedAt = $this->createdAt;
        $this->verificationToken = bin2hex(random_bytes(16));
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getNode(): Node
    {
        return $this->node;
    }

    public function getHostname(): string
    {
        return $this->hostname;
    }

    public function getDnsProviderId(): ?string
    {
        return $this->dnsProviderId;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
    }

    public function isReady(): bool
    {
        return $this->status === 'ready';
    }

    public function isDefault(): bool
    {
        return $this->isDefault;
    }

    public function isCustomerSelectable(): bool
    {
        return $this->customerSelectable;
    }

    public function change(bool $isDefault, bool $customerSelectable): void
    {
        $this->isDefault = $isDefault;
        $this->customerSelectable = $customerSelectable;
    }

    public function getZone(): ?string
    {
        return $this->zone;
    }

    public function setZone(?string $zone): void
    {
        $this->zone = $zone;
    }

    public function getVerificationToken(): ?string
    {
        return $this->verificationToken;
    }

    public function getStartedAt(): ?\DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function proven(): void
    {
        $this->verificationToken = null;
        $this->startedAt = null;
    }

    public function setRecord(string $status, \DateTimeImmutable $at, ?string $code = null): void
    {
        $this->record = ['status' => $status, 'checkedAt' => Wire::iso($at), 'code' => $code];
    }

    /** @return array{status: string, checkedAt: string|null, code: string|null} */
    public function getRecord(): array
    {
        return $this->record;
    }

    public function setCertificate(string $status, \DateTimeImmutable $at, ?string $notAfter = null, ?string $code = null): void
    {
        $this->certificate = ['status' => $status, 'notAfter' => $notAfter, 'checkedAt' => Wire::iso($at), 'code' => $code];
    }

    /** @return array{status: string, notAfter: string|null, checkedAt: string|null, code: string|null} */
    public function getCertificate(): array
    {
        return $this->certificate;
    }

    public function getLastErrorCode(): ?string
    {
        return $this->lastErrorCode;
    }

    public function setLastErrorCode(?string $code): void
    {
        $this->lastErrorCode = $code;
    }

    public function recordCheck(\DateTimeImmutable $at): void
    {
        $this->checkedAt = $at;
    }

    /** Does the hostname belong below this domain (`<label>.<hostname>`)? */
    public function covers(string $hostname): bool
    {
        return str_ends_with($hostname, '.'.$this->hostname);
    }

    /**
     * @param array{type: string, value: string} $target    where the wildcard record points
     * @param int                                $addresses temporary addresses below this domain
     *
     * @return array<string, mixed>
     */
    public function toArray(array $target, int $addresses): array
    {
        return [
            'id' => $this->id,
            'nodeId' => $this->node->getId(),
            'nodeName' => $this->node->getName(),
            'hostname' => $this->hostname,
            'wildcard' => '*.'.$this->hostname,
            'purpose' => $this->purpose,
            'dnsProviderId' => $this->dnsProviderId,
            'zone' => $this->zone,
            'status' => $this->status,
            'isDefault' => $this->isDefault,
            'customerSelectable' => $this->customerSelectable,
            'verification' => [
                'txtName' => $this->verificationToken === null ? null : self::CHALLENGE_PREFIX.$this->hostname,
                'txtValue' => $this->verificationToken,
            ],
            'dnsTarget' => $target,
            'record' => $this->record,
            'certificate' => $this->certificate,
            'lastErrorCode' => $this->lastErrorCode,
            'temporaryAddresses' => $addresses,
            'exampleAddress' => 'blue-fox-4f2a.'.$this->hostname,
            'checkedAt' => Wire::iso($this->checkedAt),
            'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
