<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'domains')]
class Domain implements ProjectOwned
{
    public const CHALLENGE_PREFIX = '_opennexus-challenge.';

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    /** pending, active, failed */
    #[ORM\Column(length: 20)]
    private string $certificate = 'pending';

    /** pending, verified, failed: only verified domains are routed */
    #[ORM\Column(length: 20, options: ['default' => 'verified'])]
    private string $verificationStatus = 'pending';

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $verificationToken;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $verificationCheckedAt = null;

    /** Start of the 7-day verification window */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $verificationStartedAt;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'domains')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Project $project,
        #[ORM\ManyToOne(inversedBy: 'domains')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Site $site,
        #[ORM\Column(length: 253, unique: true)]
        private string $hostname,
    ) {
        $this->id = Wire::id();
        $this->verificationToken = bin2hex(random_bytes(16));
        $this->verificationStartedAt = new \DateTimeImmutable();
    }

    /** Platform addresses (below the base domain) need no proof */
    public function markVerified(): void
    {
        $this->verificationStatus = 'verified';
        $this->verificationToken = null;
        $this->verificationStartedAt = null;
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

    public function recordCheck(?\DateTimeImmutable $at = null): void
    {
        $this->verificationCheckedAt = $at ?? new \DateTimeImmutable();
    }

    public function failVerification(): void
    {
        $this->verificationStatus = 'failed';
    }

    /** Failed domains get a fresh window when the customer asks again */
    public function restartVerification(): void
    {
        $this->verificationStatus = 'pending';
        $this->verificationStartedAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getProject(): Project
    {
        return $this->project;
    }

    public function getSite(): Site
    {
        return $this->site;
    }

    public function getHostname(): string
    {
        return $this->hostname;
    }

    public function setCertificate(string $certificate): void
    {
        $this->certificate = $certificate;
    }

    /** @param array{type: string, value: string} $dnsTarget */
    public function toArray(array $dnsTarget): array
    {
        return [
            'id' => $this->id,
            'hostname' => $this->hostname,
            'siteId' => $this->site->getId(),
            'certificate' => $this->certificate,
            'verification' => [
                'status' => $this->verificationStatus,
                'txtName' => $this->verificationToken === null ? null : self::CHALLENGE_PREFIX.$this->hostname,
                'txtValue' => $this->verificationToken,
                'checkedAt' => Wire::iso($this->verificationCheckedAt),
            ],
            'dnsTarget' => $dnsTarget,
        ];
    }
}
