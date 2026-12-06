<?php

declare(strict_types=1);

namespace App\Nexusd;

use App\Entity\Node;

/** One client per node: the local node over its socket, workers over the relay with mTLS (ADR-0029, phase 2). */
interface NexusdClients
{
    public function for(Node $node): NexusdClientInterface;
}
