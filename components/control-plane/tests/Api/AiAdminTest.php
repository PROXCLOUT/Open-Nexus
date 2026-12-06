<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Ai\Runtime\FakeAiRuntimeDriver;
use App\Entity\AiProvider;

final class AiAdminTest extends AiTestCase
{
    public function testProviderKeyIsWriteOnlyAndEncrypted(): void
    {
        $created = $this->provider();
        self::assertArrayNotHasKey('apiKey', $created);
        self::assertTrue($created['apiKeySet']);
        self::assertSame('https://llm.example.com/v1', $created['baseUrl']);

        $stored = $this->em->getRepository(AiProvider::class)->find($created['id'])->getApiKey();
        self::assertNotSame('sk-compat-secret', $stored);
        self::assertStringNotContainsString('sk-compat', $stored);
        self::assertStringNotContainsString('sk-compat', json_encode($this->api('GET', '/system/ai/providers', $this->operator)));

        $updated = $this->api('PATCH', "/system/ai/providers/{$created['id']}", $this->operator, ['name' => 'Büro-GPU 2']);
        self::assertSame('Büro-GPU 2', $updated['name']);
        self::assertTrue($updated['apiKeySet'], 'a missing apiKey stays unchanged');
        $this->api('PATCH', "/system/ai/providers/{$created['id']}", $this->operator, ['type' => 'openai']);
        $this->assertProblem(422, 'validation.failed');
    }

    public function testProviderUrlsAreVettedAgainstSsrf(): void
    {
        $post = fn (string $url) => $this->api('POST', '/system/ai/providers', $this->operator, ['type' => 'openai-compatible', 'name' => 'X'.md5($url), 'baseUrl' => $url, 'location' => 'external']);
        $this->dns->map['internal.example'] = ['10.1.2.3'];
        $this->dns->map['rebind.example'] = ['93.184.216.34', '127.0.0.1'];
        foreach (['https://10.0.0.5/v1', 'https://127.0.0.1/v1', 'https://169.254.169.254/latest', 'https://[::1]/v1', 'http://llm.example.com/v1', 'https://user:pw@llm.example.com/v1', 'https://internal.example/v1', 'https://rebind.example/v1', 'https://unresolvable.example/v1', 'ftp://llm.example.com', 'http://127.0.0.1:9999', 'http://127.0.0.1:11434'] as $url) {
            $post($url);
            $this->assertProblem(422, 'ai.provider_url_forbidden', $url);
        }
        $post('https://llm.example.com/v1/');
        self::assertSame(201, $this->statusCode());
        self::assertSame('https://llm.example.com/v1', $this->lastProblem()['baseUrl']);
        $post('http://10.77.0.4:11434'); // an internal address that nobody allowed (WireGuard is gone, ADR-0029)
        $this->assertProblem(422, 'ai.provider_url_forbidden');
        $post('http://10.77.0.8:11434'); // the AI cell p-ai (address from nexusd)
        self::assertSame(201, $this->statusCode());

        $this->api('POST', '/system/ai/providers', $this->operator, ['type' => 'openai-compatible', 'name' => 'NoUrl', 'location' => 'external']);
        $this->assertProblem(422, 'validation.failed');
    }

    public function testTypeRulesAndPermissions(): void
    {
        $customer = $this->user('kunde@example.test');
        $this->customer('Shop', $customer);
        $this->api('POST', '/system/ai/providers', $this->operator, ['type' => 'anthropic', 'name' => 'Anth', 'location' => 'local', 'apiKey' => 'k']);
        $this->assertProblem(422, 'ai.location_invalid');
        $this->api('POST', '/system/ai/providers', $this->operator, ['type' => 'ollama', 'name' => 'Oll', 'location' => 'external']);
        $this->assertProblem(422, 'ai.location_invalid');
        $this->api('POST', '/system/ai/providers', $this->operator, ['type' => 'openai', 'name' => 'Open2', 'location' => 'external']);
        $this->assertProblem(422, 'validation.failed');
        $ollama = $this->provider('ollama');
        self::assertNull($ollama['baseUrl']);
        self::assertSame('local', $ollama['location']);
        $this->api('POST', '/system/ai/providers', $this->operator, ['type' => 'ollama', 'name' => 'Lokal', 'location' => 'local']);
        $this->assertProblem(409, 'ai.provider_exists');

        $this->api('GET', '/system/ai/providers', $customer);
        self::assertSame(403, $this->statusCode());
        $this->api('POST', '/system/ai/providers', $customer, ['type' => 'ollama', 'name' => 'Evil', 'location' => 'local']);
        self::assertSame(403, $this->statusCode());
    }

    public function testCheckListsModelsAndEnablesTheProviderOnFirstSuccess(): void
    {
        $p = $this->provider('openai-compatible', ['enabled' => false]);
        self::assertFalse($p['enabled']);
        $this->http->json(['data' => [['id' => 'llama-3'], ['id' => 'qwen']]]);
        $check = $this->api('POST', "/system/ai/providers/{$p['id']}/check", $this->operator);
        self::assertTrue($check['ok']);
        self::assertSame(['llama-3', 'qwen'], $check['models']);
        self::assertSame('https://llm.example.com/v1/models', $this->http->requests[0]['url']);
        self::assertStringContainsString('Bearer sk-compat-secret', json_encode($this->http->requests[0]['options']['headers']));
        self::assertSame(0, $this->http->requests[0]['options']['max_redirects']);
        $shown = $this->api('GET', "/system/ai/providers/{$p['id']}", $this->operator);
        self::assertSame(['ok', true], [$shown['status'], $shown['enabled']]);
        self::assertStringNotContainsString('sk-compat', json_encode($shown));

        $this->http->status(401);
        $bad = $this->api('POST', "/system/ai/providers/{$p['id']}/check", $this->operator);
        self::assertSame(['auth_failed', false, 'ai.provider_auth_failed'], [$bad['status'], $bad['ok'], $bad['error']['code']]);
        $this->http->status(500);
        self::assertSame('unreachable', $this->api('POST', "/system/ai/providers/{$p['id']}/check", $this->operator)['status']);
        self::assertSame('ai.provider_unreachable', $this->api('GET', "/system/ai/providers/{$p['id']}", $this->operator)['lastError']);
        $notes = array_column($this->items('/notifications', $this->operator), 'key');
        self::assertContains('ai.provider_unreachable', $notes);
    }

    public function testAnthropicAndOllamaAreChecked(): void
    {
        $a = $this->provider('anthropic');
        $this->http->json(['data' => [['id' => 'claude-opus-5-5']]]);
        self::assertSame(['claude-opus-5-5'], $this->api('POST', "/system/ai/providers/{$a['id']}/check", $this->operator)['models']);
        self::assertSame('https://api.anthropic.com/v1/models?limit=100', $this->http->requests[0]['url']);
        self::assertStringContainsString('x-api-key: sk-ant-secret', json_encode($this->http->requests[0]['options']['headers']));

        $o = $this->provider('ollama');
        $this->http->json(['models' => [['name' => 'llama3.2:3b']]]);
        self::assertSame(['llama3.2:3b'], $this->api('POST', "/system/ai/providers/{$o['id']}/check", $this->operator)['models']);
        self::assertSame('http://10.77.0.8:11434/api/tags', $this->http->requests[1]['url']);
    }

    public function testModelsAreRegisteredWithPricesAndProtectedWhileAssigned(): void
    {
        $p = $this->provider();
        $m = $this->model($p['id'], 'GPT-Test', ['priceInPerMTok' => 3, 'priceOutPerMTok' => 15.5]);
        self::assertEquals(['gpt-test', 'external', 3, 15.5], [$m['slug'], $m['location'], $m['priceInPerMTok'], $m['priceOutPerMTok']]);
        $this->api('POST', '/system/ai/models', $this->operator, ['providerId' => $p['id'], 'modelId' => 'other', 'slug' => 'gpt-test', 'displayName' => 'o', 'capabilities' => ['chat']]);
        $this->assertProblem(409, 'ai.model_exists');
        $this->api('POST', '/system/ai/models', $this->operator, ['providerId' => $p['id'], 'modelId' => 'x', 'displayName' => 'x', 'capabilities' => ['telepathy']]);
        $this->assertProblem(422, 'validation.failed');
        $this->api('POST', '/system/ai/models', $this->operator, ['providerId' => 'nope', 'modelId' => 'x', 'displayName' => 'x', 'capabilities' => ['chat']]);
        $this->assertProblem(404, 'aiprovider.not_found');

        $off = $this->api('PATCH', "/system/ai/models/{$m['id']}", $this->operator, ['enabled' => false, 'priceInPerMTok' => null]);
        self::assertEquals([false, null, 15.5], [$off['enabled'], $off['priceInPerMTok'], $off['priceOutPerMTok']]);
        self::assertCount(1, $this->items('/system/ai/models?capability=logs&location=external&q=gpt', $this->operator));
        self::assertCount(0, $this->items('/system/ai/models?capability=embeddings', $this->operator));

        $customer = $this->customer('Shop', $this->user('kunde@example.test'));
        $this->assign($customer, null, [$m['id']]);
        self::assertSame(1, $this->api('GET', "/system/ai/models/{$m['id']}", $this->operator)['assignments']);
        $this->api('DELETE', "/system/ai/models/{$m['id']}", $this->operator);
        $this->assertProblem(409, 'ai.model_assigned');
        $this->api('DELETE', "/system/ai/providers/{$p['id']}", $this->operator, ['confirm' => true]);
        $this->assertProblem(409, 'ai.model_assigned');
    }

    public function testDeletingAProviderIsPlanThenConfirmAndRemovesItsModels(): void
    {
        $p = $this->provider();
        $m = $this->model($p['id']);
        $plan = $this->api('DELETE', "/system/ai/providers/{$p['id']}", $this->operator);
        self::assertSame('ai.provider.delete', $plan['action']);
        self::assertSame(['plan.delete_ai_provider', 'plan.delete_ai_models'], array_column($plan['steps'], 'key'));
        self::assertSame(200, $this->statusCode());
        $this->api('DELETE', "/system/ai/providers/{$p['id']}", $this->operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        $this->api('GET', "/system/ai/providers/{$p['id']}", $this->operator);
        self::assertSame(404, $this->statusCode());
        $this->api('GET', "/system/ai/models/{$m['id']}", $this->operator);
        self::assertSame(404, $this->statusCode());
    }

    public function testOllamaPullRegistersTheModelAndPurgeRemovesIt(): void
    {
        $o = $this->provider('ollama');
        $driver = static::getContainer()->get(FakeAiRuntimeDriver::class);
        $job = $this->api('POST', "/system/ai/providers/{$o['id']}/pull", $this->operator, ['model' => 'llama3.2:3b']);
        self::assertSame(202, $this->statusCode());
        self::assertSame('ai.model_pull', $job['type']);
        // the local runtime is p-ai: the pull goes through nexusd (the driver), not over HTTP to Ollama
        self::assertContains('pull:llama3.2:3b', $driver->calls);
        self::assertSame([], $this->http->requests);
        $models = $this->items('/system/ai/models', $this->operator);
        self::assertSame(['llama3.2:3b', 'llama3.2:3b', ['chat'], 'local'], [$models[0]['modelId'], $models[0]['slug'], $models[0]['capabilities'], $models[0]['location']]);

        $this->api('POST', "/system/ai/providers/{$o['id']}/pull", $this->operator, ['model' => '../../etc']);
        self::assertSame(422, $this->statusCode());
        $other = $this->provider('openai-compatible', ['name' => 'Other']);
        $this->api('POST', "/system/ai/providers/{$other['id']}/pull", $this->operator, ['model' => 'x']);
        $this->assertProblem(422, 'ai.provider_not_ollama');

        $this->api('POST', "/system/ai/models/{$models[0]['id']}/purge", $this->operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertContains('delete:llama3.2:3b', $driver->calls);
        self::assertSame([], $this->http->requests);
        self::assertSame([], $this->items('/system/ai/models', $this->operator));
    }
}
