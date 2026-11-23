<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Key plus params only, never a sentence. Read state lives in NotificationRead; resolved ones count as read for everyone. */
#[ORM\Entity]
#[ORM\Table(name: 'notifications')]
class Notification
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $resolvedAt = null;

    public function __construct(
        #[ORM\Column(name: 'i18n_key', length: 100)]
        private string $key,
        #[ORM\Column(type: 'json')]
        private array $params,
        /** info, warning, critical */
        #[ORM\Column(length: 20)]
        private string $severity,
        /** customer, developer, operator */
        #[ORM\Column(length: 20)]
        private string $audience,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $projectId = null,
        #[ORM\Column(nullable: true)]
        private ?string $link = null,
        /** Same dedupe key = same notification, created once */
        #[ORM\Column(length: 255, nullable: true, unique: true)]
        private ?string $dedupeKey = null,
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

    public function getSeverity(): string
    {
        return $this->severity;
    }

    public function getLink(): ?string
    {
        return $this->link;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getAudience(): string
    {
        return $this->audience;
    }

    public function getParams(): array
    {
        return $this->params;
    }

    public function resolve(): void
    {
        $this->resolvedAt ??= new \DateTimeImmutable();
    }

    public function getResolvedAt(): ?\DateTimeImmutable
    {
        return $this->resolvedAt;
    }

    public function getProjectId(): ?string
    {
        return $this->projectId;
    }

    public function toArray(?\DateTimeImmutable $readAt): array
    {
        return [
            'id' => $this->id,
            'key' => $this->key,
            'params' => Wire::object($this->params),
            'severity' => $this->severity,
            'audience' => $this->audience,
            'projectId' => $this->projectId,
            'link' => $this->link,
            'createdAt' => Wire::iso($this->createdAt),
            'readAt' => Wire::iso($readAt),
        ];
    }
}
