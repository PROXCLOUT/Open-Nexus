<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A place checks run from: the control plane itself (`builtin`), a `nexus-check` agent with a one-time token (stored as a hash only), or a third party. */
#[ORM\Entity]
#[ORM\Table(name: 'monitor_locations')]
class MonitorLocation
{
    public const BUILTIN_ID = 'builtin';
    public const TOKEN_PREFIX = 'nxca_';

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastSeenAt = null;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $agentVersion = null;

    /** ok, silent, unreachable, unknown */
    #[ORM\Column(length: 16)]
    private string $status = 'unknown';

    /** When `monitor.location_silent` was last raised (once per silence) */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $silentNotifiedAt = null;

    public function __construct(
        #[ORM\Column(length: 60)]
        private string $name,
        #[ORM\Column(length: 16)]
        private string $kind,
        #[ORM\Column(length: 40, nullable: true)]
        private ?string $region = null,
        #[ORM\Column]
        private bool $enabled = true,
        /** sha256 of the token: the token itself is shown once and never kept */
        #[ORM\Column(length: 64, nullable: true, unique: true)]
        private ?string $tokenHash = null,
        #[ORM\Column(length: 16, nullable: true)]
        private ?string $tokenPrefix = null,
        ?string $id = null,
    ) {
        $this->id = $id ?? Wire::id();
        $this->createdAt = new \DateTimeImmutable();
        $this->status = $kind === 'builtin' ? 'ok' : 'unknown';
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function isExternal(): bool
    {
        return $this->kind !== 'builtin';
    }

    public function isBuiltin(): bool
    {
        return $this->kind === 'builtin';
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getLastSeenAt(): ?\DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getSilentNotifiedAt(): ?\DateTimeImmutable
    {
        return $this->silentNotifiedAt;
    }

    public function update(?string $name, ?string $region, bool $regionGiven, ?bool $enabled): void
    {
        $this->name = $name ?? $this->name;
        $regionGiven && $this->region = $region;
        $this->enabled = $enabled ?? $this->enabled;
    }

    public function replaceToken(string $hash, string $prefix): void
    {
        $this->tokenHash = $hash;
        $this->tokenPrefix = $prefix;
        $this->status = 'unknown';
        $this->silentNotifiedAt = null;
    }

    public function seen(\DateTimeImmutable $at, ?string $version): void
    {
        $this->lastSeenAt = $at;
        $this->status = 'ok';
        $this->silentNotifiedAt = null;
        $version === null || $this->agentVersion = $version;
    }

    public function markSilent(string $status, \DateTimeImmutable $notifiedAt): void
    {
        $this->status = $status;
        $this->silentNotifiedAt = $notifiedAt;
    }

    /** @return array<string, mixed> `MonitorLocation` */
    public function toArray(int $monitorCount): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'kind' => $this->kind,
            'region' => $this->region,
            'enabled' => $this->enabled,
            'status' => $this->status,
            'lastSeenAt' => Wire::iso($this->lastSeenAt),
            'agentVersion' => $this->agentVersion,
            'tokenPrefix' => $this->tokenPrefix,
            'monitorCount' => $monitorCount,
            'external' => $this->isExternal(),
        ];
    }
}
