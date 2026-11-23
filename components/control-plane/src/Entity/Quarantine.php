<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A quarantine of a project, a subscription or a node: frozen, cut off from the network, evidence kept; released only with a clean restore and a decision. */
#[ORM\Entity]
#[ORM\Table(name: 'quarantines')]
class Quarantine
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $startedAt;

    /** active | restoring | comparing | awaiting_approval | released | failed */
    #[ORM\Column(length: 20)]
    private string $status = 'active';

    /** @var list<array<string, mixed>> */
    #[ORM\Column(type: 'json')]
    private array $timeline = [];

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $release = null;

    /** @var list<string> cells (environment ids) the quarantine covers */
    #[ORM\Column(type: 'json')]
    private array $environmentIds = [];

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $findingId = null;

    public function __construct(
        /** project | subscription | node */
        #[ORM\Column(length: 12)]
        private string $scopeType,
        #[ORM\Column(length: 26)]
        private string $scopeId,
        #[ORM\Column(length: 120, nullable: true)]
        private ?string $scopeName,
        #[ORM\Column(length: 1000)]
        private string $reason,
        /** manual | rule */
        #[ORM\Column(length: 8)]
        private string $trigger,
        /** user id or `system` */
        #[ORM\Column(length: 26)]
        private string $startedBy,
        #[ORM\Column(length: 60, nullable: true)]
        private ?string $ruleId = null,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $subscriptionId = null,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $customerId = null,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $projectId = null,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $nodeId = null,
    ) {
        $this->id = Wire::id();
        $this->startedAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getScopeType(): string
    {
        return $this->scopeType;
    }

    public function getScopeId(): string
    {
        return $this->scopeId;
    }

    public function getScopeName(): ?string
    {
        return $this->scopeName;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
    }

    public function isHeld(): bool
    {
        return $this->status !== 'released';
    }

    public function getSubscriptionId(): ?string
    {
        return $this->subscriptionId;
    }

    public function getCustomerId(): ?string
    {
        return $this->customerId;
    }

    public function getProjectId(): ?string
    {
        return $this->projectId;
    }

    public function getNodeId(): ?string
    {
        return $this->nodeId;
    }

    public function getStartedBy(): string
    {
        return $this->startedBy;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    /** @param list<string> $ids */
    public function setEnvironmentIds(array $ids): void
    {
        $this->environmentIds = $ids;
    }

    /** @return list<string> */
    public function getEnvironmentIds(): array
    {
        return $this->environmentIds;
    }

    public function attachFinding(string $id): void
    {
        $this->findingId = $id;
    }

    public function getFindingId(): ?string
    {
        return $this->findingId;
    }

    /** @param array<string, mixed> $params */
    public function step(string $key, bool $ok = true, array $params = []): void
    {
        $this->timeline[] = ['at' => Wire::iso(new \DateTimeImmutable()), 'key' => $key, 'ok' => $ok, 'params' => $params === [] ? new \stdClass() : $params];
    }

    /** @return array<string, mixed>|null */
    public function getRelease(): ?array
    {
        return $this->release;
    }

    /** @param array<string, mixed>|null $release */
    public function setRelease(?array $release): void
    {
        $this->release = $release;
    }

    /** @return array<string, mixed> `Quarantine`; customers get no evidence details */
    public function toArray(int $evidenceCount, bool $customerView = false): array
    {
        return [
            'id' => $this->id,
            'scope' => ['type' => $this->scopeType, 'id' => $this->scopeId, 'name' => $this->scopeName, 'environmentIds' => $this->environmentIds],
            'status' => $this->status,
            'reason' => $customerView ? '' : $this->reason,
            'trigger' => $this->trigger,
            'ruleId' => $this->ruleId,
            'findingId' => $this->findingId,
            'startedAt' => Wire::iso($this->startedAt),
            'startedBy' => $customerView ? 'support' : $this->startedBy,
            'evidenceCount' => $customerView ? 0 : $evidenceCount,
            'timeline' => $customerView ? [] : $this->timeline,
            'release' => $customerView ? null : $this->release,
        ];
    }
}
