<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\InProject;
use Doctrine\ORM\Mapping as ORM;

/** A hostname of an environment, routed to one of its services once its ownership is proven (TXT record). */
#[ORM\Entity]
#[ORM\Table(name: 'domains')]
class Domain implements InProject
{
    public const CHALLENGE_PREFIX = '_opennexus-challenge.';

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    /** pending, active, failed */
    #[ORM\Column(length: 20)]
    private string $certificate = 'pending';

    /** pending, verified, failed: only verified domains are routed */
    #[ORM\Column(length: 20)]
    private string $verificationStatus = 'pending';

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $verificationToken;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $verificationCheckedAt = null;

    /** Start of the 7-day verification window */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $verificationStartedAt;

    /** The DNS zone (of a provider we manage) that carries this hostname; null = the customer sets the records at the registrar */
    #[ORM\Column(length: 26, nullable: true)]
    private ?string $dnsZoneId = null;

    /** @var list<array{hostname: string, redirectUntil: string|null}> earlier names after a rename; `redirectUntil` set = still a 301 to the current name */
    #[ORM\Column(type: 'json', options: ['default' => '[]'])]
    private array $previousHostnames = [];

    /** @var array{hostname: string, redirectDays: int, token: string|null, startedAt: string}|null a rename waiting for the proof of the new name */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $pendingRename = null;

    /** The server domain below which this temporary address was issued (ADR-0019); null = not a temporary address */
    #[ORM\Column(length: 26, nullable: true)]
    private ?string $serverDomainId = null;

    /** Temporary addresses only: from then on the route is removed; null = never */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $expiresAt = null;

    /** The reminder 24 h before expiry went out */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $expiryNotifiedAt = null;

    /** The stack this domain is routed to (ADR-0030, operator stacks); null = routed to `service` or not at all. Exclusive with `service`. */
    #[ORM\Column(length: 26, nullable: true)]
    private ?string $stackId = null;

    /** Handed out automatically with a new service (not counted against `maxTemporaryAddresses`) */
    #[ORM\Column(options: ['default' => false])]
    private bool $autoIssued = false;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Environment $environment,
        #[ORM\Column(length: 253, unique: true)]
        private string $hostname,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?Service $service = null,
        /** Address below the base domain handed out by the platform: verified from the start, not counted against `maxDomains` */
        #[ORM\Column]
        private bool $platform = false,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
        $this->verificationToken = $platform ? null : bin2hex(random_bytes(16));
        $this->verificationStartedAt = $platform ? null : $this->createdAt;
        $this->verificationStatus = $platform ? 'verified' : 'pending';
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function customerId(): string
    {
        return $this->environment->customerId();
    }

    public function subscriptionId(): ?string
    {
        return $this->environment->subscriptionId();
    }

    public function projectId(): string
    {
        return $this->environment->projectId();
    }

    public function getEnvironment(): Environment
    {
        return $this->environment;
    }

    public function getSubscription(): Subscription
    {
        return $this->environment->getSubscription();
    }

    public function getService(): ?Service
    {
        return $this->service;
    }

    public function routeTo(?Service $service): void
    {
        $this->service = $service;
        $this->stackId = null; // a domain is routed to a service, to a stack or to nothing
    }

    public function getStackId(): ?string
    {
        return $this->stackId;
    }

    /** Routes the domain to the single routed service of a stack (the stack decides service and port); `null` removes the route */
    public function routeToStack(?string $stackId): void
    {
        $this->stackId = $stackId;
        $stackId === null || $this->service = null;
    }

    public function getHostname(): string
    {
        return $this->hostname;
    }

    public function getDnsZoneId(): ?string
    {
        return $this->dnsZoneId;
    }

    public function linkZone(?string $zoneId): void
    {
        $this->dnsZoneId = $zoneId;
    }

    /** @return list<array{hostname: string, redirectUntil: string|null}> */
    public function getPreviousHostnames(): array
    {
        return $this->previousHostnames;
    }

    /** @param list<array{hostname: string, redirectUntil: string|null}> $previous */
    public function setPreviousHostnames(array $previous): void
    {
        $this->previousHostnames = array_values($previous);
    }

    /** @return array{hostname: string, redirectDays: int, token: string|null, startedAt: string}|null */
    public function getPendingRename(): ?array
    {
        return $this->pendingRename;
    }

    public function startRename(string $hostname, int $redirectDays, bool $needsProof): void
    {
        $this->pendingRename = ['hostname' => $hostname, 'redirectDays' => $redirectDays, 'token' => $needsProof ? bin2hex(random_bytes(16)) : null, 'startedAt' => (new \DateTimeImmutable())->format(\DATE_ATOM)];
    }

    public function clearRename(): void
    {
        $this->pendingRename = null;
    }

    /** The new name is routed: from now on this domain is `$hostname`; the old one is remembered (with its 301 until `$redirectUntil`) */
    public function applyRename(string $hostname, bool $platform, ?\DateTimeImmutable $redirectUntil): void
    {
        $previous = array_values(array_filter($this->previousHostnames, static fn (array $p) => $p['hostname'] !== $hostname));
        $previous[] = ['hostname' => $this->hostname, 'redirectUntil' => $redirectUntil?->format(\DATE_ATOM)];
        $this->previousHostnames = $previous;
        $this->hostname = $hostname;
        $this->platform = $platform;
        $this->pendingRename = null;
        // a new name outside of the server domain makes it a normal domain: the temporary lease ends
        $this->serverDomainId = null;
        $this->expiresAt = null;
        $this->expiryNotifiedAt = null;
        $this->autoIssued = false;
        $this->markVerified();
    }

    /** Makes this a temporary address below a server domain: platform-like (verified, not counted as an own domain) */
    public function makeTemporary(ServerDomain $serverDomain, ?\DateTimeImmutable $expiresAt, bool $auto = false): void
    {
        $this->serverDomainId = $serverDomain->getId();
        $this->expiresAt = $expiresAt;
        $this->autoIssued = $auto;
        $this->platform = true;
        $this->markVerified();
    }

    public function isTemporary(): bool
    {
        return $this->serverDomainId !== null;
    }

    public function getServerDomainId(): ?string
    {
        return $this->serverDomainId;
    }

    public function isAutoIssued(): bool
    {
        return $this->autoIssued;
    }

    public function getExpiresAt(): ?\DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function expireAt(?\DateTimeImmutable $expiresAt): void
    {
        $this->expiresAt = $expiresAt;
        $this->expiryNotifiedAt = null;
    }

    public function getExpiryNotifiedAt(): ?\DateTimeImmutable
    {
        return $this->expiryNotifiedAt;
    }

    public function markExpiryNotified(\DateTimeImmutable $at): void
    {
        $this->expiryNotifiedAt = $at;
    }

    /** `temporary` (below a server domain), `platform` (below the base domain), `custom` (the customer's own, proven) */
    public function kind(): string
    {
        return $this->serverDomainId !== null ? 'temporary' : ($this->platform ? 'platform' : 'custom');
    }

    public function isPlatform(): bool
    {
        return $this->platform;
    }

    public function isVerified(): bool
    {
        return $this->verificationStatus === 'verified';
    }

    public function isVerificationPending(): bool
    {
        return $this->verificationStatus === 'pending';
    }

    public function getCertificate(): string
    {
        return $this->certificate;
    }

    public function setCertificate(string $certificate): void
    {
        $this->certificate = $certificate;
    }

    public function getVerificationStatus(): string
    {
        return $this->verificationStatus;
    }

    public function getVerificationToken(): ?string
    {
        return $this->verificationToken;
    }

    public function getVerificationStartedAt(): ?\DateTimeImmutable
    {
        return $this->verificationStartedAt;
    }

    public function markVerified(): void
    {
        $this->verificationStatus = 'verified';
        $this->verificationToken = null;
        $this->verificationStartedAt = null;
    }

    public function recordCheck(\DateTimeImmutable $at): void
    {
        $this->verificationCheckedAt = $at;
    }

    public function failVerification(): void
    {
        $this->verificationStatus = 'failed';
    }

    /** Failed domains get a fresh window (and a fresh proof value) when the customer asks again */
    public function restartVerification(): void
    {
        $this->verificationStatus = 'pending';
        $this->verificationStartedAt = new \DateTimeImmutable();
        $this->verificationToken ??= bin2hex(random_bytes(16));
    }

    /**
     * @param array{type: string, value: string} $dnsTarget
     * @param list<string>                       $permissions
     */
    public function toArray(array $dnsTarget): array
    {
        return [
            'id' => $this->id,
            'hostname' => $this->hostname,
            'subscriptionId' => $this->environment->subscriptionId(),
            'projectId' => $this->environment->projectId(),
            'environmentId' => $this->environment->getId(),
            'customerId' => $this->environment->customerId(),
            'serviceId' => $this->service?->getId(),
            'stackId' => $this->stackId,
            'dnsZoneId' => $this->dnsZoneId,
            'kind' => $this->kind(),
            'serverDomainId' => $this->serverDomainId,
            'expiresAt' => Wire::iso($this->expiresAt),
            'previousHostnames' => $this->previousHostnames,
            'pendingRename' => $this->pendingRename === null ? null : ['hostname' => $this->pendingRename['hostname'], 'redirectDays' => $this->pendingRename['redirectDays'], 'startedAt' => $this->pendingRename['startedAt']],
            'certificate' => $this->certificate,
            'verification' => $this->pendingRename !== null && $this->pendingRename['token'] !== null ? [
                // while a rename waits for its proof, the customer has to act on the NEW name
                'status' => 'pending',
                'txtName' => self::CHALLENGE_PREFIX.$this->pendingRename['hostname'],
                'txtValue' => $this->pendingRename['token'],
                'checkedAt' => Wire::iso($this->verificationCheckedAt),
            ] : [
                'status' => $this->verificationStatus,
                'txtName' => $this->verificationToken === null ? null : self::CHALLENGE_PREFIX.$this->hostname,
                'txtValue' => $this->verificationToken,
                'checkedAt' => Wire::iso($this->verificationCheckedAt),
            ],
            'dnsTarget' => $dnsTarget,
            'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
