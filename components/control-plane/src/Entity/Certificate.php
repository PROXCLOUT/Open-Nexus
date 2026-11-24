<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\Scoped;
use Doctrine\ORM\Mapping as ORM;

/**
 * A TLS certificate of a hostname. The edge (`p-edge`) holds the certificate and its key; the control plane keeps only what is shown:
 * issuer, validity, status. The private key of a custom certificate is never stored here.
 */
#[ORM\Entity]
#[ORM\Table(name: 'certificates')]
#[ORM\Index(columns: ['subscription_id'])]
class Certificate implements Scoped
{
    public const ISSUERS = ['letsencrypt', 'letsencrypt-staging', 'custom', 'cloudflare-origin'];

    /** pending, issued, renewing, failed, expired */
    #[ORM\Column(length: 20)]
    private string $status = 'pending';

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $notBefore = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $notAfter = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastAttemptAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $nextAttemptAt = null;

    /** @var array<string, mixed>|null `ErrorDiagnosis` of the last failed attempt */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $lastError = null;

    /** Short code of the last error (`rate_limited`, …) */
    #[ORM\Column(length: 40, nullable: true)]
    private ?string $lastErrorCode = null;

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private Subscription $subscription,
        #[ORM\Column(length: 253)]
        private string $hostname,
        #[ORM\Column(length: 30)]
        private string $issuer,
        #[ORM\Column(length: 10, nullable: true)]
        private ?string $challenge,
        #[ORM\Column]
        private bool $wildcard,
        #[ORM\Column]
        private bool $autoRenew = true,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?Environment $environment = null,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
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

    public function getEnvironment(): ?Environment
    {
        return $this->environment;
    }

    public function getHostname(): string
    {
        return $this->hostname;
    }

    public function getIssuer(): string
    {
        return $this->issuer;
    }

    public function getChallenge(): ?string
    {
        return $this->challenge;
    }

    public function isWildcard(): bool
    {
        return $this->wildcard;
    }

    public function isCustom(): bool
    {
        return in_array($this->issuer, ['custom', 'cloudflare-origin'], true);
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getNotAfter(): ?\DateTimeImmutable
    {
        return $this->notAfter;
    }

    public function getNextAttemptAt(): ?\DateTimeImmutable
    {
        return $this->nextAttemptAt;
    }

    public function getLastErrorCode(): ?string
    {
        return $this->lastErrorCode;
    }

    public function change(?string $issuer, ?string $challenge, ?bool $autoRenew): void
    {
        $this->issuer = $issuer ?? $this->issuer;
        $this->challenge = $challenge ?? $this->challenge;
        $this->autoRenew = $autoRenew ?? $this->autoRenew;
    }

    public function attempt(): void
    {
        $this->lastAttemptAt = new \DateTimeImmutable();
    }

    /**
     * @param array<string, mixed>|null $error
     */
    public function record(string $status, ?\DateTimeImmutable $notBefore, ?\DateTimeImmutable $notAfter, ?array $error = null, ?string $errorCode = null, ?\DateTimeImmutable $nextAttemptAt = null): void
    {
        [$this->status, $this->notBefore, $this->notAfter, $this->lastError, $this->lastErrorCode, $this->nextAttemptAt] = [$status, $notBefore ?? $this->notBefore, $notAfter ?? $this->notAfter, $error, $errorCode, $nextAttemptAt];
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
    }

    /** @param list<string> $permissions @return array<string, mixed> */
    public function toArray(?string $domainId, array $permissions): array
    {
        return [
            'id' => $this->id,
            'hostname' => $this->hostname,
            'subscriptionId' => $this->subscription->getId(),
            'customerId' => $this->subscription->customerId(),
            'environmentId' => $this->environment?->getId(),
            'domainId' => $domainId,
            'issuer' => $this->issuer,
            'challenge' => $this->challenge,
            'wildcard' => $this->wildcard,
            'status' => $this->status,
            'notBefore' => Wire::iso($this->notBefore),
            'notAfter' => Wire::iso($this->notAfter),
            'autoRenew' => $this->autoRenew,
            'lastAttemptAt' => Wire::iso($this->lastAttemptAt),
            'nextAttemptAt' => Wire::iso($this->nextAttemptAt),
            'lastError' => $this->lastError,
            'permissions' => $permissions,
            'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
