<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A KI provider (ADR-0009): Anthropic, OpenAI, Ollama (AI cell or external) or any OpenAI-compatible endpoint. The API key is write-only and stored encrypted. */
#[ORM\Entity]
#[ORM\Table(name: 'ai_providers')]
class AiProvider
{
    public const TYPES = ['anthropic', 'openai', 'ollama', 'openai-compatible'];
    public const LOCATIONS = ['local', 'external'];

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    /** unknown, ok, unreachable, auth_failed */
    #[ORM\Column(length: 20)]
    private string $status = 'unknown';

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastCheckedAt = null;

    #[ORM\Column(length: 60, nullable: true)]
    private ?string $lastError = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @param string|null $apiKey encrypted (`Secrets`), never returned */
    public function __construct(
        #[ORM\Column(length: 20)]
        private string $type,
        #[ORM\Column(length: 60, unique: true)]
        private string $name,
        #[ORM\Column(length: 2048, nullable: true)]
        private ?string $baseUrl,
        #[ORM\Column(length: 10)]
        private string $location,
        #[ORM\Column]
        private bool $enabled,
        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $apiKey = null,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getBaseUrl(): ?string
    {
        return $this->baseUrl;
    }

    public function getLocation(): string
    {
        return $this->location;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function getApiKey(): ?string
    {
        return $this->apiKey;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function change(string $name, ?string $baseUrl, string $location, bool $enabled): void
    {
        [$this->name, $this->baseUrl, $this->location, $this->enabled] = [$name, $baseUrl, $location, $enabled];
    }

    public function setApiKey(?string $encrypted): void
    {
        $this->apiKey = $encrypted;
    }

    public function recordCheck(string $status, ?string $error): void
    {
        [$this->status, $this->lastError, $this->lastCheckedAt] = [$status, $error, new \DateTimeImmutable()];
    }

    /** @return array<string, mixed> */
    public function toArray(int $modelCount): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'name' => $this->name,
            'baseUrl' => $this->baseUrl,
            'location' => $this->location,
            'enabled' => $this->enabled,
            'status' => $this->status,
            'lastCheckedAt' => Wire::iso($this->lastCheckedAt),
            'lastError' => $this->lastError,
            'apiKeySet' => $this->apiKey !== null,
            'modelCount' => $modelCount,
            'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
