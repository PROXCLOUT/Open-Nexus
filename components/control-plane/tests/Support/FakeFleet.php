<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Node;
use App\Nexusd\NexusdClientInterface;
use App\Nexusd\NexusdClients;

/** One FakeNexusd per node endpoint; tests reach them through `at()`. */
final class FakeFleet implements NexusdClients
{
    /** @var array<string, FakeNexusd> by endpoint */
    private array $nodes = [];

    /** Integration tests send everything to real nexusd instances instead */
    private ?NexusdClients $real = null;

    public function delegateTo(NexusdClients $real): void
    {
        $this->real = $real;
    }

    public function for(Node $node): NexusdClientInterface
    {
        return $this->real?->for($node) ?? $this->at($node->getEndpoint());
    }

    public function at(string $endpoint): FakeNexusd
    {
        return $this->nodes[$endpoint] ??= new FakeNexusd($this, preg_replace('#^https?://#', '', $endpoint));
    }

    public function byAddress(string $address): ?FakeNexusd
    {
        foreach ($this->nodes as $node) {
            if ($node->address === $address) {
                return $node;
            }
        }

        return null;
    }
}
