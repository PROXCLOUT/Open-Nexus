<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\InProject;
use Doctrine\ORM\Mapping as ORM;

/** An npm or apt package installed into the cell of an environment, for one service. */
#[ORM\Entity]
#[ORM\Table(name: 'project_packages')]
#[ORM\Index(columns: ['project_id'])]
class ProjectPackage implements InProject
{
    /** installing, active, disabled, failed, removing */
    #[ORM\Column(length: 20)]
    private string $status = 'installing';

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $diagnosis = null;

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $installedAt;

    /** @param list<array<string, mixed>> $findings */
    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Project $project,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Environment $environment,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Service $service,
        #[ORM\Column(length: 10)]
        private string $source,
        #[ORM\Column(length: 214)]
        private string $name,
        #[ORM\Column(length: 100)]
        private string $version,
        #[ORM\Column(length: 300, nullable: true)]
        private ?string $integrity,
        #[ORM\Column(length: 100, nullable: true)]
        private ?string $sha256,
        #[ORM\Column(length: 20, nullable: true)]
        private ?string $snapshot,
        #[ORM\Column]
        private bool $allowScripts,
        #[ORM\Column(length: 300, nullable: true)]
        private ?string $allowScriptsReason,
        #[ORM\Column(length: 20)]
        private string $trust,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $sourceId,
        #[ORM\Column(type: 'json')]
        private array $findings = [],
        #[ORM\Column]
        private bool $dev = false,
    ) {
        $this->id = Wire::id();
        $this->installedAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function customerId(): string
    {
        return $this->project->customerId();
    }

    public function subscriptionId(): ?string
    {
        return $this->project->subscriptionId();
    }

    public function projectId(): string
    {
        return $this->project->getId();
    }

    public function getProject(): Project
    {
        return $this->project;
    }

    public function getEnvironment(): Environment
    {
        return $this->environment;
    }

    public function getService(): Service
    {
        return $this->service;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getVersion(): string
    {
        return $this->version;
    }

    public function getIntegrity(): ?string
    {
        return $this->integrity;
    }

    public function getSha256(): ?string
    {
        return $this->sha256;
    }

    public function getSnapshot(): ?string
    {
        return $this->snapshot;
    }

    public function allowsScripts(): bool
    {
        return $this->allowScripts;
    }

    public function isDev(): bool
    {
        return $this->dev;
    }

    public function getSourceId(): ?string
    {
        return $this->sourceId;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
    }

    /** @param array<string, mixed>|null $diagnosis */
    public function setDiagnosis(?array $diagnosis): void
    {
        $this->diagnosis = $diagnosis;
    }

    public function changeScripts(bool $allow, ?string $reason): void
    {
        $this->allowScripts = $allow;
        $this->allowScriptsReason = $allow ? $reason : null;
    }

    public function installed(string $version, ?string $integrity): void
    {
        $this->status = 'active';
        $this->version = $version;
        $this->integrity = $integrity ?? $this->integrity;
        $this->installedAt = new \DateTimeImmutable();
    }

    /** @param list<string> $permissions @return array<string, mixed> */
    public function toArray(array $permissions): array
    {
        return [
            'id' => $this->id, 'projectId' => $this->project->getId(), 'environmentId' => $this->environment->getId(), 'serviceId' => $this->service->getId(),
            'source' => $this->source, 'name' => $this->name, 'version' => $this->version, 'integrity' => $this->integrity, 'sha256' => $this->sha256, 'snapshot' => $this->snapshot,
            'status' => $this->status, 'diagnosis' => $this->diagnosis, 'allowScripts' => $this->allowScripts, 'allowScriptsReason' => $this->allowScriptsReason,
            'trust' => $this->trust, 'sourceId' => $this->sourceId, 'findings' => $this->findings, 'updateAvailable' => null,
            'installedAt' => Wire::iso($this->installedAt), 'permissions' => $permissions,
        ];
    }
}
