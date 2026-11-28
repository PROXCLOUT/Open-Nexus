<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'jobs')]
#[ORM\Index(columns: ['subscription_id'])]
#[ORM\Index(columns: ['customer_id'])]
#[ORM\Index(columns: ['project_id'])]
#[ORM\Index(columns: ['parent_job_id'])]
class Job
{
    /** First try plus the retries configured in messenger.yaml */
    public const MAX_ATTEMPTS = 4;

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    /** queued, running, succeeded, failed */
    #[ORM\Column(length: 20)]
    private string $status = 'queued';

    #[ORM\Column]
    private int $attempts = 0;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $errorCode = null;

    #[ORM\Column(type: 'json')]
    private array $errorParams = [];

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $result = null;

    /** Encrypted JSON of one-time secrets (e.g. a new database password); handed out once to the initiator */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $secrets = null;

    /** The actor nexusd must see when this job acts for an acting support session (`support:<id>;obo=<id>`, B-11); null = derived from the initiator */
    #[ORM\Column(length: 128, nullable: true)]
    private ?string $nexusdActor = null;

    /** The bulk operation or software batch this job belongs to (`Job.parentJobId`); null for ordinary jobs */
    #[ORM\Column(length: 26, nullable: true)]
    private ?string $parentJobId = null;

    /** Step-by-step log (`App\Job\JobLog`): bounded, scrubbed, kept with the job (and its retention), also after a failure */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $log = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    /**
     * @param array<string, mixed>               $payload
     * @param array{type: string, id: string}|null $resource affected or newly created resource
     */
    public function __construct(
        #[ORM\Column(length: 50)]
        private string $type,
        /** Plain ids, no foreign keys: jobs outlive their resources */
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $customerId,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $subscriptionId,
        #[ORM\Column(type: 'json')]
        private array $payload,
        /** E-mail of the initiator, "system" or "automation:<id>" */
        #[ORM\Column(length: 255)]
        private string $actor,
        /** User id of the initiator: only they may read `result.secrets` */
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $actorUserId,
        /** Audit target, e.g. the cell name */
        #[ORM\Column(length: 255)]
        private string $target,
        #[ORM\Column(type: 'json', nullable: true)]
        private ?array $resource = null,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $projectId = null,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    /** Deterministic nexusd requestId `<jobId>:<step>` (max 64 chars): a retried job repeats a call under the same id. */
    public function step(string $step): string
    {
        return $this->id.':'.(strlen($step) > 37 ? substr(hash('sha256', $step), 0, 37) : $step);
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getParentJobId(): ?string
    {
        return $this->parentJobId;
    }

    public function setParentJobId(?string $id): void
    {
        $this->parentJobId = $id;
    }

    /** @return array<string, mixed>|null */
    public function getLog(): ?array
    {
        return $this->log;
    }

    /** @param array<string, mixed>|null $log */
    public function setLog(?array $log): void
    {
        $this->log = $log;
    }

    public function getResult(): ?array
    {
        return $this->result;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getFinishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function getCustomerId(): ?string
    {
        return $this->customerId;
    }

    public function getSubscriptionId(): ?string
    {
        return $this->subscriptionId;
    }

    /** @return array<string, mixed> */
    public function getProjectId(): ?string
    {
        return $this->projectId;
    }

    public function getPayload(): array
    {
        return $this->payload;
    }

    /** Removes payload keys that must not outlive the work (values the person typed for one run): called when the job is done, whatever the outcome. @param list<string> $keys */
    public function scrubPayload(array $keys): void
    {
        $this->payload = array_diff_key($this->payload, array_flip($keys));
    }

    public function getActor(): string
    {
        return $this->actor;
    }

    public function getNexusdActor(): ?string
    {
        return $this->nexusdActor;
    }

    public function setNexusdActor(?string $actor): void
    {
        $this->nexusdActor = $actor;
    }

    public function getActorUserId(): ?string
    {
        return $this->actorUserId;
    }

    public function getTarget(): string
    {
        return $this->target;
    }

    public function getAttempts(): int
    {
        return $this->attempts;
    }

    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    /** @return array<string, mixed> */
    public function getErrorParams(): array
    {
        return $this->errorParams;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isFinished(): bool
    {
        return in_array($this->status, ['succeeded', 'failed'], true);
    }

    public function start(): void
    {
        $this->status = 'running';
        ++$this->attempts;
    }

    /** @param array<string, mixed> $result */
    public function succeed(array $result = []): void
    {
        $this->status = 'succeeded';
        $this->errorCode = null;
        $this->errorParams = [];
        $this->result = $result === [] ? $this->result : $result;
        $this->finishedAt = new \DateTimeImmutable();
    }

    /** @param array<string, mixed> $result */
    public function setResult(array $result): void
    {
        $this->result = $result;
    }

    public function setSecrets(?string $encryptedJson): void
    {
        $this->secrets = $encryptedJson;
    }

    public function getSecrets(): ?string
    {
        return $this->secrets;
    }

    /** A retry is still pending: remember the error, keep the job open */
    public function retryLater(string $code, array $params): void
    {
        $this->status = 'queued';
        $this->errorCode = $code;
        $this->errorParams = $params;
    }

    public function fail(string $code, array $params): void
    {
        $this->status = 'failed';
        $this->errorCode = $code;
        $this->errorParams = $params;
        $this->finishedAt = new \DateTimeImmutable();
    }

    /**
     * @param array<string, string>     $secrets   plaintext secrets to show (first read by the initiator only)
     * @param array<string, mixed>|null $diagnosis ErrorDiagnosis of a failed job
     */
    public function toArray(array $secrets = [], ?array $diagnosis = null): array
    {
        $result = $this->result;
        if ($result !== null || $secrets !== []) {
            $result = ($result ?? []) + ['secrets' => Wire::object($secrets)];
        }

        return [
            'id' => $this->id,
            'type' => $this->type,
            'status' => $this->status,
            'resource' => $this->resource,
            'customerId' => $this->customerId,
            'subscriptionId' => $this->subscriptionId,
            'projectId' => $this->projectId,
            'parentJobId' => $this->parentJobId,
            'attempts' => $this->attempts,
            'hasLog' => $this->log !== null,
            'error' => $this->errorCode === null ? null : ['code' => $this->errorCode, 'params' => Wire::object($this->errorParams)],
            'diagnosis' => $diagnosis,
            'result' => $result === null ? null : Wire::object($result),
            'createdAt' => Wire::iso($this->createdAt),
            'finishedAt' => Wire::iso($this->finishedAt),
        ];
    }
}
