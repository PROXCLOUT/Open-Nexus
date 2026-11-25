<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\InProject;
use Doctrine\ORM\Mapping as ORM;

/**
 * A WordPress installation found in a service of an environment (WordPress toolkit, ADR-0016). What the last scan read from the site
 * (nexusd `wp.inventory`, WP-CLI inside the cell) is kept in `data`; the vulnerability findings and the update policy are looked up on demand.
 */
#[ORM\Entity]
#[ORM\Table(name: 'wordpress_installs')]
#[ORM\UniqueConstraint(columns: ['service_id', 'path'])]
#[ORM\Index(columns: ['environment_id'])]
class WordpressInstall implements InProject
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @var array<string, mixed> plugins, themes, hardening, checksums and the core update type of the last scan */
    #[ORM\Column(type: 'json')]
    private array $data = [];

    #[ORM\Column(length: 40)]
    private string $version = '';

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $updateVersion = null;

    #[ORM\Column(length: 500)]
    private string $siteUrl = '';

    #[ORM\Column]
    private bool $multisite = false;

    #[ORM\Column(length: 20)]
    private string $locale = 'en_US';

    #[ORM\Column]
    private bool $maintenance = false;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $maintenanceEndsAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $scannedAt = null;

    /** The hardening of the store template (`hardening: recommended`) is applied with the first scan that finds the site */
    #[ORM\Column]
    private bool $pendingHardening = false;

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $stagingEnvironmentId = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Environment $environment,
        #[ORM\Column(length: 26)]
        private string $serviceId,
        #[ORM\Column(length: 255)]
        private string $path,
        #[ORM\Column]
        private bool $fromStoreTemplate = false,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getEnvironment(): Environment
    {
        return $this->environment;
    }

    public function getServiceId(): string
    {
        return $this->serviceId;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function isFromStoreTemplate(): bool
    {
        return $this->fromStoreTemplate;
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

    public function getVersion(): string
    {
        return $this->version;
    }

    public function getUpdateVersion(): ?string
    {
        return $this->updateVersion;
    }

    public function getSiteUrl(): string
    {
        return $this->siteUrl;
    }

    public function isMultisite(): bool
    {
        return $this->multisite;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function isMaintenance(): bool
    {
        return $this->maintenance;
    }

    public function getMaintenanceEndsAt(): ?\DateTimeImmutable
    {
        return $this->maintenanceEndsAt;
    }

    public function getScannedAt(): ?\DateTimeImmutable
    {
        return $this->scannedAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function hasPendingHardening(): bool
    {
        return $this->pendingHardening;
    }

    public function setPendingHardening(bool $pending): void
    {
        $this->pendingHardening = $pending;
    }

    public function getStagingEnvironmentId(): ?string
    {
        return $this->stagingEnvironmentId;
    }

    public function setStagingEnvironmentId(?string $id): void
    {
        $this->stagingEnvironmentId = $id;
    }

    /** @return array<string, mixed> */
    public function getData(): array
    {
        return $this->data;
    }

    /** @param array<string, mixed> $data */
    public function setData(array $data): void
    {
        $this->data = $data;
    }

    /**
     * Takes over what a scan read (`WpInstall` of nexusd-ops.md).
     *
     * @param array<string, mixed> $wp
     */
    public function applyScan(array $wp, \DateTimeImmutable $at): void
    {
        $this->version = (string) $wp['version'];
        $this->updateVersion = $wp['core']['updateVersion'] ?? null;
        $this->siteUrl = mb_substr((string) $wp['siteUrl'], 0, 500);
        $this->multisite = (bool) ($wp['multisite'] ?? false);
        $this->locale = substr((string) ($wp['locale'] ?? 'en_US'), 0, 20);
        $this->maintenance = (bool) ($wp['maintenance'] ?? false);
        $this->maintenance || $this->maintenanceEndsAt = null;
        $this->data = [
            'plugins' => $wp['plugins'] ?? [], 'themes' => $wp['themes'] ?? [], 'hardening' => $wp['hardening'] ?? [],
            'checksums' => $wp['checksums'] ?? 'unknown', 'updateType' => $wp['core']['updateType'] ?? '',
        ];
        $this->scannedAt = $at;
    }

    public function setMaintenance(bool $enabled, ?\DateTimeImmutable $endsAt): void
    {
        $this->maintenance = $enabled;
        $this->maintenanceEndsAt = $enabled ? $endsAt : null;
    }
}
