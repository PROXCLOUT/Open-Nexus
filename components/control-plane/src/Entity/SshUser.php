<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\InProject;
use Doctrine\ORM\Mapping as ORM;

/** An SSH/SFTP login of an environment (`<username>@<environment slug>` at the gateway). Only public keys are kept. */
#[ORM\Entity]
#[ORM\Table(name: 'ssh_users')]
#[ORM\UniqueConstraint(columns: ['environment_id', 'username'])]
class SshUser implements InProject
{
    /** active, disabled, provisioning, error */
    #[ORM\Column(length: 20)]
    private string $status = 'provisioning';

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastLoginAt = null;

    /** Login with a password (SFTP for FTP programs) */
    #[ORM\Column(options: ['default' => false])]
    private bool $passwordAuth = false;

    /** sha512-crypt of the password, what nexusd gets (`passwordHash`); never the cleartext, never in a response */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $passwordHash = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $passwordSetAt = null;

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @param list<array{publicKey: string, comment: string|null, fingerprint: string, type: string, addedAt: string}> $publicKeys */
    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Environment $environment,
        #[ORM\Column(length: 32)]
        private string $username,
        #[ORM\Column(type: 'json')]
        private array $publicKeys,
        #[ORM\Column]
        private bool $shell,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $serviceId = null,
        #[ORM\Column]
        private bool $enabled = true,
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

    public function getUsername(): string
    {
        return $this->username;
    }

    /** @return list<array<string, mixed>> */
    public function getPublicKeys(): array
    {
        return $this->publicKeys;
    }

    public function hasShell(): bool
    {
        return $this->shell;
    }

    public function getServiceId(): ?string
    {
        return $this->serviceId;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /** @param list<array<string, mixed>>|null $keys */
    public function change(?array $keys, ?bool $shell, ?bool $enabled): void
    {
        $this->publicKeys = $keys ?? $this->publicKeys;
        $this->shell = $shell ?? $this->shell;
        $this->enabled = $enabled ?? $this->enabled;
    }

    public function hasPasswordAuth(): bool
    {
        return $this->passwordAuth && $this->passwordHash !== null;
    }

    public function getPasswordHash(): ?string
    {
        return $this->hasPasswordAuth() ? $this->passwordHash : null;
    }

    public function setPassword(string $hash): void
    {
        $this->passwordAuth = true;
        $this->passwordHash = $hash;
        $this->passwordSetAt = new \DateTimeImmutable();
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'environmentId' => $this->environment->getId(),
            'username' => $this->username,
            'publicKeys' => $this->publicKeys,
            'passwordAuth' => $this->hasPasswordAuth(),
            'passwordSetAt' => Wire::iso($this->passwordSetAt),
            'shell' => $this->shell,
            'serviceId' => $this->serviceId,
            'enabled' => $this->enabled,
            'status' => $this->enabled ? $this->status : 'disabled',
            'lastLoginAt' => Wire::iso($this->lastLoginAt),
            'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
