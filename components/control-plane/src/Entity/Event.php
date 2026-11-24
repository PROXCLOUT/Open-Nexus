<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A platform event (contracts/events.md): key plus params, never a sentence. The one record behind
 * notifications (when it has audiences), outgoing webhooks and, later, automation triggers.
 */
#[ORM\Entity]
#[ORM\Table(name: 'events')]
#[ORM\Index(columns: ['customer_id'])]
#[ORM\Index(columns: ['subscription_id'])]
class Event
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $resolvedAt = null;

    /**
     * @param array<string, scalar|null> $params
     * @param array<string, string>      $ids      customerId, subscriptionId, serviceId, domainId, backupId, nodeId, …
     * @param list<string>               $audiences operator, customer, developer; empty = event only, no notification
     */
    public function __construct(
        #[ORM\Column(name: 'i18n_key', length: 100)]
        private string $key,
        #[ORM\Column(type: 'json')]
        private array $params,
        /** info, warning, critical */
        #[ORM\Column(length: 20)]
        private string $severity,
        #[ORM\Column(type: 'json')]
        private array $ids,
        /** Stored as ",operator,customer," so it can be searched with LIKE on every database */
        #[ORM\Column(length: 60)]
        private string $audienceList,
        #[ORM\Column(nullable: true)]
        private ?string $link = null,
        /** Same dedupe key = same event, created once */
        #[ORM\Column(length: 255, nullable: true, unique: true)]
        private ?string $dedupeKey = null,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $customerId = null,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $subscriptionId = null,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    /** @return array<string, scalar|null> */
    public function getParams(): array
    {
        return $this->params;
    }

    public function getSeverity(): string
    {
        return $this->severity;
    }

    /** @return array<string, string> */
    public function getIds(): array
    {
        return $this->ids;
    }

    /** @return list<string> */
    public function getAudiences(): array
    {
        return array_values(array_filter(explode(',', $this->audienceList)));
    }

    public function getLink(): ?string
    {
        return $this->link;
    }

    public function getCustomerId(): ?string
    {
        return $this->customerId;
    }

    public function getSubscriptionId(): ?string
    {
        return $this->subscriptionId;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getResolvedAt(): ?\DateTimeImmutable
    {
        return $this->resolvedAt;
    }

    /** The cause is gone (e.g. the update was applied): counts as read for everyone */
    public function resolve(): void
    {
        $this->resolvedAt ??= new \DateTimeImmutable();
    }

    /** Notification view for one user; `$audience` is the audience that made it visible to them */
    public function toNotification(string $audience, ?\DateTimeImmutable $readAt): array
    {
        return [
            'id' => $this->id,
            'key' => $this->key,
            'params' => Wire::object($this->params),
            'severity' => $this->severity,
            'category' => \App\Notification\NotificationCategories::of($this->key),
            'audience' => $audience,
            'customerId' => $this->customerId,
            'subscriptionId' => $this->subscriptionId,
            'link' => $this->link,
            'createdAt' => Wire::iso($this->createdAt),
            'readAt' => Wire::iso($readAt),
        ];
    }
}
