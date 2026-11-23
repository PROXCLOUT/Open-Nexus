<?php

declare(strict_types=1);

namespace App\Api;

use Symfony\Component\Routing\Attribute\Route;

/**
 * One API operation of contracts/openapi.yaml: the route is named after the `operationId` and carries the
 * `x-capability` as route default `_cap`. `CapabilityListener` enforces it, `tests/Contract` compares it with the contract.
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class Op extends Route
{
    public function __construct(string $method, string $path, string $operationId, string $capability = 'authenticated')
    {
        parent::__construct($path, $operationId, defaults: ['_cap' => $capability], methods: $method);
    }
}
