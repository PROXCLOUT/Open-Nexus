<?php

declare(strict_types=1);

namespace App\Ai;

use App\Api\ProblemException;
use App\Entity\AiKey;
use App\Entity\Subscription;
use App\Api\Op;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The customer-facing KI gateway `/ai/v1/*` (outside `/api/v1`, Bearer = KI key `nxai_…`): an OpenAI-compatible subset. It checks key, assignment, purpose `api`,
 * consent and quota, meters the tokens and forwards to the provider; callers never see provider keys. Errors use the OpenAI format `{error: {message, type, code}}`.
 */
final class GatewayController
{
    private const UNSUPPORTED = ['tools', 'functions', 'tool_choice', 'function_call', 'response_format', 'logprobs', 'audio', 'modalities'];
    private const MESSAGES = 200;
    private const MAX_CHARS = 600_000;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Entitlements $entitlements,
        private readonly Completion $completion,
        private readonly RateLimiterFactoryInterface $aiGatewayLimiter,
    ) {
    }

    #[Op('GET', '/ai/v1/models', 'gatewayListModels', 'ai-key')]
    public function models(Request $request): Response
    {
        try {
            [, $caller] = $this->authenticate($request);
            $data = [];
            foreach ($this->entitlements->models($caller->assignment) as $model) {
                $model->isEnabled() && $model->getProvider()->isEnabled() && $data[] = ['id' => $model->getSlug(), 'object' => 'model', 'created' => $model->getCreatedAt()->getTimestamp(), 'owned_by' => $model->getProvider()->getName()];
            }

            return new JsonResponse(['object' => 'list', 'data' => $data]);
        } catch (ProblemException $e) {
            return $this->error($e);
        }
    }

    #[Op('POST', '/ai/v1/chat/completions', 'gatewayChatCompletions', 'ai-key')]
    public function chat(Request $request): Response
    {
        try {
            [, $caller] = $this->authenticate($request);
            $body = json_decode($request->getContent(), true);
            is_array($body) && !array_is_list($body) || throw new ProblemException(400, 'ai.invalid_request');
            foreach (self::UNSUPPORTED as $field) {
                array_key_exists($field, $body) && $body[$field] !== null && throw new ProblemException(400, 'ai.unsupported_parameter');
            }
            ($body['n'] ?? 1) === 1 || throw new ProblemException(400, 'ai.unsupported_parameter');
            $slug = $body['model'] ?? null;
            is_string($slug) || throw new ProblemException(400, 'ai.invalid_request');
            $messages = $this->messages($body['messages'] ?? null);
            $options = $this->options($body);
            $model = $this->entitlements->modelBySlug($caller->assignment, $slug) ?? throw new ProblemException(403, 'ai.model_not_assigned');
            $stream = ($body['stream'] ?? false) === true;
            $id = 'chatcmpl-'.bin2hex(random_bytes(12));
            $created = time();

            if (!$stream) {
                $r = $this->completion->complete($caller, $model, 'api', $messages, $options);

                return new JsonResponse([
                    'id' => $id, 'object' => 'chat.completion', 'created' => $created, 'model' => $slug,
                    'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $r['content']], 'finish_reason' => $r['finish']]],
                    'usage' => ['prompt_tokens' => $r['tokensIn'], 'completion_tokens' => $r['tokensOut'], 'total_tokens' => $r['tokensIn'] + $r['tokensOut']],
                ]);
            }
            $events = $this->completion->stream($caller, $model, 'api', $messages, $options);
            $events->current(); // runs the checks and connects to the provider: errors surface here, before the first byte is sent

            return new StreamedResponse(function () use ($events, $id, $created, $slug): void {
                $chunk = static fn (array $delta, ?string $finish = null, ?array $usage = null) => 'data: '.json_encode(['id' => $id, 'object' => 'chat.completion.chunk', 'created' => $created, 'model' => $slug, 'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]]] + ($usage === null ? [] : ['usage' => $usage]), JSON_UNESCAPED_UNICODE)."\n\n";
                echo $chunk(['role' => 'assistant']);
                try {
                    for (; $events->valid(); $events->next()) {
                        $event = $events->current();
                        if (isset($event['ping'])) {
                            echo ": keep-alive\n\n";
                        } elseif (isset($event['delta'])) {
                            echo $chunk(['content' => $event['delta']]);
                        } else {
                            echo $chunk([], $event['finish'], ['prompt_tokens' => $event['tokensIn'], 'completion_tokens' => $event['tokensOut'], 'total_tokens' => $event['tokensIn'] + $event['tokensOut']]);
                        }
                        @ob_flush();
                        flush();
                    }
                } catch (ProblemException $e) {
                    echo 'data: '.json_encode($this->errorBody($e))."\n\n";
                }
                echo "data: [DONE]\n\n";
            }, 200, ['Content-Type' => 'text/event-stream', 'Cache-Control' => 'no-cache', 'X-Accel-Buffering' => 'no']);
        } catch (ProblemException $e) {
            return $this->error($e);
        }
    }

    /**
     * @return array{AiKey, AiCaller}
     *
     * @throws ProblemException
     */
    private function authenticate(Request $request): array
    {
        $header = (string) $request->headers->get('Authorization');
        $raw = str_starts_with($header, 'Bearer ') ? trim(substr($header, 7)) : '';
        $key = str_starts_with($raw, AiKey::PREFIX) ? $this->em->getRepository(AiKey::class)->findOneBy(['keyHash' => hash('sha256', $raw)]) : null;
        $key !== null && $key->isUsable() || throw new ProblemException(401, 'ai.invalid_api_key');
        $this->aiGatewayLimiter->create($key->getId())->consume()->isAccepted() || throw new ProblemException(429, 'ai.rate_limited');
        $subscription = $this->em->find(Subscription::class, (string) $key->subscriptionId());
        $assignment = $subscription === null || !$subscription->isActive() ? null : $this->entitlements->effective($key->customerId(), $key->subscriptionId());
        $assignment !== null && in_array('api', $assignment->getPurposes(), true) || throw new ProblemException(403, $assignment === null ? 'ai.model_not_assigned' : 'ai.purpose_not_allowed');
        $key->touch();
        $this->em->flush();

        return [$key, new AiCaller($key->customerId(), $key->subscriptionId(), $assignment, 'agent:ai-key-'.$key->getId())];
    }

    /** @return list<array{role: string, content: string}> */
    private function messages(mixed $raw): array
    {
        is_array($raw) && array_is_list($raw) && $raw !== [] && count($raw) <= self::MESSAGES || throw new ProblemException(400, 'ai.invalid_request');
        $out = [];
        $chars = 0;
        foreach ($raw as $m) {
            is_array($m) && in_array($m['role'] ?? null, ['system', 'user', 'assistant'], true) || throw new ProblemException(400, 'ai.invalid_request');
            is_string($m['content'] ?? null) || throw new ProblemException(400, 'ai.unsupported_parameter'); // images and content parts are not supported
            $chars += mb_strlen($m['content']);
            $out[] = ['role' => $m['role'], 'content' => $m['content']];
        }
        $chars <= self::MAX_CHARS || throw new ProblemException(400, 'ai.invalid_request');

        return $out;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function options(array $body): array
    {
        $o = [];
        foreach (['temperature' => [0, 2], 'top_p' => [0, 1]] as $key => [$min, $max]) {
            if (isset($body[$key])) {
                (is_int($body[$key]) || is_float($body[$key])) && $body[$key] >= $min && $body[$key] <= $max || throw new ProblemException(400, 'ai.invalid_request');
                $o[$key] = $body[$key];
            }
        }
        if (isset($body['max_tokens'])) {
            is_int($body['max_tokens']) && $body['max_tokens'] >= 1 || throw new ProblemException(400, 'ai.invalid_request');
            $o['max_tokens'] = min($body['max_tokens'], 32768);
        }
        if (isset($body['stop'])) {
            $stop = is_string($body['stop']) ? [$body['stop']] : $body['stop'];
            is_array($stop) && count($stop) <= 4 && $stop === array_filter($stop, 'is_string') || throw new ProblemException(400, 'ai.invalid_request');
            $o['stop'] = array_values($stop);
        }

        return $o;
    }

    private function error(ProblemException $e): JsonResponse
    {
        return new JsonResponse($this->errorBody($e), $e->status);
    }

    /** @return array{error: array{message: string, type: string, code: string}} */
    private function errorBody(ProblemException $e): array
    {
        $code = str_starts_with($e->errorCode, 'ai.') ? substr($e->errorCode, 3) : $e->errorCode;
        $type = match (true) {
            $e->status === 401 => 'authentication_error',
            $e->status === 429 => 'rate_limit_error',
            $e->status >= 500 => 'api_error',
            default => 'invalid_request_error',
        };

        return ['error' => ['message' => str_replace('_', ' ', ucfirst($code)).'.', 'type' => $type, 'code' => $code]];
    }
}
