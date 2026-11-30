<?php

declare(strict_types=1);

namespace App\Ai;

use App\Ai\Provider\ProviderClient;
use App\Ai\Provider\ProviderException;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\AiModel;

/**
 * The one way a model is called (gateway, assistant, diagnosis): checks the entitlement, calls the provider, meters the use and writes the audit event.
 * The audit event carries only model, purpose, sizes, token counts and cost, never the prompt or the answer.
 * Provider failures reach the caller as `502 ai.provider_unreachable` (a bad provider key is the operator's business, not the customer's).
 */
final readonly class Completion
{
    public function __construct(private ProviderClient $client, private Entitlements $entitlements, private Metering $metering, private Audit $audit)
    {
    }

        /** Customers learn no provider details (only "unreachable"); the operator's own use gets the precise reason. */
    private static function publicCode(AiCaller $caller, ProviderException $e): string
    {
        return $caller->isPlatform() && in_array($e->errorCode, ['ai.provider_rejected', 'ai.provider_auth_failed'], true) ? $e->errorCode : 'ai.provider_unreachable';
    }

    /**
     * @param list<array{role: string, content: string}> $messages
     * @param array<string, mixed> $options
     *
     * @return array{content: string, tokensIn: int, tokensOut: int, finish: string, costEur: float}
     *
     * @throws ProblemException
     */
    public function complete(AiCaller $caller, AiModel $model, string $purpose, array $messages, array $options = []): array
    {
        $this->allow($caller, $model, $purpose);
        try {
            $result = $this->client->chat($model->getProvider(), $model->getModelId(), $messages, $options);
        } catch (ProviderException $e) {
            $this->failed($caller, $model, $purpose, $messages, $e);
            throw new ProblemException(502, self::publicCode($caller, $e));
        }

        return $result + ['costEur' => $this->done($caller, $model, $purpose, $messages, $result)];
    }

    /**
     * @param list<array{role: string, content: string}> $messages
     * @param array<string, mixed> $options
     *
     * @return \Generator<int, array<string, mixed>> `['delta' => …]` pieces, then one `['finish' => …, 'tokensIn' => …, 'tokensOut' => …, 'costEur' => …]`
     *
     * @throws ProblemException before the first piece when the call is not allowed or the provider cannot be reached
     */
    public function stream(AiCaller $caller, AiModel $model, string $purpose, array $messages, array $options = []): \Generator
    {
        $this->allow($caller, $model, $purpose);
        $chars = 0;
        try {
            foreach ($this->client->stream($model->getProvider(), $model->getModelId(), $messages, $options) as $event) {
                if (isset($event['ping'])) {
                    yield $event;
                    continue;
                }
                if (isset($event['delta'])) {
                    $chars += mb_strlen($event['delta']);
                    yield $event;
                    continue;
                }
                yield $event + ['costEur' => $this->done($caller, $model, $purpose, $messages, $event + ['content' => str_repeat('x', $chars)])];
            }
        } catch (ProviderException $e) {
            $this->failed($caller, $model, $purpose, $messages, $e);
            throw new ProblemException(502, self::publicCode($caller, $e));
        }
    }

    /** @throws ProblemException */
    public function allow(AiCaller $caller, AiModel $model, string $purpose): void
    {
        if ($caller->assignment === null) { // the operator's own use: any enabled model
            $model->isEnabled() && $model->getProvider()->isEnabled() || throw new ProblemException(403, 'ai.model_not_assigned');

            return;
        }
        $this->entitlements->assertUsable($caller->assignment, $model, $purpose);
    }

    /**
     * @param list<array{role: string, content: string}> $messages
     * @param array<string, mixed> $result
     */
    private function done(AiCaller $caller, AiModel $model, string $purpose, array $messages, array $result): float
    {
        $cost = $this->metering->record($caller->customerId ?? AiCaller::PLATFORM, $caller->subscriptionId, $caller->assignment, $model, $purpose, $result['tokensIn'], $result['tokensOut']);
        $this->audit->recordIds($caller->actor, 'ai.request', $model->getId(), [
            'model' => $model->getSlug(), 'purpose' => $purpose, 'location' => $model->getLocation(),
            'prompt_chars' => array_sum(array_map(static fn (array $m) => mb_strlen($m['content']), $messages)), 'answer_chars' => mb_strlen((string) ($result['content'] ?? '')),
            'tokens_in' => $result['tokensIn'], 'tokens_out' => $result['tokensOut'], 'cost_eur' => round($cost, 6),
        ], $caller->customerId, $caller->subscriptionId);

        return $cost;
    }

    /** @param list<array{role: string, content: string}> $messages */
    private function failed(AiCaller $caller, AiModel $model, string $purpose, array $messages, ProviderException $e): void
    {
        $this->audit->recordIds($caller->actor, 'ai.request_failed', $model->getId(), [
            'model' => $model->getSlug(), 'purpose' => $purpose, 'error_code' => $e->errorCode,
            'prompt_chars' => array_sum(array_map(static fn (array $m) => mb_strlen($m['content']), $messages)),
        ], $caller->customerId, $caller->subscriptionId);
    }
}
