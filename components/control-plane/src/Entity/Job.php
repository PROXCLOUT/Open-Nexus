<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'jobs')]
#[ORM\Index(columns: ['project_id'])]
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

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    public function __construct(
        #[ORM\Column(length: 50)]
        private string $type,
        /** Plain id, no foreign key: jobs outlive their project */
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $projectId,
        #[ORM\Column(type: 'json')]
        private array $payload,
        /** E-mail of the initiator or "system" */
        #[ORM\Column(length: 255)]
        private string $actor,
        /** Audit target, e.g. the cell name */
        #[ORM\Column(length: 255)]
        private string $target,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getProjectId(): ?string
    {
        return $this->projectId;
    }

    public function getPayload(): array
    {
        return $this->payload;
    }

    public function getActor(): string
    {
        return $this->actor;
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

    public function isFinished(): bool
    {
        return in_array($this->status, ['succeeded', 'failed'], true);
    }

    public function start(): void
    {
        $this->status = 'running';
        ++$this->attempts;
    }

    public function succeed(): void
    {
        $this->status = 'succeeded';
        $this->errorCode = null;
        $this->errorParams = [];
        $this->finishedAt = new \DateTimeImmutable();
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

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'projectId' => $this->projectId,
            'status' => $this->status,
            'attempts' => $this->attempts,
            'error' => $this->errorCode === null ? null : [
                'code' => $this->errorCode,
                'params' => Wire::object($this->errorParams),
            ],
            'createdAt' => Wire::iso($this->createdAt),
            'finishedAt' => Wire::iso($this->finishedAt),
        ];
    }
}
