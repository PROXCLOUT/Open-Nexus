<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\AiKey;
use App\Entity\Customer;
use App\Entity\Subscription;
use App\Entity\User;

final class AiGatewayTest extends AiTestCase
{
    private User $owner;
    private Customer $customer;
    private Subscription $sub;
    /** @var array<string, mixed> */
    private array $provider;
    /** @var array<string, mixed> */
    private array $model;
    /** @var array<string, mixed> */
    private array $assignment;
    private string $key;

    /** @param array<string, mixed> $assignment */
    private function world(array $assignment = [], bool $consent = true, string $type = 'openai-compatible'): void
    {
        $this->owner = $this->user('kunde@example.test');
        $this->customer = $this->customer('Shop', $this->owner);
        $this->sub = $this->subscription($this->customer, 'shop');
        $this->provider = $this->provider($type);
        $this->model = $this->model($this->provider['id'], 'remote-model', ['slug' => 'gpt-test', 'priceInPerMTok' => 1, 'priceOutPerMTok' => 2]);
        $this->assignment = $this->assign($this->customer, null, [$this->model['id']], $assignment);
        $consent && $this->consent($this->sub, $this->owner, $this->provider['id']);
        $this->key = $this->api('POST', "/subscriptions/{$this->sub->getId()}/ai/keys", $this->owner, ['name' => 'app'])['key'];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function chat(array $body, ?string $key = null): array
    {
        return $this->rawApi('POST', '/ai/v1/chat/completions', $body, ['HTTP_AUTHORIZATION' => 'Bearer '.($key ?? $this->key)]);
    }

    public function testKeysAuthenticateTheGatewayAndListTheAssignedModels(): void
    {
        $this->world();
        $list = $this->rawApi('GET', '/ai/v1/models', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->key]);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['list', ['gpt-test'], ['model'], 'Büro-GPU'], [$list['object'], array_column($list['data'], 'id'), array_column($list['data'], 'object'), $list['data'][0]['owned_by']]);

        foreach ([null, 'Bearer nope', 'Bearer nxai_'.str_repeat('a', 43), 'Bearer '.$this->owner->getEmail()] as $header) {
            $r = $this->rawApi('GET', '/ai/v1/models', server: $header === null ? [] : ['HTTP_AUTHORIZATION' => $header]);
            self::assertSame(401, $this->statusCode());
            self::assertSame(['invalid_api_key', 'authentication_error'], [$r['error']['code'], $r['error']['type']]);
        }
        // a session token is not a KI key
        $this->rawApi('GET', '/ai/v1/models', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->login($this->owner)]);
        self::assertSame(401, $this->statusCode());

        $id = $this->items("/subscriptions/{$this->sub->getId()}/ai/keys", $this->owner)[0]['id'];
        $this->api('DELETE', "/subscriptions/{$this->sub->getId()}/ai/keys/{$id}", $this->owner, ['confirm' => true]);
        $this->rawApi('GET', '/ai/v1/models', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->key]);
        self::assertSame(401, $this->statusCode());
    }

    public function testChatIsForwardedMeteredAndAuditedWithoutContent(): void
    {
        $this->world();
        $this->openAiAnswer('Geheime Antwort 4711', 11, 7);
        $r = $this->chat(['model' => 'gpt-test', 'messages' => [['role' => 'system', 'content' => 'Sei knapp'], ['role' => 'user', 'content' => 'Frage mit Marker 9f3c']], 'temperature' => 0.5, 'max_tokens' => 50]);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['chat.completion', 'gpt-test', 'assistant', 'Geheime Antwort 4711', 'stop', 11, 7, 18], [$r['object'], $r['model'], $r['choices'][0]['message']['role'], $r['choices'][0]['message']['content'], $r['choices'][0]['finish_reason'], $r['usage']['prompt_tokens'], $r['usage']['completion_tokens'], $r['usage']['total_tokens']]);

        $sent = $this->http->requests[0];
        self::assertSame('https://llm.example.com/v1/chat/completions', $sent['url']);
        self::assertSame(['remote-model', 0.5, 50], [$this->http->body()['model'], $this->http->body()['temperature'], $this->http->body()['max_tokens']]);
        $headers = json_encode($sent['options']['headers']);
        self::assertStringContainsString('Bearer sk-compat-secret', $headers);
        self::assertStringNotContainsString($this->key, $headers, 'the provider never sees the customer key');
        self::assertStringNotContainsString($this->key, json_encode($r));

        $usage = $this->api('GET', '/ai/usage', $this->owner);
        self::assertSame([1, 11, 7, 'api'], [$usage['totals']['requests'], $usage['totals']['tokensIn'], $usage['totals']['tokensOut'], $usage['items'][0]['purpose']]);
        self::assertEqualsWithDelta(0.000025, $usage['totals']['costEur'], 0.0000001);
        self::assertSame($this->sub->getId(), $usage['items'][0]['subscriptionId']);

        $audit = $this->auditDump();
        self::assertStringContainsString('"action":"ai.request"', $audit);
        self::assertStringContainsString('gpt-test', $audit);
        foreach (['Marker 9f3c', 'Geheime Antwort', 'Sei knapp', $this->key, 'sk-compat'] as $secret) {
            self::assertStringNotContainsString($secret, $audit);
        }
        $keys = $this->items("/subscriptions/{$this->sub->getId()}/ai/keys", $this->owner);
        self::assertNotNull($keys[0]['lastUsedAt']);
    }

    public function testRefusals(): void
    {
        $this->world(consent: false);
        $ask = ['model' => 'gpt-test', 'messages' => [['role' => 'user', 'content' => 'hi']]];
        $r = $this->chat($ask);
        self::assertSame([403, 'consent_required'], [$this->statusCode(), $r['error']['code']]);
        self::assertCount(0, $this->http->requests, 'nothing leaves the server without consent');
        $this->consent($this->sub, $this->owner, $this->provider['id']);

        self::assertSame('model_not_assigned', $this->chat(['model' => 'other'] + $ask)['error']['code']);
        foreach ([['tools' => [['type' => 'function']]], ['functions' => []], ['n' => 2], ['messages' => [['role' => 'user', 'content' => [['type' => 'image_url']]]]]] as $extra) {
            $r = $this->chat($extra + $ask);
            self::assertSame([400, 'unsupported_parameter'], [$this->statusCode(), $r['error']['code']], json_encode($extra));
        }
        foreach ([['messages' => []], ['messages' => [['role' => 'robot', 'content' => 'x']]], ['model' => 5], ['temperature' => 9]] as $extra) {
            self::assertSame('invalid_request', $this->chat($extra + $ask)['error']['code']);
            self::assertSame(400, $this->statusCode());
        }
        self::assertCount(0, $this->http->requests);

        // an assignment without the purpose api, and a removed assignment, stop the key
        $path = "/customers/{$this->customer->getId()}/ai-assignments/{$this->assignment['id']}";
        $this->api('PUT', $path, $this->operator, ['modelIds' => [$this->model['id']], 'defaultModelId' => $this->model['id'], 'purposes' => ['assistant']]);
        self::assertSame('purpose_not_allowed', $this->chat($ask)['error']['code']);
        $this->api('DELETE', $path, $this->operator, ['confirm' => true]);
        self::assertSame('model_not_assigned', $this->chat($ask)['error']['code']);
        self::assertSame(403, $this->statusCode());
    }

    public function testQuotaIsEnforcedAndAnnounced(): void
    {
        $this->world(['monthlyTokenQuota' => 30]);
        $ask = ['model' => 'gpt-test', 'messages' => [['role' => 'user', 'content' => 'hi']]];
        $this->openAiAnswer('a', 11, 7);
        $this->chat($ask);
        self::assertSame(200, $this->statusCode());
        $this->openAiAnswer('b', 11, 7);
        $this->chat($ask);
        self::assertSame(200, $this->statusCode(), '18 of 30 used: the next call may still run and cross the line');
        self::assertSame(36, $this->api('GET', "/subscriptions/{$this->sub->getId()}/ai", $this->owner)['usage']['tokensIn'] + $this->api('GET', "/subscriptions/{$this->sub->getId()}/ai", $this->owner)['usage']['tokensOut']);
        self::assertSame(0, $this->api('GET', "/subscriptions/{$this->sub->getId()}/ai", $this->owner)['usage']['quotaRemaining']);

        $before = count($this->http->requests);
        $r = $this->chat($ask);
        self::assertSame([429, 'quota_exceeded', 'rate_limit_error'], [$this->statusCode(), $r['error']['code'], $r['error']['type']]);
        self::assertCount($before, $this->http->requests);
        self::assertContains('subscription.ai_quota_exceeded', array_column($this->items('/notifications', $this->owner), 'key'));

        // the same quota stops the assistant (panel) as well
        $this->api('POST', '/assistant/ask', $this->owner, ['question' => 'x', 'context' => ['subscriptionId' => $this->sub->getId()]]);
        $this->assertProblem(429, 'ai.quota_exceeded');
    }

    public function testStreamingAnswersAsServerSentEventsAndMeters(): void
    {
        $this->world();
        $this->http->sse([
            'data: {"choices":[{"delta":{"role":"assistant","content":""}}]}'."\n\n",
            'data: {"choices":[{"delta":{"content":"Hel"}}]}'."\n\ndata: {\"choices\":[{\"delta\":{\"con",
            'tent":"lo"}}]}'."\n\n",
            'data: {"choices":[{"delta":{},"finish_reason":"stop"}]}'."\n\n",
            'data: {"choices":[],"usage":{"prompt_tokens":5,"completion_tokens":2}}'."\n\n",
            "data: [DONE]\n\n",
        ]);
        $this->client->request('POST', '/ai/v1/chat/completions', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->key, 'CONTENT_TYPE' => 'application/json'], content: json_encode(['model' => 'gpt-test', 'stream' => true, 'messages' => [['role' => 'user', 'content' => 'hi']]]));
        $response = $this->client->getInternalResponse();
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('text/event-stream', (string) $response->getHeader('Content-Type'));
        $lines = array_values(array_filter(explode("\n", $response->getContent()), static fn (string $l) => $l !== ''));
        self::assertSame('data: [DONE]', end($lines));
        $chunks = array_map(static fn (string $l) => json_decode(substr($l, 6), true), array_slice($lines, 0, -1));
        self::assertSame('assistant', $chunks[0]['choices'][0]['delta']['role']);
        self::assertSame('Hello', implode('', array_map(static fn (array $c) => $c['choices'][0]['delta']['content'] ?? '', $chunks)));
        $last = end($chunks);
        self::assertSame(['stop', 5, 2, 'chat.completion.chunk'], [$last['choices'][0]['finish_reason'], $last['usage']['prompt_tokens'], $last['usage']['completion_tokens'], $last['object']]);
        self::assertTrue($this->http->body()['stream']);

        $usage = $this->api('GET', '/ai/usage', $this->owner)['totals'];
        self::assertSame([1, 5, 2], [$usage['requests'], $usage['tokensIn'], $usage['tokensOut']]);
    }

    public function testProviderFailuresAreBadGatewayWithoutProviderDetails(): void
    {
        $this->world();
        $this->http->json('{"error":"internal key sk-compat-secret leaked"}', 500);
        $r = $this->chat(['model' => 'gpt-test', 'messages' => [['role' => 'user', 'content' => 'hi']]]);
        self::assertSame([502, 'provider_unreachable', 'api_error'], [$this->statusCode(), $r['error']['code'], $r['error']['type']]);
        self::assertStringNotContainsString('sk-compat', json_encode($r));
        $this->http->status(401); // a bad provider key is the operator's problem, not the customer's
        self::assertSame('provider_unreachable', $this->chat(['model' => 'gpt-test', 'messages' => [['role' => 'user', 'content' => 'hi']]])['error']['code']);
        self::assertStringContainsString('ai.request_failed', $this->auditDump());
        self::assertSame(0, $this->api('GET', '/ai/usage', $this->owner)['totals']['requests'], 'failed calls are not metered');
    }

    public function testAnthropicIsReachedThroughTheMessagesApi(): void
    {
        $this->world(type: 'anthropic');
        $this->http->json(['content' => [['type' => 'text', 'text' => 'Hallo '], ['type' => 'text', 'text' => 'Welt']], 'usage' => ['input_tokens' => 9, 'output_tokens' => 3], 'stop_reason' => 'max_tokens']);
        $r = $this->chat(['model' => 'gpt-test', 'messages' => [['role' => 'system', 'content' => 'Sei nett'], ['role' => 'user', 'content' => 'hi']], 'stop' => 'ENDE', 'max_tokens' => 100]);
        self::assertSame(['Hallo Welt', 'length', 12], [$r['choices'][0]['message']['content'], $r['choices'][0]['finish_reason'], $r['usage']['total_tokens']]);
        self::assertSame('https://api.anthropic.com/v1/messages', $this->http->requests[0]['url']);
        $headers = json_encode($this->http->requests[0]['options']['headers']);
        self::assertStringContainsString('x-api-key: sk-ant-secret', $headers);
        self::assertStringContainsString('anthropic-version', $headers);
        $body = $this->http->body();
        self::assertSame(['remote-model', 'Sei nett', [['role' => 'user', 'content' => 'hi']], ['ENDE'], 100], [$body['model'], $body['system'], $body['messages'], $body['stop_sequences'], $body['max_tokens']]);
    }

    public function testAnthropicStreamIsTranslatedToChunks(): void
    {
        $this->world(type: 'anthropic');
        $this->http->sse([
            "event: message_start\ndata: {\"type\":\"message_start\",\"message\":{\"usage\":{\"input_tokens\":8}}}\n\n",
            "event: content_block_delta\ndata: {\"type\":\"content_block_delta\",\"delta\":{\"type\":\"text_delta\",\"text\":\"Hi\"}}\n\n",
            "event: message_delta\ndata: {\"type\":\"message_delta\",\"delta\":{\"stop_reason\":\"end_turn\"},\"usage\":{\"output_tokens\":4}}\n\n",
        ]);
        $this->client->request('POST', '/ai/v1/chat/completions', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->key, 'CONTENT_TYPE' => 'application/json'], content: json_encode(['model' => 'gpt-test', 'stream' => true, 'messages' => [['role' => 'user', 'content' => 'hi']]]));
        $content = $this->client->getInternalResponse()->getContent();
        self::assertStringContainsString('"content":"Hi"', $content);
        self::assertStringContainsString('"completion_tokens":4', $content);
        self::assertStringEndsWith("data: [DONE]\n\n", $content);
        self::assertSame(1, $this->api('GET', '/ai/usage', $this->owner)['totals']['requests']);
    }

    public function testASuspendedSubscriptionStopsItsKeys(): void
    {
        $this->world();
        $this->managed($this->sub)->setStatus('suspended');
        $this->em->flush();
        $this->rawApi('GET', '/ai/v1/models', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->key]);
        self::assertSame(403, $this->statusCode());
        self::assertSame(1, $this->em->getRepository(AiKey::class)->count([]));
    }
}
