<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Outgoing webhook. subscription null = platform-wide (operators). See contracts/webhooks.md */
#[ORM\Entity]
#[ORM\Table(name: 'webhooks')]
#[ORM\Index(columns: ['subscription_id'])]
class Webhook
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastAttemptAt = null;

    #[ORM\Column(nullable: true)]
    private ?bool $lastOk = null;

    #[ORM\Column(nullable: true)]
    private ?int $lastHttpStatus = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $lastError = null;

    #[ORM\Column]
    private int $consecutiveFailures = 0;

    /** @param list<string> $events keys, prefixes ("update.*") or "*" */
    public function __construct(
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $subscriptionId,
        #[ORM\Column(length: 2048)]
        private string $url,
        /** HMAC key; needed in clear text to sign. Shown to the user exactly once. */
        #[ORM\Column(length: 100)]
        private string $secret,
        #[ORM\Column(type: 'json')]
        private array $events,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getSubscriptionId(): ?string
    {
        return $this->subscriptionId;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    public function getSecret(): string
    {
        return $this->secret;
    }

    /** Does this webhook want the notification key? */
    public function accepts(string $key): bool
    {
        foreach ($this->events as $event) {
            if ($event === '*' || $event === $key || (str_ends_with($event, '.*') && str_starts_with($key, substr($event, 0, -1)))) {
                return true;
            }
        }

        return false;
    }

    public function recordAttempt(bool $ok, ?int $httpStatus, ?string $error): void
    {
        $this->lastAttemptAt = new \DateTimeImmutable();
        $this->lastOk = $ok;
        $this->lastHttpStatus = $httpStatus;
        $this->lastError = $error;
        $this->consecutiveFailures = $ok ? 0 : $this->consecutiveFailures + 1;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'subscriptionId' => $this->subscriptionId,
            'url' => $this->url,
            'events' => $this->events,
            'createdAt' => Wire::iso($this->createdAt),
            'lastDelivery' => $this->lastAttemptAt === null ? null : [
                'at' => Wire::iso($this->lastAttemptAt),
                'ok' => $this->lastOk,
                'httpStatus' => $this->lastHttpStatus,
                'error' => $this->lastError,
                'consecutiveFailures' => $this->consecutiveFailures,
            ],
        ];
    }
}
