<?php

declare(strict_types=1);

namespace App\Node;

use App\Api\ProblemException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The switch behind the multi-node operation (ADR-0029, MN-00/MN-26). The code of phase 2 is complete but stays gated: with
 * `NEXUS_MULTI_NODE_ENABLED=0` (the default) every entry (join file, approve, revoke) answers `409 node.multi_disabled` exactly as before. The operator
 * switches it on only after the security checkpoint and the two-VM test (MN-26), see contracts/nexusd-ops.md "Freischaltung".
 */
final class MultiNodeSwitch
{
    public function __construct(
        #[Autowire('%env(bool:NEXUS_MULTI_NODE_ENABLED)%')]
        private bool $enabled = false,
    ) {
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    /** Tests only: the production value comes from the environment */
    public function force(bool $enabled): void
    {
        $this->enabled = $enabled;
    }

    /** @throws ProblemException 409 node.multi_disabled */
    public function require(): void
    {
        $this->enabled || throw ProblemException::conflict('node.multi_disabled');
    }
}
