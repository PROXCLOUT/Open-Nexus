<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Ai\Runtime\AiRuntime;
use App\Ai\Runtime\FakeAiRuntimeDriver;
use App\Entity\AuditEvent;
use App\Entity\Customer;
use App\Entity\Subscription;
use App\Entity\User;
use App\System\Settings\SettingsEngine;
use App\Tests\ApiTestCase;
use App\Tests\Support\FakeAiHttp;
use App\Tests\Support\FakeHostResolver;

/** Helpers of the KI tests: providers answer from `FakeAiHttp` (never the network), hosts resolve through `FakeHostResolver` (never DNS). */
abstract class AiTestCase extends ApiTestCase
{
    protected FakeAiHttp $http;
    protected FakeHostResolver $dns;
    protected User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->http = static::getContainer()->get(FakeAiHttp::class);
        $this->http->reset();
        $this->dns = static::getContainer()->get(FakeHostResolver::class);
        $this->operator = $this->user('operator@example.test', operator: true);
        // Local Ollama ops need settings.ai.enabled + a ready runtime (Fake driver in tests).
        $settings = static::getContainer()->get(SettingsEngine::class);
        $settings->patch('ai', (int) $settings->read('ai')['version'], ['enabled' => true]);
        static::getContainer()->get(FakeAiRuntimeDriver::class)->markInstalled();
        static::getContainer()->get(AiRuntime::class)->setStatus('ready', null, FakeAiRuntimeDriver::ADDRESS);
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    protected function provider(string $type = 'openai-compatible', array $extra = []): array
    {
        $body = $extra + match ($type) {
            'anthropic' => ['type' => 'anthropic', 'name' => 'Claude', 'location' => 'external', 'apiKey' => 'sk-ant-secret'],
            'openai' => ['type' => 'openai', 'name' => 'OpenAI', 'location' => 'external', 'apiKey' => 'sk-openai-secret'],
            'ollama' => ['type' => 'ollama', 'name' => 'Lokal', 'location' => 'local'],
            default => ['type' => 'openai-compatible', 'name' => 'Büro-GPU', 'baseUrl' => 'https://llm.example.com/v1', 'location' => 'external', 'apiKey' => 'sk-compat-secret'],
        };
        $provider = $this->api('POST', '/system/ai/providers', $this->operator, $body + ['enabled' => true]);
        self::assertSame(201, $this->statusCode(), json_encode($provider));

        return $provider;
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    protected function model(string $providerId, string $modelId = 'gpt-test', array $extra = []): array
    {
        $model = $this->api('POST', '/system/ai/models', $this->operator, $extra + ['providerId' => $providerId, 'modelId' => $modelId, 'displayName' => $modelId, 'capabilities' => ['chat', 'logs']]);
        self::assertSame(201, $this->statusCode(), json_encode($model));

        return $model;
    }

    /**
     * @param list<string>         $modelIds
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    protected function assign(Customer $customer, ?Subscription $subscription, array $modelIds, array $extra = []): array
    {
        $assignment = $this->api('POST', "/customers/{$customer->getId()}/ai-assignments", $this->operator, $extra + [
            'subscriptionId' => $subscription?->getId(), 'modelIds' => $modelIds, 'defaultModelId' => $modelIds[0], 'purposes' => ['assistant', 'api'], 'monthlyTokenQuota' => null,
        ]);
        self::assertSame(201, $this->statusCode(), json_encode($assignment));

        return $assignment;
    }

    /** @return array<string, mixed> */
    protected function consent(Subscription $subscription, User $as, string ...$providerIds): array
    {
        return $this->api('POST', "/subscriptions/{$subscription->getId()}/ai/consent", $as, ['providerIds' => array_values($providerIds)]);
    }

    /** An OpenAI style answer */
    protected function openAiAnswer(string $content, int $in = 11, int $out = 7): void
    {
        $this->http->json(['choices' => [['message' => ['role' => 'assistant', 'content' => $content], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => $in, 'completion_tokens' => $out]]);
    }

    /** Everything the audit chain holds, as one string (to prove what is not in it) */
    protected function auditDump(): string
    {
        return implode("\n", array_map(static fn (AuditEvent $e) => $e->getBody(), $this->em->getRepository(AuditEvent::class)->findAll()));
    }
}
