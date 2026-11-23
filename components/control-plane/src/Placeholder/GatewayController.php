<?php

declare(strict_types=1);

namespace App\Placeholder;

use App\Api\Op;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * AI gateway `/ai/v1/*` (Bearer = AI key, outside `/api/v1`): Phase 3.
 * Every operation is routed (so `tests/Contract` can prove contract and code agree) and answers 501 `feature.not_available`.
 * The capability of each operation is already enforced by `CapabilityListener`.
 */
final class GatewayController
{
    #[Op('GET', '/ai/v1/models', 'gatewayListModels', 'ai-key')]
    #[Op('POST', '/ai/v1/chat/completions', 'gatewayChatCompletions', 'ai-key')]
    public function __invoke(): JsonResponse
    {
        return new JsonResponse(['error' => ['message' => 'The AI gateway is not available yet.', 'type' => 'api_error', 'code' => 'feature_not_available']], 501);
    }
}
