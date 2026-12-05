<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\InProject;
use Doctrine\ORM\Mapping as ORM;

/** A web terminal session: the record of the signed WebSocket address handed out. The relay itself is a separate component. */
#[ORM\Entity]
#[ORM\Table(name: 'terminal_sessions')]
class TerminalSession implements InProject
{
    public const CELL = 'cell';
    public const SERVICE = 'service';

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $closedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Environment $environment,
        #[ORM\Column(length: 26)]
        private string $userId,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $serviceId,
        #[ORM\Column]
        private int $maxMinutes,
        #[ORM\Column]
        private int $idleMinutes,
        #[ORM\Column]
        private bool $recording,
        /** End of the one-time address (60 s) */
        #[ORM\Column]
        private \DateTimeImmutable $expiresAt,
        /** `cell`: the shell of the cell; `service`: the instance of an image service (ADR-0028) */
        #[ORM\Column(length: 7, options: ['default' => 'cell'])]
        private string $target = self::CELL,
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

    public function getUserId(): string
    {
        return $this->userId;
    }

    public function getTarget(): string
    {
        return $this->target;
    }

    public function getServiceId(): ?string
    {
        return $this->serviceId;
    }

    public function isClosed(): bool
    {
        return $this->closedAt !== null;
    }

    /** Still counts against the limit: not closed and inside its maximum duration */
    public function isOpen(?\DateTimeImmutable $now = null): bool
    {
        return $this->closedAt === null && $this->createdAt->modify("+{$this->maxMinutes} minutes") > ($now ?? new \DateTimeImmutable());
    }

    public function close(): int
    {
        $this->closedAt = new \DateTimeImmutable();

        return max(0, (int) ceil(($this->closedAt->getTimestamp() - $this->createdAt->getTimestamp()) / 60));
    }

    /** @return array<string, mixed> */
    public function toArray(string $wsUrl): array
    {
        return [
            'id' => $this->id,
            'environmentId' => $this->environment->getId(),
            'serviceId' => $this->serviceId,
            'target' => $this->target,
            'wsUrl' => $wsUrl,
            'expiresAt' => Wire::iso($this->expiresAt),
            'recording' => $this->recording,
            'idleMinutes' => $this->idleMinutes,
        ];
    }
}
