<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** One run of a cron job (the last 50 per job are kept). */
#[ORM\Entity]
#[ORM\Table(name: 'cron_runs')]
#[ORM\Index(columns: ['job_id', 'started_at'])]
class CronRun
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private CronJob $job,
        /** schedule, manual */
        #[ORM\Column(name: 'run_trigger', length: 10)]
        private string $trigger,
        #[ORM\Column]
        private \DateTimeImmutable $startedAt,
        #[ORM\Column]
        private int $durationMs,
        #[ORM\Column]
        private int $exitCode,
        #[ORM\Column(type: 'text')]
        private string $outputTail,
    ) {
        $this->id = Wire::id();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getJob(): CronJob
    {
        return $this->job;
    }

    public function getExitCode(): int
    {
        return $this->exitCode;
    }

    public function status(): string
    {
        return match (true) {
            $this->exitCode === 0 => 'success',
            $this->exitCode === 124 => 'timeout',
            default => 'failed',
        };
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'jobId' => $this->job->getId(), 'trigger' => $this->trigger, 'status' => $this->status(),
            'startedAt' => Wire::iso($this->startedAt), 'durationMs' => $this->durationMs, 'exitCode' => $this->exitCode, 'outputTail' => $this->outputTail,
        ];
    }
}
