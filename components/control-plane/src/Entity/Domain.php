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
    }

    public function getHostname(): string
    {
        return $this->hostname;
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
            'certificate' => $this->certificate,
            'verification' => [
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
