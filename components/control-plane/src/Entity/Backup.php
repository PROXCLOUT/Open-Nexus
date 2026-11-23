<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\Scoped;
use Doctrine\ORM\Mapping as ORM;

/** A snapshot of the subscription's cell. It counts as proven only after a passed restore test. */
#[ORM\Entity]
#[ORM\Table(name: 'backups')]
class Backup implements Scoped
{
    public const KINDS = ['manual', 'scheduled', 'pre-deploy', 'pre-restore'];

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    /** creating, ready, failed */
    #[ORM\Column(length: 20)]
    private string $status = 'creating';

    /** Snapshot id in nexusd */
    #[ORM\Column(length: 100, nullable: true)]
    private ?string $nexusdId = null;

    #[ORM\Column(nullable: true)]
    private ?int $sizeBytes = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $restoreTestedAt = null;

    /** passed, failed */
    #[ORM\Column(length: 10, nullable: true)]
    private ?string $restoreTestResult = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Subscription $subscription,
        #[ORM\Column(length: 80)]
        private string $label,
        #[ORM\Column(length: 20)]
        private string $kind,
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

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isReady(): bool
    {
        return $this->status === 'ready';
    }

    public function getNexusdId(): ?string
    {
        return $this->nexusdId;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getRestoreTestedAt(): ?\DateTimeImmutable
    {
        return $this->restoreTestedAt;
    }

    public function isRestoreProven(): bool
    {
        return $this->restoreTestResult === 'passed';
    }

    public function markReady(string $nexusdId, ?int $sizeBytes): void
    {
        [$this->status, $this->nexusdId, $this->sizeBytes] = ['ready', $nexusdId, $sizeBytes];
    }

    public function markFailed(): void
    {
        $this->status = 'failed';
    }

    public function recordRestoreTest(bool $passed): void
    {
        $this->restoreTestResult = $passed ? 'passed' : 'failed';
        $this->restoreTestedAt = $passed ? new \DateTimeImmutable() : $this->restoreTestedAt;
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'subscriptionId' => $this->subscription->getId(),
            'label' => $this->label,
            'kind' => $this->kind,
            'status' => $this->status,
            'sizeBytes' => $this->sizeBytes,
            'restoreTestedAt' => Wire::iso($this->restoreTestedAt),
            'restoreTestResult' => $this->restoreTestResult,
            'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
