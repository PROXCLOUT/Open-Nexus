<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\Scoped;
use Doctrine\ORM\Mapping as ORM;

/** A human decision an automation run waits for (step `approval`). Open ones expire; deleting the automation rejects them. */
#[ORM\Entity]
#[ORM\Table(name: 'automation_approvals')]
#[ORM\Index(columns: ['status', 'expires_at'])]
#[ORM\Index(columns: ['run_id'])]
class Approval implements Scoped
{
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const EXPIRED = 'expired';

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column(length: 20)]
    private string $status = self::PENDING;

    #[ORM\Column]
    private \DateTimeImmutable $requestedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $decidedAt = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $decidedBy = null;

    #[ORM\Column(name: 'decision_comment', length: 1000, nullable: true)]
    private ?string $comment = null;

    /** @param array<string, mixed>|null $plan what the following API step would do (`Plan`) */
    public function __construct(
        #[ORM\Column(length: 26)]
        private string $runId,
        #[ORM\Column(length: 26)]
        private string $automationId,
        #[ORM\Column(length: 120)]
        private string $automationName,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $customerId,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $subscriptionId,
        #[ORM\Column(length: 32)]
        private string $stepId,
        #[ORM\Column(length: 1000)]
        private string $message,
        #[ORM\Column(type: 'json', nullable: true)]
        private ?array $plan,
        #[ORM\Column]
        private \DateTimeImmutable $expiresAt,
    ) {
        $this->id = Wire::id();
        $this->requestedAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getRunId(): string
    {
        return $this->runId;
    }

    public function getAutomationId(): string
    {
        return $this->automationId;
    }

    public function getAutomationName(): string
    {
        return $this->automationName;
    }

    public function getStepId(): string
    {
        return $this->stepId;
    }

    public function customerId(): string
    {
        return $this->customerId ?? '';
    }

    public function subscriptionId(): ?string
    {
        return $this->subscriptionId;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getRequestedAt(): \DateTimeImmutable
    {
        return $this->requestedAt;
    }

    public function getDecidedBy(): ?string
    {
        return $this->decidedBy;
    }

    public function getComment(): ?string
    {
        return $this->comment;
    }

    public function decide(string $status, ?string $by, ?string $comment): void
    {
        $this->status = $status;
        $this->decidedAt = new \DateTimeImmutable();
        $this->decidedBy = $by;
        $this->comment = $comment;
    }

    /** @return array<string, mixed> `Approval` */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'runId' => $this->runId,
            'automationId' => $this->automationId,
            'automationName' => $this->automationName,
            'subscriptionId' => $this->subscriptionId,
            'stepId' => $this->stepId,
            'status' => $this->status,
            'message' => $this->message,
            'plan' => $this->plan,
            'requestedAt' => Wire::iso($this->requestedAt),
            'expiresAt' => Wire::iso($this->expiresAt),
            'decidedAt' => Wire::iso($this->decidedAt),
            'decidedBy' => $this->decidedBy,
            'comment' => $this->comment,
        ];
    }
}
