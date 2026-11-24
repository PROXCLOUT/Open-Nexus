<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A model of a provider, addressed in the gateway by its `slug`. Prices (EUR per million tokens) feed the cost display and the usage metering. */
#[ORM\Entity]
#[ORM\Table(name: 'ai_models')]
class AiModel
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @param list<string> $capabilities */
    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private AiProvider $provider,
        #[ORM\Column(length: 200)]
        private string $modelId,
        #[ORM\Column(length: 64, unique: true)]
        private string $slug,
        #[ORM\Column(length: 80)]
        private string $displayName,
        #[ORM\Column(type: 'json')]
        private array $capabilities,
        #[ORM\Column]
        private bool $enabled = true,
        #[ORM\Column(name: 'price_in_per_mtok', nullable: true)]
        private ?float $priceInPerMTok = null,
        #[ORM\Column(name: 'price_out_per_mtok', nullable: true)]
        private ?float $priceOutPerMTok = null,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getProvider(): AiProvider
    {
        return $this->provider;
    }

    public function getModelId(): string
    {
        return $this->modelId;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function getDisplayName(): string
    {
        return $this->displayName;
    }

    /** @return list<string> */
    public function getCapabilities(): array
    {
        return $this->capabilities;
    }

    public function getLocation(): string
    {
        return $this->provider->getLocation();
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getPriceIn(): ?float
    {
        return $this->priceInPerMTok;
    }

    public function getPriceOut(): ?float
    {
        return $this->priceOutPerMTok;
    }

    /** @param list<string> $capabilities */
    public function change(string $slug, string $displayName, array $capabilities, bool $enabled, ?float $priceIn, ?float $priceOut): void
    {
        [$this->slug, $this->displayName, $this->capabilities, $this->enabled, $this->priceInPerMTok, $this->priceOutPerMTok] = [$slug, $displayName, $capabilities, $enabled, $priceIn, $priceOut];
    }

    /** EUR for the given tokens (0 without a price) */
    public function cost(int $tokensIn, int $tokensOut): float
    {
        return ($tokensIn * ($this->priceInPerMTok ?? 0.0) + $tokensOut * ($this->priceOutPerMTok ?? 0.0)) / 1_000_000;
    }

    /** @return array<string, mixed> */
    public function toArray(int $assignments): array
    {
        return [
            'id' => $this->id,
            'providerId' => $this->provider->getId(),
            'providerName' => $this->provider->getName(),
            'providerType' => $this->provider->getType(),
            'modelId' => $this->modelId,
            'slug' => $this->slug,
            'displayName' => $this->displayName,
            'capabilities' => $this->capabilities,
            'location' => $this->provider->getLocation(),
            'enabled' => $this->enabled,
            'assignments' => $assignments,
            'priceInPerMTok' => $this->priceInPerMTok,
            'priceOutPerMTok' => $this->priceOutPerMTok,
            'createdAt' => Wire::iso($this->createdAt),
        ];
    }

    /** @return array<string, mixed> `AiModelRef` */
    public function ref(): array
    {
        return [
            'id' => $this->id,
            'providerId' => $this->provider->getId(),
            'slug' => $this->slug,
            'displayName' => $this->displayName,
            'providerName' => $this->provider->getName(),
            'location' => $this->provider->getLocation(),
            'capabilities' => $this->capabilities,
        ];
    }
}
