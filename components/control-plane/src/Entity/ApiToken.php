<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A bearer token: a sign-in session (`kind: session`, one per device) or a personal API token (`kind: personal`,
 * bound to a scope and a subset of the owner's capabilities). The token itself is never stored, only its hash.
 */
#[ORM\Entity]
#[ORM\Table(name: 'api_tokens')]
class ApiToken
{
    public const SESSION = 'session';
    public const PERSONAL = 'personal';

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(length: 12)]
    private string $kind = self::SESSION;

    #[ORM\Column(length: 100)]
    private string $name = '';

    /** First characters of the token (never enough to use it) */
    #[ORM\Column(length: 16)]
    private string $prefix = '';

    /** @var list<string>|null personal tokens: the capabilities the token may use (a subset of the owner's) */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $capabilities = null;

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $subscriptionId = null;

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $projectId = null;

    #[ORM\Column(length: 45, nullable: true)]
    private ?string $ip = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $userAgent = null;

    /** password | passkey | invitation */
    #[ORM\Column(length: 12)]
    private string $method = 'password';

    /** a second factor was checked when the session was created */
    #[ORM\Column]
    private bool $mfa = false;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastSeenAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $user,
        /** sha256 of the bearer token; the token itself is never stored */
        #[ORM\Column(length: 64, unique: true)]
        private string $tokenHash,
        #[ORM\Column]
        private \DateTimeImmutable $expiresAt,
        /** Fingerprint of the password hash at issue time: a password change invalidates the token */
        #[ORM\Column(length: 64)]
        private string $passwordStamp,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
        $this->lastSeenAt = $this->createdAt;
    }

    /** @param list<string>|null $capabilities */
    public function describe(string $kind, string $name, string $prefix, ?string $ip, ?string $userAgent, string $method, bool $mfa, ?array $capabilities = null, ?string $subscriptionId = null, ?string $projectId = null): void
    {
        $this->kind = $kind;
        $this->name = $name;
        $this->prefix = $prefix;
        $this->ip = $ip;
        $this->userAgent = $userAgent === null ? null : mb_substr($userAgent, 0, 255);
        $this->method = $method;
        $this->mfa = $mfa;
        $this->capabilities = $capabilities;
        $this->subscriptionId = $subscriptionId;
        $this->projectId = $projectId;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function isPersonal(): bool
    {
        return $this->kind === self::PERSONAL;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getPrefix(): string
    {
        return $this->prefix;
    }

    /** @return list<string>|null */
    public function getCapabilities(): ?array
    {
        return $this->capabilities;
    }

    public function getSubscriptionId(): ?string
    {
        return $this->subscriptionId;
    }

    public function getProjectId(): ?string
    {
        return $this->projectId;
    }

    public function getIp(): ?string
    {
        return $this->ip;
    }

    public function getUserAgent(): ?string
    {
        return $this->userAgent;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function hasMfa(): bool
    {
        return $this->mfa;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getLastSeenAt(): ?\DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function touch(): void
    {
        $this->lastSeenAt = new \DateTimeImmutable();
    }

    public function revoke(): void
    {
        $this->revokedAt = new \DateTimeImmutable();
    }

    public function isRevoked(): bool
    {
        return $this->revokedAt !== null;
    }

    public function matchesPassword(string $passwordStamp): bool
    {
        return hash_equals($this->passwordStamp, $passwordStamp);
    }

    public function isExpired(): bool
    {
        return $this->expiresAt <= new \DateTimeImmutable();
    }

    public function status(): string
    {
        return $this->isRevoked() ? 'revoked' : ($this->isExpired() ? 'expired' : 'active');
    }
}
