<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A registered WebAuthn credential (attestation `none`): public key as SPKI PEM, ES256 (-7) or EdDSA (-8). */
#[ORM\Entity]
#[ORM\Table(name: 'passkeys')]
class Passkey
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    /** @param list<string> $transports */
    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $user,
        /** Base64url credential id */
        #[ORM\Column(length: 1024, unique: true)]
        private string $credentialId,
        #[ORM\Column(type: 'text')]
        private string $publicKeyPem,
        #[ORM\Column]
        private int $alg,
        #[ORM\Column]
        private int $signCount,
        #[ORM\Column(length: 60)]
        private string $name,
        #[ORM\Column(type: 'json')]
        private array $transports = [],
        #[ORM\Column(nullable: true)]
        private ?bool $backedUp = null,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getCredentialId(): string
    {
        return $this->credentialId;
    }

    public function getPublicKeyPem(): string
    {
        return $this->publicKeyPem;
    }

    public function getAlg(): int
    {
        return $this->alg;
    }

    public function getSignCount(): int
    {
        return $this->signCount;
    }

    /** @return list<string> */
    public function getTransports(): array
    {
        return $this->transports;
    }

    public function used(int $signCount): void
    {
        $this->signCount = $signCount;
        $this->lastUsedAt = new \DateTimeImmutable();
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'createdAt' => Wire::iso($this->createdAt),
            'lastUsedAt' => Wire::iso($this->lastUsedAt),
            'transports' => $this->transports,
            'backedUp' => $this->backedUp,
        ];
    }
}
