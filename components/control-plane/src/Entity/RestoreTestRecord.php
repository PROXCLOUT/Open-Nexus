<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\InProject;
use Doctrine\ORM\Mapping as ORM;

/** The result of one restore test (scheduled or manual), contract `RestoreTest`. */
#[ORM\Entity]
#[ORM\Table(name: 'restore_tests')]
class RestoreTestRecord implements InProject
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    /** running, passed, failed */
    #[ORM\Column(length: 20)]
    private string $result = 'running';

    /** @var list<array{id: string, ok: bool, detail?: string}> */
    #[ORM\Column(type: 'json')]
    private array $checks = [];

    #[ORM\Column(nullable: true)]
    private ?float $durationSeconds = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $startedAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Backup $backup,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?BackupPolicy $policy,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?BackupTarget $target,
        /** schedule, manual */
        #[ORM\Column(name: 'started_by', length: 20)]
        private string $startedBy,
    ) {
        $this->id = Wire::id();
        $this->startedAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function customerId(): string
    {
        return $this->backup->customerId();
    }

    public function subscriptionId(): ?string
    {
        return $this->backup->subscriptionId();
    }

    public function projectId(): string
    {
        return $this->backup->projectId();
    }

    public function getBackup(): Backup
    {
        return $this->backup;
    }

    public function getPolicy(): ?BackupPolicy
    {
        return $this->policy;
    }

    public function getResult(): string
    {
        return $this->result;
    }

    /** @param list<array{id: string, ok: bool, detail?: string}> $checks */
    public function finish(bool $passed, array $checks, ?float $seconds): void
    {
        [$this->result, $this->checks, $this->durationSeconds, $this->finishedAt] = [$passed ? 'passed' : 'failed', $checks, $seconds, new \DateTimeImmutable()];
    }

    public function toArray(?\DateTimeImmutable $next = null): array
    {
        return [
            'id' => $this->id,
            'backupId' => $this->backup->getId(),
            'policyId' => $this->policy?->getId(),
            'targetId' => $this->target?->getId(),
            'environmentId' => $this->backup->getEnvironment()->getId(),
            'trigger' => $this->startedBy,
            'result' => $this->result,
            'checks' => $this->checks,
            'durationSeconds' => $this->durationSeconds,
            'startedAt' => Wire::iso($this->startedAt),
            'finishedAt' => Wire::iso($this->finishedAt),
            'nextAt' => Wire::iso($next),
        ];
    }
}
