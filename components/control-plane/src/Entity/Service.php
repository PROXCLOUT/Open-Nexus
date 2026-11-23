<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\Scoped;
use Doctrine\ORM\Mapping as ORM;

/** A website, app, database or catalog service inside a subscription's cell. `name` is the `service` argument of nexusd. */
#[ORM\Entity]
#[ORM\Table(name: 'services')]
#[ORM\UniqueConstraint(columns: ['subscription_id', 'name'])]
class Service implements Scoped
{
    public const KINDS = ['website', 'app', 'database', 'catalog'];
    /** Port Caddy reaches a website runtime at (the runtime image decides, see nexusd-ops.md) */
    public const WEBSITE_PORT = 8080;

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

    /** Was running when the subscription was suspended: started again on resume */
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

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @param array<string, mixed> $spec the object of the kind (website|app|database|catalog) as in the API */
    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Subscription $subscription,
        #[ORM\Column(length: 41)]
        private string $name,
        #[ORM\Column(length: 20)]
        private string $kind,
        #[ORM\Column(type: 'json')]
        private array $spec,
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
        return $this->subscription->customerId();
    }

    public function subscriptionId(): ?string
    {
        return $this->subscription->getId();
    }

    public function getSubscription(): Subscription
    {
        return $this->subscription;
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
    public function toArray(array $permissions, ?string $url): array
    {
        $spec = $this->spec;
        if ($this->kind === 'catalog') {
            unset($spec['port']); // internal: where the edge reaches the catalog service
        }

        return [
            'id' => $this->id,
            'subscriptionId' => $this->subscription->getId(),
            'name' => $this->name,
            'kind' => $this->kind,
            'status' => $this->status,
            'url' => $url,
            'health' => $this->healthArray(),
            'currentDeploymentId' => $this->currentDeploymentId,
            'pendingRedeploy' => $this->pendingRedeploy,
            $this->kind => $spec,
            'permissions' => $permissions,
            'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
