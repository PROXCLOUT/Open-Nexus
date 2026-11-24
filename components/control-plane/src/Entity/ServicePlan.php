<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Template for subscriptions: limits, isolation, optional AI defaults (applied by the AI module, Phase 3). */
#[ORM\Entity]
#[ORM\Table(name: 'service_plans')]
class ServicePlan
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /**
     * @param array<string, int|float> $limits see App\Plan\Limits
     * @param array<string, mixed>|null $ai
     */
    public function __construct(
        #[ORM\Column(length: 60, unique: true)]
        private string $name,
        #[ORM\Column(type: 'json')]
        private array $limits,
        #[ORM\Column(enumType: Isolation::class, length: 20)]
        private Isolation $isolation = Isolation::Standard,
        #[ORM\Column]
        private bool $selfService = false,
        #[ORM\Column(length: 500, nullable: true)]
        private ?string $description = null,
        #[ORM\Column(type: 'json', nullable: true)]
        private ?array $ai = null,
        /** standard, professional, enterprise (Begleitdokument 2.2) */
        #[ORM\Column(length: 20)]
        private string $securityTier = 'standard',
        /** @var array<string, bool>|null access switches (ssh, files, terminal, cron); null = all on */
        #[ORM\Column(type: 'json', nullable: true)]
        private ?array $access = null,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** @return array<string, int|float> */
    public function getLimits(): array
    {
        return $this->limits;
    }

    public function getIsolation(): Isolation
    {
        return $this->isolation;
    }

    public function getSecurityTier(): string
    {
        return $this->securityTier;
    }

    /** @return array<string, bool> */
    public function getAccess(): array
    {
        return \App\Plan\Access::effective($this->access, null);
    }

    /** @param array<string, bool> $access */
    public function setAccess(array $access): void
    {
        $this->access = $access;
    }

    public function isSelfService(): bool
    {
        return $this->selfService;
    }

    /** @param array<string, int|float> $limits @param array<string, mixed>|null $ai */
    public function replace(string $name, array $limits, Isolation $isolation, bool $selfService, ?string $description, ?array $ai, string $securityTier): void
    {
        [$this->name, $this->limits, $this->isolation, $this->selfService, $this->description, $this->ai, $this->securityTier] = [$name, $limits, $isolation, $selfService, $description, $ai, $securityTier];
    }

    public function toArray(int $subscriptions): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'limits' => $this->limits,
            'isolation' => $this->isolation->value,
            'selfService' => $this->selfService,
            'securityTier' => $this->securityTier,
            'ai' => $this->ai,
            'access' => $this->getAccess(),
            'subscriptions' => $subscriptions,
            'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
