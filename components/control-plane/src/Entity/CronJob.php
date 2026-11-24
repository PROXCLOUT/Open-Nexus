<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A scheduled command of an environment; it runs inside the cell as the project user (nexusd `cron.set`, the cron daemon of the cell). */
#[ORM\Entity]
#[ORM\Table(name: 'cron_jobs')]
#[ORM\Index(columns: ['environment_id'])]
class CronJob
{
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastRunAt = null;

    #[ORM\Column(nullable: true)]
    private ?int $lastExitCode = null;

    /** Minute (UTC, `YmdHi`) of the last scheduled start: a job starts once per matching minute */
    #[ORM\Column(length: 12, nullable: true)]
    private ?string $lastTick = null;

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Environment $environment,
        #[ORM\Column(length: 60)]
        private string $name,
        #[ORM\Column(length: 200)]
        private string $schedule,
        #[ORM\Column(length: 2000)]
        private string $command,
        #[ORM\Column(length: 64)]
        private string $timezone = 'Europe/Berlin',
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $serviceId = null,
        #[ORM\Column]
        private bool $enabled = true,
        #[ORM\Column]
        private bool $notifyOnFailure = false,
        #[ORM\Column]
        private int $timeoutSeconds = 300,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getEnvironment(): Environment
    {
        return $this->environment;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getSchedule(): string
    {
        return $this->schedule;
    }

    public function getCommand(): string
    {
        return $this->command;
    }

    public function getTimezone(): string
    {
        return $this->timezone;
    }

    public function getServiceId(): ?string
    {
        return $this->serviceId;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function notifiesOnFailure(): bool
    {
        return $this->notifyOnFailure;
    }

    public function getTimeoutSeconds(): int
    {
        return $this->timeoutSeconds;
    }

    public function getLastTick(): ?string
    {
        return $this->lastTick;
    }

    public function markTick(string $minute): void
    {
        $this->lastTick = $minute;
    }

    public function replace(string $name, string $schedule, string $command, string $timezone, ?string $serviceId, bool $enabled, bool $notifyOnFailure, int $timeoutSeconds): void
    {
        [$this->name, $this->schedule, $this->command, $this->timezone, $this->serviceId, $this->enabled, $this->notifyOnFailure, $this->timeoutSeconds] =
            [$name, $schedule, $command, $timezone, $serviceId, $enabled, $notifyOnFailure, $timeoutSeconds];
    }

    public function recordRun(\DateTimeImmutable $at, int $exitCode): void
    {
        [$this->lastRunAt, $this->lastExitCode] = [$at, $exitCode];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'environmentId' => $this->environment->getId(),
            'name' => $this->name,
            'schedule' => $this->schedule,
            'command' => $this->command,
            'serviceId' => $this->serviceId,
            'enabled' => $this->enabled,
            'notifyOnFailure' => $this->notifyOnFailure,
            'timeoutSeconds' => $this->timeoutSeconds,
            'timezone' => $this->timezone,
            'lastRunAt' => $this->lastRunAt === null ? null : Wire::iso($this->lastRunAt),
            'lastExitCode' => $this->lastExitCode,
            'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
