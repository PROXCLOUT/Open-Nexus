<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\InProject;
use Doctrine\ORM\Mapping as ORM;

/** A snapshot of an environment's cell. It counts as proven only after a passed restore test. */
#[ORM\Entity]
#[ORM\Table(name: 'backups')]
class Backup implements InProject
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

    /** application (databases quiesced), crash (N6) */
    #[ORM\Column(length: 20)]
    private string $consistency = 'crash';

    /** @var list<array{id: string, ok: bool, detail?: string}> checks of the last restore test */
    #[ORM\Column(type: 'json')]
    private array $restoreTestChecks = [];

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Environment $environment,
        #[ORM\Column(length: 80)]
        private string $label,
        #[ORM\Column(length: 20)]
        private string $kind,
        /** Pre-deploy backups: the service they protect */
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $serviceId = null,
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

    public function getSubscription(): Subscription
    {
        return $this->environment->getSubscription();
    }

    /** @return list<array{id: string, ok: bool, detail?: string}> */
    public function getRestoreTestChecks(): array
    {
        return $this->restoreTestChecks;
    }

    public function getConsistency(): string
    {
        return $this->consistency;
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

    public function markReady(string $nexusdId, ?int $sizeBytes, string $consistency = 'crash'): void
    {
        [$this->status, $this->nexusdId, $this->sizeBytes, $this->consistency] = ['ready', $nexusdId, $sizeBytes, $consistency];
    }

    public function markFailed(): void
    {
        $this->status = 'failed';
    }

    /** @param list<array{id: string, ok: bool, detail?: string}> $checks */
    public function recordRestoreTest(bool $passed, array $checks = []): void
    {
        $this->restoreTestChecks = $checks;
        $this->restoreTestResult = $passed ? 'passed' : 'failed';
        $this->restoreTestedAt = $passed ? new \DateTimeImmutable() : $this->restoreTestedAt;
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'subscriptionId' => $this->environment->subscriptionId(),
            'projectId' => $this->environment->projectId(),
            'environmentId' => $this->environment->getId(),
            'serviceId' => $this->serviceId,
            'consistency' => $this->consistency,
            'label' => $this->label,
            'kind' => $this->kind,
            'status' => $this->status,
            'sizeBytes' => $this->sizeBytes,
            'restoreTestedAt' => Wire::iso($this->restoreTestedAt),
            'restoreTestResult' => $this->restoreTestResult,
            'restoreTestChecks' => $this->restoreTestChecks,
            'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
