<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** One deployment of a stack (ADR-0030 section 6): the commit, the Compose file's hash and the operator's decisions it ran with. The last three succeeded ones can be rolled back to. */
#[ORM\Entity]
#[ORM\Table(name: 'stack_revisions')]
#[ORM\Index(columns: ['stack_id', 'revision_number'])]
class StackRevision
{
    /** queued, running, succeeded, failed, rolled_back (nexusd put the old revision back) */
    #[ORM\Column(length: 20)]
    private string $status = 'queued';

    /** @var array<string, mixed>|null error state: code, params, images (not approved) */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $error = null;

    /** @var list<array{name: string, digest: string|null, healthy: bool}> what nexusd reported per service */
    #[ORM\Column(type: 'json')]
    private array $services = [];

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $jobId = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /**
     * @param array<string, mixed> $config the decisions the revision runs with (limits, volumes, route, egress, buildHosts)
     */
    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Stack $stack,
        #[ORM\Column(name: 'revision_number')]
        private int $number,
        #[ORM\Column(name: 'commit_sha', length: 40)]
        private string $commit,
        #[ORM\Column(length: 64)]
        private string $composeSha256,
        #[ORM\Column(type: 'json')]
        private array $config,
        /** deploy | rollback */
        #[ORM\Column(name: 'trigger_kind', length: 12)]
        private string $trigger,
        #[ORM\Column(length: 255)]
        private string $actor,
        #[ORM\Column]
        private int $variablesVersion,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getStack(): Stack
    {
        return $this->stack;
    }

    public function getNumber(): int
    {
        return $this->number;
    }

    public function getCommit(): string
    {
        return $this->commit;
    }

    public function getComposeSha256(): string
    {
        return $this->composeSha256;
    }

    /** @return array<string, mixed> */
    public function getConfig(): array
    {
        return $this->config;
    }

    public function getTrigger(): string
    {
        return $this->trigger;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isFinished(): bool
    {
        return in_array($this->status, ['succeeded', 'failed', 'rolled_back'], true);
    }

    public function start(string $jobId): void
    {
        $this->status = 'running';
        $this->jobId = $jobId;
    }

    /** @param list<array{name: string, digest: string|null, healthy: bool}> $services */
    public function finish(string $status, array $services = []): void
    {
        $this->status = $status;
        $this->services = $services;
        $this->finishedAt = new \DateTimeImmutable();
    }

    /** @param array<string, mixed>|null $error */
    public function fail(array $error): void
    {
        $this->error = $error;
        $this->status = 'failed';
        $this->finishedAt = new \DateTimeImmutable();
    }

    /** The reason of a revision that is finished already (nexusd rolled it back): the status stays @param array<string, mixed> $error */
    public function annotate(array $error): void
    {
        $this->error = $error;
    }

    /** @return array<string, mixed>|null */
    public function getError(): ?array
    {
        return $this->error;
    }

    public function getJobId(): ?string
    {
        return $this->jobId;
    }

    public function getVariablesVersion(): int
    {
        return $this->variablesVersion;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'stackId' => $this->stack->getId(), 'number' => $this->number, 'commit' => $this->commit, 'composeSha256' => $this->composeSha256,
            'status' => $this->status, 'trigger' => $this->trigger, 'actor' => $this->actor, 'jobId' => $this->jobId,
            'services' => $this->services, 'error' => $this->error, 'config' => $this->config,
            'createdAt' => Wire::iso($this->createdAt), 'finishedAt' => Wire::iso($this->finishedAt),
        ];
    }
}
