<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Monthly consumption per (customer, subscription, model, purpose): counters only, never prompts or answers. `subscriptionId` is '' for customer-level use. */
#[ORM\Entity]
#[ORM\Table(name: 'ai_usage')]
#[ORM\UniqueConstraint(columns: ['period', 'customer_id', 'subscription_id', 'model_id', 'purpose'])]
class AiUsage
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column(type: 'bigint')]
    private int $requests = 0;

    #[ORM\Column(type: 'bigint')]
    private int $tokensIn = 0;

    #[ORM\Column(type: 'bigint')]
    private int $tokensOut = 0;

    /** cost in micro-EUR (1e-6), integer to stay exact */
    #[ORM\Column(type: 'bigint')]
    private int $costMicro = 0;

    public function __construct(
        #[ORM\Column(length: 7)]
        private string $period,
        #[ORM\Column(length: 26)]
        private string $customerId,
        #[ORM\Column(length: 26)]
        private string $subscriptionId,
        #[ORM\Column(length: 26)]
        private string $modelId,
        #[ORM\Column(length: 20)]
        private string $purpose,
    ) {
        $this->id = Wire::id();
    }

    public function add(int $tokensIn, int $tokensOut, float $costEur): void
    {
        ++$this->requests;
        $this->tokensIn += $tokensIn;
        $this->tokensOut += $tokensOut;
        $this->costMicro += (int) round($costEur * 1_000_000);
    }

    /** @return array<string, mixed> `AiUsageRow` */
    public function toArray(): array
    {
        return [
            'customerId' => $this->customerId,
            'subscriptionId' => $this->subscriptionId === '' ? null : $this->subscriptionId,
            'modelId' => $this->modelId,
            'purpose' => $this->purpose,
            'requests' => $this->requests,
            'tokensIn' => $this->tokensIn,
            'tokensOut' => $this->tokensOut,
            'costEur' => round($this->costMicro / 1_000_000, 6),
        ];
    }
}
