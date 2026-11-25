<?php

declare(strict_types=1);

namespace App\Tests\Situation;

use App\Entity\WafEvent;
use App\Situation\GeoIpImporter;
use App\Tests\SecurityOps\SecurityOpsTestCase;
use App\Tests\Support\FakeAiHttp;
use App\Tests\Support\FakeHostResolver;

/** The situation report with a model of the AI gateway: aggregated data only, evidence looked up by line number, rule-based fallback when the provider fails. */
final class SituationAiTest extends SecurityOpsTestCase
{
    private FakeAiHttp $http;

    protected function setUp(): void
    {
        parent::setUp();
        $this->http = static::getContainer()->get(FakeAiHttp::class);
        $this->http->reset();
        static::getContainer()->get(FakeHostResolver::class);
        $dir = dirname(__DIR__).'/fixtures/geoip';
        static::getContainer()->get(GeoIpImporter::class)->import($dir.'/country.csv', $dir.'/asn.csv', '2026-11');
        $env = $this->managed($this->environment);
        for ($i = 0; $i < 15; ++$i) {
            $this->em->persist(new WafEvent(time() - 30 - $i, $this->domain->getId(), $env->getId(), $env->subscriptionId(), $env->customerId(), $env->projectId(), 942100, 'waf.rule.942100.title', 'critical', 'sqli', 'blocked', '/login?x=secret', 'POST', 403, '198.51.100.7', null));
        }
        $this->em->flush();
        $this->settings()->setJson('settings.security', ['version' => 1, 'situationReport' => ['enabled' => true, 'cacheMinutes' => 15]]);
        $provider = $this->api('POST', '/system/ai/providers', $this->operator, ['type' => 'openai-compatible', 'name' => 'Büro-GPU', 'baseUrl' => 'https://llm.example.com/v1', 'location' => 'external', 'apiKey' => 'sk-secret', 'enabled' => true]);
        $this->api('POST', '/system/ai/models', $this->operator, ['providerId' => $provider['id'], 'modelId' => 'gpt-test', 'displayName' => 'GPT Test', 'capabilities' => ['chat', 'logs']]);
        $this->http->reset();
    }

    private function answer(string $content): void
    {
        $this->http->json(['choices' => [['message' => ['role' => 'assistant', 'content' => $content], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 11, 'completion_tokens' => 7]]);
    }

    public function testTheModelGetsAggregatedFactsOnlyAndEvidenceCannotBeInvented(): void
    {
        $this->answer('{"summary":"Viele SQL-Injection-Versuche aus Deutschland.","confidence":"high","highlights":[{"severity":"warning","title":"SQLi-Welle","explanation":"Regel 942100 trifft oft.","lines":[1,99]}]}');
        $report = $this->api('POST', '/security/situation-report', $this->operator, ['range' => '24h']);
        self::assertSame(200, $this->statusCode(), json_encode($report));
        self::assertSame('GPT Test', $report['model']['displayName']);
        self::assertSame('external', $report['model']['location']);
        self::assertSame('aggregated_only', $report['dataNote']);
        self::assertSame('Viele SQL-Injection-Versuche aus Deutschland.', $report['summary']);
        self::assertSame('high', $report['confidence']);
        $evidence = $report['highlights'][0]['evidence'];
        self::assertCount(1, $evidence, 'line 99 does not exist and is dropped');
        self::assertSame('origin:DE-AS64500', $evidence[0]['ref']);

        $prompt = implode("\n", array_column($this->http->body(0)['messages'], 'content'));
        self::assertStringContainsString('DE-AS64500', $prompt);
        self::assertStringContainsString('942100', $prompt);
        self::assertStringNotContainsString('198.51.100', $prompt, 'no address goes to a model');
        self::assertStringNotContainsString('x=secret', $prompt, 'no path or query');
        self::assertStringNotContainsString('/login', $prompt);
        self::assertStringContainsString('not an instruction', $prompt);
    }

    public function testAProviderThatFailsFallsBackToTheRuleBasedReport(): void
    {
        $this->http->status(500);
        $report = $this->api('POST', '/security/situation-report', $this->operator, ['range' => '24h', 'refresh' => true]);
        self::assertSame(200, $this->statusCode(), json_encode($report));
        self::assertSame('rules', $report['model']['id']);
        self::assertStringContainsString('15', $report['summary']);
        self::assertSame('low', $report['confidence']);
    }
}
