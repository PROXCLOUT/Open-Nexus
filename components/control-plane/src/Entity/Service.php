<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\InProject;
use Doctrine\ORM\Mapping as ORM;

/** A website, app, database or catalog service of an environment (= one cell). nexusd addresses it by `workload` (`s-<ulid>`), never by `name` (N14). */
#[ORM\Entity]
#[ORM\Table(name: 'services')]
#[ORM\UniqueConstraint(columns: ['environment_id', 'name'])]
class Service implements InProject
{
    public const KINDS = ['website', 'app', 'database', 'catalog'];
    /** Port Caddy reaches a website runtime at (the runtime image decides, see nexusd-ops.md) */
    public const WEBSITE_PORT = 80; // the website runtime in the cell serves /srv/project/www on :80 (nexusd workload.go); 8080 never answered on a real host

    /** provisioning, online, deploying, stopped, error, deleting */
    #[ORM\Column(length: 20)]
    private string $status = 'provisioning';

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $currentDeploymentId = null;

    /** Source, build or port changed: applies with the next deployment */
    #[ORM\Column]
    private bool $pendingRedeploy = false;

    /** Environment changed since the last deployment/restart */
    #[ORM\Column]
    private bool $envDirty = false;

    /** Was running when its environment was suspended: started again on resume */
    #[ORM\Column]
    private bool $runningBeforeSuspend = false;

    /** @var array<string, mixed> last probe: status, checkedAt, state, restarts, checks */
    #[ORM\Column(type: 'json')]
    private array $health = [];

    #[ORM\Column]
    private int $healthFailures = 0;

    /** Encrypted database password (App\Security\Secrets), only for kind `database` */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $secret = null;

    /** Error state of the last failed deployment or start (contracts/error-states.md), null while healthy */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $diagnosis = null;

    /** Name inside the cell: `s-<ulid>`. A clone keeps it (its cell is a copy), the id differs. */
    #[ORM\Column(length: 28)]
    private string $workload;

    /** The template service ("app") of the stack this website/database was created with; null for everything else (ADR-0018, stack addendum) */
    #[ORM\Column(length: 26, nullable: true)]
    private ?string $stackParentId = null;

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @param array<string, mixed> $spec the object of the kind (website|app|database|catalog) as in the API */
    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Environment $environment,
        #[ORM\Column(length: 41)]
        private string $name,
        #[ORM\Column(length: 20)]
        private string $kind,
        #[ORM\Column(type: 'json')]
        private array $spec,
    ) {
        $this->id = Wire::id();
        $this->workload = 's-'.strtolower($this->id);
        $this->createdAt = new \DateTimeImmutable();
    }

    /** Name in the cell, kept when the environment is cloned (the clone's cell holds the same names) */
    public function getWorkload(): string
    {
        return $this->workload;
    }

    public function adoptWorkload(string $workload): void
    {
        $this->workload = $workload;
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

    public function getProject(): Project
    {
        return $this->environment->getProject();
    }

    public function getSubscription(): Subscription
    {
        return $this->environment->getSubscription();
    }

    public function rename(string $name): void
    {
        $this->name = $name;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function isDatabase(): bool
    {
        return $this->kind === 'database';
    }

    /**
     * A catalog service of a local store template: its install script ran in the cell, there is no workload at nexusd (`workload.*` answers
     * 404). Not so for a template of source `binary` (spec.binary): that one IS a workload (runtime binary) and is managed like an app.
     */
    public function isScriptTemplate(): bool
    {
        return $this->kind === 'catalog' && str_starts_with((string) ($this->spec['catalogId'] ?? ''), 'local.') && !isset($this->spec['binary']) && !isset($this->spec['image']);
    }

    /**
     * A container service of a store template of source `image` (ADR-0028): its own Incus OCI instance at nexusd (a workload, controlled like an app),
     * with its volumes, typed ports and a terminal into the instance.
     */
    public function isImageService(): bool
    {
        return $this->kind === 'catalog' && is_array($this->spec['image'] ?? null);
    }

    public function getStackParentId(): ?string
    {
        return $this->stackParentId;
    }

    public function setStackParentId(?string $id): void
    {
        $this->stackParentId = $id;
    }

    /** @return array<string, mixed> */
    public function getSpec(): array
    {
        return $this->spec;
    }

    /** @param array<string, mixed> $spec */
    public function setSpec(array $spec): void
    {
        $this->spec = $spec;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
    }

    public function getCurrentDeploymentId(): ?string
    {
        return $this->currentDeploymentId;
    }

    public function setCurrentDeploymentId(?string $id): void
    {
        $this->currentDeploymentId = $id;
        $this->pendingRedeploy = false;
        $this->envDirty = false;
    }

    public function isPendingRedeploy(): bool
    {
        return $this->pendingRedeploy;
    }

    public function markPendingRedeploy(): void
    {
        $this->pendingRedeploy = true;
    }

    public function isEnvDirty(): bool
    {
        return $this->envDirty;
    }

    public function setEnvDirty(bool $dirty): void
    {
        $this->envDirty = $dirty;
    }

    public function wasRunningBeforeSuspend(): bool
    {
        return $this->runningBeforeSuspend;
    }

    public function setRunningBeforeSuspend(bool $running): void
    {
        $this->runningBeforeSuspend = $running;
    }

    public function getSecret(): ?string
    {
        return $this->secret;
    }

    public function setSecret(?string $encrypted): void
    {
        $this->secret = $encrypted;
    }

    /** Port the edge routes to, null for databases */
    public function routePort(): ?int
    {
        return match ($this->kind) {
            'website' => self::WEBSITE_PORT,
            'app', 'catalog' => $this->spec['port'] ?? null,
            default => null,
        };
    }

    /** @param array<string, mixed> $probe status, state, restarts, checks; null = nexusd did not answer */
    public function recordHealth(?array $probe): void
    {
        $this->healthFailures = ($probe['status'] ?? 'unknown') === 'unhealthy' ? $this->healthFailures + 1 : 0;
        $this->health = ($probe ?? ['status' => 'unknown']) + ['checkedAt' => Wire::iso(new \DateTimeImmutable())];
    }

    public function getHealthFailures(): int
    {
        return $this->healthFailures;
    }

    /** @return array<string, mixed> */
    public function healthArray(): array
    {
        return $this->health + ['status' => 'unknown', 'checkedAt' => null, 'state' => null, 'restarts' => null, 'checks' => []];
    }

    /** @param list<string> $permissions */
    /** @param array{role: string, appServiceId: string, members: list<array<string, string>>}|null $stack */
    public function toArray(array $permissions, ?string $url, string $urlKind = 'platform', ?string $internalUrl = null, ?array $stack = null): array
    {
        $spec = $this->spec;
        if (is_string($spec['source']['url'] ?? null)) { // a stored URL with credentials (before ADR-0031) never leaves in clear text
            $spec['source']['url'] = \App\Service\GitUrl::scrub($spec['source']['url']);
        }
        if ($this->kind === 'catalog') {
            unset($spec['port']); // internal: where the edge reaches the catalog service
        }

        $runtime = \App\Hosting\Runtime\RuntimeCatalog::info($this->kind, $spec);
        unset($spec['image']['env']); // how the template maps inputs to variables is of no use to the client
        unset($spec['phpState'], $spec['web'], $spec['maintenance'], $spec['updateFailure']); // server-side state (web settings and maintenance have their own endpoints, hashes never leave) (installed patch level), not part of what a client edits

        return [
            'id' => $this->id,
            'subscriptionId' => $this->environment->subscriptionId(),
            'projectId' => $this->environment->projectId(),
            'environmentId' => $this->environment->getId(),
            'name' => $this->name,
            'kind' => $this->kind,
            'status' => $this->status,
            'diagnosis' => $this->status === 'error' ? $this->diagnosis : null,
            'url' => $url,
            'urlKind' => $urlKind,
            'internalUrl' => $internalUrl,
            'health' => $this->healthArray(),
            'runtime' => $runtime,
            'currentDeploymentId' => $this->currentDeploymentId,
            'pendingRedeploy' => $this->pendingRedeploy,
            $this->kind => $spec,
        ] + ($stack === null ? [] : ['stack' => $stack]) + [
            'permissions' => $permissions,
            'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
