<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\Scoped;
use Doctrine\ORM\Mapping as ORM;

/** Which models a customer (or one subscription) may use, with default model, monthly token quota and purposes. The consent for external providers lives here. */
#[ORM\Entity]
#[ORM\Table(name: 'ai_assignments')]
#[ORM\Index(columns: ['customer_id', 'subscription_id'])]
class AiAssignment implements Scoped
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    /** @var array<string, mixed>|null {acceptedAt, acceptedBy: {id, email}, onBehalf, providerIds} */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $consent = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /**
     * @param list<string> $modelIds
     * @param list<string> $purposes
     */
    public function __construct(
        #[ORM\Column(length: 26)]
        private string $customerId,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $subscriptionId,
        #[ORM\Column(type: 'json')]
        private array $modelIds,
        #[ORM\Column(length: 26)]
        private string $defaultModelId,
        #[ORM\Column(nullable: true)]
        private ?int $monthlyTokenQuota,
        #[ORM\Column(type: 'json')]
        private array $purposes,
    ) {
        $this->id = Wire::id();
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function customerId(): string
    {
        return $this->customerId;
    }

    public function subscriptionId(): ?string
    {
        return $this->subscriptionId;
    }

    /** @return list<string> */
    public function getModelIds(): array
    {
        return $this->modelIds;
    }

    public function getDefaultModelId(): string
    {
        return $this->defaultModelId;
    }

    public function getMonthlyTokenQuota(): ?int
    {
        return $this->monthlyTokenQuota;
    }

    /** @return list<string> */
    public function getPurposes(): array
    {
        return $this->purposes;
    }

    /** @return array<string, mixed>|null */
    public function getConsent(): ?array
    {
        return $this->consent;
    }

    /**
     * @param list<string> $modelIds
     * @param list<string> $purposes
     */
    public function replace(array $modelIds, string $defaultModelId, ?int $quota, array $purposes): void
    {
        [$this->modelIds, $this->defaultModelId, $this->monthlyTokenQuota, $this->purposes, $this->updatedAt] = [$modelIds, $defaultModelId, $quota, $purposes, new \DateTimeImmutable()];
    }

    /** @param array<string, mixed>|null $consent */
    public function setConsent(?array $consent): void
    {
        [$this->consent, $this->updatedAt] = [$consent, new \DateTimeImmutable()];
    }

    /**
     * @param list<array<string, mixed>> $models `AiModelRef` of the assigned models
     *
     * @return array<string, mixed>
     */
    public function toArray(array $models): array
    {
        return [
            'id' => $this->id,
            'customerId' => $this->customerId,
            'subscriptionId' => $this->subscriptionId,
            'modelIds' => $this->modelIds,
            'defaultModelId' => $this->defaultModelId,
            'monthlyTokenQuota' => $this->monthlyTokenQuota,
            'purposes' => $this->purposes,
            'externalDataConsent' => $this->consent,
            'models' => $models,
            'createdAt' => Wire::iso($this->createdAt),
            'updatedAt' => Wire::iso($this->updatedAt),
        ];
    }
}
