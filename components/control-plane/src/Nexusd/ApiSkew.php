<?php

declare(strict_types=1);

namespace App\Nexusd;

use App\Entity\Node;

/**
 * Version skew between the main server and a worker (ADR-0029, MN-32): a worker whose operation set (`apiLevel` from `node.info`) is more than one
 * level away from this control plane gets only the basic operations: who it is, its baseline, its health and its update. Everything else is refused
 * here with `node.api_skew` (409) before anything is sent, until the worker is updated. An unknown level (never polled) is not judged.
 */
final class ApiSkew
{
    /** The operation set this control plane speaks: `ops.APILevel` of the nexusd it ships with */
    public const LEVEL = 1;

    private const BASIC = ['node.info', 'node.baseline', 'host.health', 'host.info'];

    public static function allowed(?int $nodeLevel, string $op): bool
    {
        return $nodeLevel === null || abs($nodeLevel - self::LEVEL) <= 1 || in_array($op, self::BASIC, true) || str_starts_with($op, 'system.update.');
    }

    /** @throws NexusdException node.api_skew */
    public static function guard(Node $node, string $op): void
    {
        $node->isLocal() || self::allowed($node->apiLevel(), $op) || throw new NexusdException('node.api_skew', 409, sprintf('worker %s speaks level %d, this control plane %d: update it first', $node->getName(), (int) $node->apiLevel(), self::LEVEL));
    }
}
