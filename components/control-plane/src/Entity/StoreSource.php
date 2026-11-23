<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A source of packages and software (npm registry/mirror, Debian snapshot, OCI registry, sysext feed). Operators only; credentials are write-only. */
#[ORM\Entity]
#[ORM\Table(name: 'store_sources')]
class StoreSource
{
    public const KINDS = ['npm-registry', 'apt-snapshot', 'oci-registry', 'sysext-feed'];
    public const TRUST = ['official', 'verified', 'community'];

    /** unchecked, ok, error */
    #[ORM\Column(length: 20)]
    private string $status = 'unchecked';

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $diagnosis = null;

    /** @var array{cachedItems: int, cachedBytes: int, lastSyncAt: string|null, vulnerabilityDbDate: string|null} */
    #[ORM\Column(type: 'json')]
    private array $mirror = ['cachedItems' => 0, 'cachedBytes' => 0, 'lastSyncAt' => null, 'vulnerabilityDbDate' => null];

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @param list<string> $allowlist */
    public function __construct(
        #[ORM\Column(length: 80)]
        private string $name,
        #[ORM\Column(length: 20)]
        private string $type,
        #[ORM\Column(length: 2048)]
        private string $url,
        #[ORM\Column(length: 20)]
        private string $trust,
        #[ORM\Column]
        private bool $enabled = true,
        /** encrypted, never returned */
        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $credential = null,
        #[ORM\Column(length: 200, nullable: true)]
        private ?string $signingKeyFingerprint = null,
        #[ORM\Column(length: 100, nullable: true)]
        private ?string $suite = null,
        #[ORM\Column(length: 20, nullable: true)]
        private ?string $snapshotDate = null,
        #[ORM\Column(type: 'json')]
        private array $allowlist = [],
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getTrust(): string
    {
        return $this->trust;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /** @param list<string>|null $allowlist */
    public function change(?string $name, ?string $url, ?string $trust, ?bool $enabled, ?string $fingerprint, ?string $suite, ?string $snapshotDate, ?array $allowlist): void
    {
        $this->name = $name ?? $this->name;
        $this->url = $url ?? $this->url;
        $this->trust = $trust ?? $this->trust;
        $this->enabled = $enabled ?? $this->enabled;
        $this->signingKeyFingerprint = $fingerprint ?? $this->signingKeyFingerprint;
        $this->suite = $suite ?? $this->suite;
        $this->snapshotDate = $snapshotDate ?? $this->snapshotDate;
        $this->allowlist = $allowlist ?? $this->allowlist;
    }

    public function setCredential(?string $encrypted): void
    {
        $this->credential = $encrypted;
    }

    /** @param array<string, mixed>|null $diagnosis */
    public function recordSync(bool $ok, ?array $diagnosis = null): void
    {
        $this->status = $ok ? 'ok' : 'error';
        $this->diagnosis = $ok ? null : $diagnosis;
        $this->mirror['lastSyncAt'] = Wire::iso(new \DateTimeImmutable());
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'name' => $this->name, 'type' => $this->type, 'url' => $this->url, 'trust' => $this->trust, 'enabled' => $this->enabled,
            'credentialSet' => $this->credential !== null, 'signingKeyFingerprint' => $this->signingKeyFingerprint, 'suite' => $this->suite, 'snapshotDate' => $this->snapshotDate,
            'allowlistCount' => count($this->allowlist), 'status' => $this->status, 'diagnosis' => $this->diagnosis, 'mirror' => $this->mirror, 'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
