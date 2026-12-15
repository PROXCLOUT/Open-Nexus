<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\InProject;
use Doctrine\ORM\Mapping as ORM;

/**
 * An operator's own Compose stack from a private GitHub repository (ADR-0030, operator only). One stack = one `workload.deploy` with `stack`
 * at nexusd: nexusd addresses it by `st-<ulid>` (the stack id) and `s-<ulid>` (the service argument), both derived from this id, never by name (N14).
 */
#[ORM\Entity]
#[ORM\Table(name: 'stacks')]
#[ORM\UniqueConstraint(columns: ['environment_id', 'name'])]
class Stack implements InProject
{
    /** draft (nothing deployed), deploying, online, stopped, error, deleting */
    #[ORM\Column(length: 20)]
    private string $status = 'draft';

    /** @var array<string, mixed> `services` {name: {cpu, memoryMB}}, `volumes` {name: {sizeGB}}, `route` {service, port}|null, `egress` [host:port], `buildHosts` [host] */
    #[ORM\Column(type: 'json')]
    private array $config;

    /** Public half of the deploy key (the private half never leaves the server) */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $keyPublic = null;

    #[ORM\Column(length: 80, nullable: true)]
    private ?string $keyFingerprint = null;

    /** @var array<string, mixed>|null the last "Ref prüfen": commit, composeSha256, compose (model), images, builds, warnings, violations, ref, at */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $inspected = null;

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $currentRevisionId = null;

    /** Variables changed since the last deployment or restart: the next restart (no build) applies them */
    #[ORM\Column]
    private bool $envDirty = false;

    /** Counts changes of the variable store; a revision remembers the value it ran with */
    #[ORM\Column]
    private int $variablesVersion = 0;

    /** @var array<string, mixed>|null error state of the last failed deployment (code, params, images) */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $diagnosis = null;

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Environment $environment,
        #[ORM\Column(length: 41)]
        private string $name,
        /** Canonical `ssh://git@github.com/<owner>/<repo>.git` */
        #[ORM\Column(length: 255)]
        private string $repo,
        /** The ref rule the server approves: `refs/heads/<branch>`, `refs/tags/<pattern>` or a 40-hex commit */
        #[ORM\Column(length: 255)]
        private string $ref,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
        $this->config = self::emptyConfig();
    }

    /** @return array<string, mixed> */
    public static function emptyConfig(): array
    {
        return ['services' => [], 'volumes' => [], 'route' => null, 'egress' => [], 'buildHosts' => []];
    }

    public function getId(): string
    {
        return $this->id;
    }

    /** The stack id at nexusd (`stack.*` operations, `stack.id`): `st-<ulid>`, lower case */
    public function stackId(): string
    {
        return 'st-'.strtolower($this->id);
    }

    /** The `service` argument of `workload.*` and `route.set`: `s-<ulid>`, lower case */
    public function getWorkload(): string
    {
        return 's-'.strtolower($this->id);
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

    public function getName(): string
    {
        return $this->name;
    }

    public function getRepo(): string
    {
        return $this->repo;
    }

    public function getRef(): string
    {
        return $this->ref;
    }

    public function change(string $name, string $repo, string $ref): void
    {
        $this->name = $name;
        $this->repo = $repo;
        $this->ref = $ref;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
    }

    /** @return array<string, mixed> */
    public function getConfig(): array
    {
        return $this->config + self::emptyConfig();
    }

    /** @param array<string, mixed> $config */
    public function setConfig(array $config): void
    {
        $this->config = $config;
    }

    public function getKeyPublic(): ?string
    {
        return $this->keyPublic;
    }

    public function getKeyFingerprint(): ?string
    {
        return $this->keyFingerprint;
    }

    public function setKey(?string $public, ?string $fingerprint): void
    {
        $this->keyPublic = $public;
        $this->keyFingerprint = $fingerprint;
    }

    /** @return array<string, mixed>|null */
    public function getInspected(): ?array
    {
        return $this->inspected;
    }

    /** @param array<string, mixed>|null $inspected */
    public function setInspected(?array $inspected): void
    {
        $this->inspected = $inspected;
    }

    public function getCurrentRevisionId(): ?string
    {
        return $this->currentRevisionId;
    }

    public function setCurrentRevisionId(?string $id): void
    {
        $this->currentRevisionId = $id;
    }

    public function isEnvDirty(): bool
    {
        return $this->envDirty;
    }

    public function setEnvDirty(bool $dirty): void
    {
        $this->envDirty = $dirty;
    }

    public function getVariablesVersion(): int
    {
        return $this->variablesVersion;
    }

    public function bumpVariables(): void
    {
        ++$this->variablesVersion;
        $this->envDirty = true;
    }

    /** @return array<string, mixed>|null */
    public function getDiagnosis(): ?array
    {
        return $this->diagnosis;
    }

    /** @param array<string, mixed>|null $diagnosis */
    public function setDiagnosis(?array $diagnosis): void
    {
        $this->diagnosis = $diagnosis;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
