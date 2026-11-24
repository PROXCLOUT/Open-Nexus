<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\InProject;
use Doctrine\ORM\Mapping as ORM;

/** An extension of the Store installed in a project, pinned to the digest of its manifest (Begleitdokument 5.3, Stufe 4: only the form exists). */
#[ORM\Entity]
#[ORM\Table(name: 'extension_installations')]
#[ORM\Index(columns: ['project_id'])]
class ExtensionInstallation implements InProject
{
    /** After `remove` the data of an extension stays this long */
    public const RETENTION_DAYS = 30;

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    /** installing, active, disabled, removed, failed, revoked */
    #[ORM\Column(length: 20)]
    private string $status = 'installing';

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $dataRetainedUntil = null;

    #[ORM\Column]
    private \DateTimeImmutable $installedAt;

    /** Inputs of a local Store entry (ADR-0018): key => {v: value, s: secret}; secret values are encrypted (Secrets), never returned */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $inputs = null;

    /** Service whose working directory the scripts use (null = project root of the cell) */
    #[ORM\Column(length: 26, nullable: true)]
    private ?string $serviceId = null;

    /** @var array{phase: string, exitCode: int, at: string}|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $lastScript = null;

    /**
     * @param list<string> $grantedPermissions
     * @param list<string> $egress
     */
    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Project $project,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $environmentId,
        #[ORM\Column(length: 100)]
        private string $storeItemId,
        #[ORM\Column(length: 100)]
        private string $name,
        #[ORM\Column(length: 40)]
        private string $version,
        /** Pinned: changes only with a deliberate update */
        #[ORM\Column(length: 100)]
        private string $digest,
        #[ORM\Column(length: 20)]
        private string $class,
        #[ORM\Column(length: 20)]
        private string $trust,
        #[ORM\Column(type: 'json')]
        private array $grantedPermissions,
        #[ORM\Column(type: 'json')]
        private array $egress,
        #[ORM\Column(length: 255)]
        private string $installedBy,
    ) {
        $this->id = Wire::id();
        $this->installedAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function projectId(): string
    {
        return $this->project->getId();
    }

    public function customerId(): string
    {
        return $this->project->customerId();
    }

    public function subscriptionId(): ?string
    {
        return $this->project->subscriptionId();
    }

    public function getProject(): Project
    {
        return $this->project;
    }

    public function getStoreItemId(): string
    {
        return $this->storeItemId;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getVersion(): string
    {
        return $this->version;
    }

    public function getDigest(): string
    {
        return $this->digest;
    }

    public function getEnvironmentId(): ?string
    {
        return $this->environmentId;
    }

    /** @return array<string, array{v: string, s: bool}> */
    public function getInputs(): array
    {
        return $this->inputs ?? [];
    }

    /** @param array<string, array{v: string, s: bool}> $inputs */
    public function setInputs(array $inputs, ?string $serviceId): void
    {
        $this->inputs = $inputs;
        $this->serviceId = $serviceId;
    }

    public function getServiceId(): ?string
    {
        return $this->serviceId;
    }

    public function recordScript(string $phase, int $exitCode): void
    {
        $this->lastScript = ['phase' => $phase, 'exitCode' => $exitCode, 'at' => gmdate('Y-m-d\TH:i:s\Z')];
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
    }

    /** @return list<string> */
    public function getGrantedPermissions(): array
    {
        return $this->grantedPermissions;
    }

    /** @return list<string> */
    public function getEgress(): array
    {
        return $this->egress;
    }

    public function getDataRetainedUntil(): ?\DateTimeImmutable
    {
        return $this->dataRetainedUntil;
    }

    /** Deactivates first; the data stays until `dataRetainedUntil` */
    public function remove(): void
    {
        $this->status = 'removed';
        $this->dataRetainedUntil = new \DateTimeImmutable('+'.self::RETENTION_DAYS.' days');
    }

    public function restore(): void
    {
        $this->status = 'active';
        $this->dataRetainedUntil = null;
    }

    /**
     * @param list<string>        $grantedPermissions
     * @param list<string>        $egress
     */
    public function update(string $version, string $digest, array $grantedPermissions, array $egress): void
    {
        [$this->version, $this->digest, $this->grantedPermissions, $this->egress] = [$version, $digest, $grantedPermissions, $egress];
    }

    /**
     * @param array<string, mixed>|null $updateAvailable ExtensionUpdateAvailable
     * @param list<string>              $permissions
     */
    public function toArray(?array $updateAvailable, array $permissions): array
    {
        return [
            'id' => $this->id,
            'projectId' => $this->project->getId(),
            'environmentId' => $this->environmentId,
            'storeItemId' => $this->storeItemId,
            'name' => $this->name,
            'version' => $this->version,
            'digest' => $this->digest,
            'class' => $this->class,
            'trust' => $this->trust,
            'status' => $this->status,
            'grantedPermissions' => $this->grantedPermissions,
            'egress' => $this->egress,
            'updateAvailable' => $updateAvailable,
            'dataRetainedUntil' => Wire::iso($this->dataRetainedUntil),
            'installedAt' => Wire::iso($this->installedAt),
            'installedBy' => $this->installedBy,
            'permissions' => $permissions,
        ];
    }
}
