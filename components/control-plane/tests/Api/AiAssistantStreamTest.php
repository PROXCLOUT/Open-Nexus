<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Customer;
use App\Entity\Environment;
use App\Entity\User;

/** The streamed assistant (`POST /assistant/ask/stream`), the @-mentions and the robust answers (a schema echo is never shown). */
final class AiAssistantStreamTest extends AiTestCase
{
    private User $owner;
    private Customer $customer;
    private Environment $environment;
    private string $serviceId;

    private function world(string $providerType = 'ollama'): void
    {
        $this->owner = $this->user('kunde@example.test');
        $this->customer = $this->customer('Shop', $this->owner);
        $this->environment = $this->environment($this->customer, 'shop');
        $job = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $this->serviceId = $job['resource']['id'];
        $model = $this->model($this->provider($providerType)['id'], 'llama3', ['displayName' => 'Llama 3']);
        $this->assign($this->customer, null, [$model['id']]);
        $this->http->reset();
    }

    private function prompt(int $index = 0): string
    {
        return implode("\n", array_column($this->http->body($index)['messages'], 'content'));
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<array<string, mixed>> the events of the stream
     */
    private function stream(array $body, ?User $as = null): array
    {
        $this->api('POST', '/assistant/ask/stream', $as ?? $this->owner, $body);
        if ($this->statusCode() !== 200) {
            return [];
        }
        $content = (string) $this->client->getInternalResponse()->getContent();
        self::assertStringContainsString('text/event-stream', (string) $this->client->getInternalResponse()->getHeader('Content-Type'));
        $events = [];
        foreach (explode("\n\n", trim($content)) as $block) {
            self::assertStringStartsWith('data: ', $block);
            $events[] = json_decode(substr($block, 6), true, flags: JSON_THROW_ON_ERROR);
        }

        return $events;
    }

    /** @param list<string> $texts */
    private function sseOf(array $texts, int $in = 20, int $out = 9): void
    {
        $chunks = array_map(static fn (string $t) => 'data: '.json_encode(['choices' => [['delta' => ['content' => $t]]]])."\n\n", $texts);
        $chunks[] = 'data: '.json_encode(['choices' => [['delta' => [], 'finish_reason' => 'stop']]])."\n\n";
        $chunks[] = 'data: '.json_encode(['choices' => [], 'usage' => ['prompt_tokens' => $in, 'completion_tokens' => $out]])."\n\n";
        $chunks[] = "data: [DONE]\n\n";
        $this->http->sse($chunks);
    }

    public function testTheAnswerStreamsPieceByPieceAndTheStructuredPartComesLast(): void
    {
        $this->world();
        $this->nexusd->logLines = [['time' => '2026-01-01T00:00:00Z', 'stream' => 'stdout', 'text' => 'FATAL: Out of memory'], ['time' => '2026-01-01T00:00:01Z', 'stream' => 'stdout', 'text' => 'killed']];
        $this->sseOf(['Der Dienst ', 'hat keinen ', "Speicher mehr.\n@", '@EVIDENCE 1', "\n@@SUGGEST restart"]);
        $events = $this->stream(['question' => 'Warum ist der Service langsam?', 'context' => ['serviceId' => $this->serviceId]]);

        $types = array_column($events, 'type');
        self::assertSame('done', end($types));
        self::assertSame('Der Dienst hat keinen Speicher mehr.', rtrim(implode('', array_column(array_filter($events, static fn ($e) => $e['type'] === 'delta'), 'text'))));
        self::assertGreaterThan(1, count(array_filter($types, static fn ($t) => $t === 'delta')), 'more than one piece');
        $answer = end($events)['answer'];
        self::assertSame('Der Dienst hat keinen Speicher mehr.', $answer['answer']);
        self::assertSame('FATAL: Out of memory', $answer['evidence'][0]['text']);
        self::assertSame('restartService', $answer['plan']['call']['operationId']);
        self::assertSame(['Llama 3', 'local', 20, 9], [$answer['model']['displayName'], $answer['model']['location'], $answer['usage']['tokensIn'], $answer['usage']['tokensOut']]);
        self::assertTrue($this->http->body()['stream']);
        self::assertArrayNotHasKey('response_format', $this->http->body(), 'the stream is plain text, no JSON mode');
        self::assertSame(1, $this->api('GET', '/ai/usage', $this->owner)['totals']['requests'], 'metered once');
    }

    public function testRefusalsComeBeforeTheStreamAsOrdinaryProblems(): void
    {
        $this->world();
        $stranger = $this->user('fremd@example.test');
        $this->customer('Fremd', $stranger);
        $this->stream(['question' => 'Zeig', 'context' => ['serviceId' => $this->serviceId]], $stranger);
        self::assertSame(404, $this->statusCode());
        $this->stream(['question' => 'x', 'mentions' => [['type' => 'cat', 'id' => 'a']]]);
        $this->assertProblem(422, 'validation.failed');
        self::assertSame([], $this->http->requests, 'nothing was asked');
    }

    public function testAProviderErrorIsTheRealErrorEventNotAGenericOne(): void
    {
        $this->world();
        $this->http->json('boom', 500);
        $this->http->json('boom', 500);
        $events = $this->stream(['question' => 'Hallo?']);
        $last = end($events);
        self::assertSame(['error', 502, 'ai.provider_unreachable'], [$last['type'], $last['status'], $last['code']]);
        self::assertNotContains('done', array_column($events, 'type'));
    }

    public function testAProviderThatCannotStreamFallsBackToOneOrdinaryCall(): void
    {
        $this->world();
        $this->http->json('not an event stream', 500); // the stream attempt fails before the first word …
        $this->openAiAnswer("Zwei Projekte.\n@@EVIDENCE"); // … the ordinary call works
        $events = $this->stream(['question' => 'Wie viele Projekte gibt es?']);
        self::assertSame(['delta', 'done'], array_values(array_unique(array_filter(array_column($events, 'type'), static fn ($t) => $t !== 'ping'))));
        self::assertSame('Zwei Projekte.', end($events)['answer']['answer']);
        self::assertFalse($this->http->body(1)['stream']);
    }

    public function testASchemaEchoIsAskedAgainInPlainTextAndNeverShown(): void
    {
        $this->world();
        $this->openAiAnswer('{"answer": "tools", "findings": [], "evidence": [], "suggestion": "restart"|"none"}');
        $this->openAiAnswer('Ich lese nur die Daten, die ich bekomme, und habe keine Werkzeuge.');
        $r = $this->api('POST', '/assistant/ask', $this->owner, ['question' => 'was für tools hast du?']);
        self::assertSame(200, $this->statusCode(), json_encode($r));
        self::assertSame('Ich lese nur die Daten, die ich bekomme, und habe keine Werkzeuge.', $r['answer']);
        self::assertSame(['json_object'], [$this->http->body(0)['response_format']['type']], 'structured output requested where the provider knows it');
        self::assertArrayNotHasKey('response_format', $this->http->body(1));
        self::assertStringContainsString('you have no tools', $this->prompt(0));
        self::assertStringContainsString('"answer":"The service ran out of memory', $this->prompt(0), 'a concrete example, not just the schema');
        self::assertSame([22, 14], [$r['usage']['tokensIn'], $r['usage']['tokensOut']], 'tokens of both calls are counted');
    }

    public function testAFencedJsonAndPlainTextBothReachThePerson(): void
    {
        $this->world();
        $this->openAiAnswer("```json\n{\"answer\":\"Alles ruhig.\",\"findings\":[],\"evidence\":[],\"suggestion\":\"none\"}\n```");
        self::assertSame('Alles ruhig.', $this->api('POST', '/assistant/ask', $this->owner, ['question' => 'Lage?'])['answer']);
        $this->openAiAnswer('Es gibt ein Projekt.');
        self::assertSame('Es gibt ein Projekt.', $this->api('POST', '/assistant/ask', $this->owner, ['question' => 'Wie viele?'])['answer']);
    }

    public function testTheGenericCompatibleProviderGetsNoResponseFormat(): void
    {
        $this->world('openai-compatible');
        $this->openAiAnswer('{"answer":"ok","findings":[],"evidence":[],"suggestion":"none"}');
        $this->api('POST', '/assistant/ask', $this->owner, ['question' => 'x']);
        self::assertArrayNotHasKey('response_format', $this->http->body());
    }

    public function testMentionsAddOnlyWhatThePersonMayRead(): void
    {
        $this->world();
        $other = $this->user('fremd@example.test');
        $otherCustomer = $this->customer('Fremd', $other);
        $foreignEnv = $this->environment($otherCustomer, 'geheim');
        $foreignProject = $foreignEnv->getProject();
        $this->openAiAnswer('{"answer":"ok","findings":[],"evidence":[],"suggestion":"none"}');
        $this->api('POST', '/assistant/ask', $this->owner, ['question' => 'Was läuft hier?', 'mentions' => [
            ['type' => 'project', 'id' => $this->environment->getProject()->getId()],
            ['type' => 'environment', 'id' => $foreignEnv->getId()],
            ['type' => 'project', 'id' => $foreignProject->getId()],
            ['type' => 'service', 'id' => '01ZZZZZZZZZZZZZZZZZZZZZZZZ'],
        ]]);
        self::assertSame(200, $this->statusCode());
        $prompt = $this->prompt();
        self::assertStringContainsString('Project shop', $prompt);
        self::assertStringContainsString('Environment production of project shop', $prompt);
        self::assertStringNotContainsString('geheim', $prompt, 'a foreign id is ignored, its data never reaches the model');
        self::assertStringNotContainsString('Fremd', $prompt);

        // a service and a database mention; a plain service is no database
        $this->openAiAnswer('{"answer":"ok","findings":[],"evidence":[],"suggestion":"none"}');
        $this->api('POST', '/assistant/ask', $this->owner, ['question' => 'x', 'mentions' => [['type' => 'service', 'id' => $this->serviceId], ['type' => 'database', 'id' => $this->serviceId]]]);
        $prompt = $this->prompt(1);
        self::assertStringContainsString('Service: web (kind website', $prompt);
        self::assertStringNotContainsString('This service is a database', $prompt);
        self::assertStringNotContainsString('Authorization', $prompt);
    }

    public function testTheOverviewIsScopedToTheCaller(): void
    {
        $this->world();
        $other = $this->user('fremd@example.test');
        $this->environment($this->customer('Fremd', $other), 'geheim');
        $this->openAiAnswer('Ein Projekt.');
        $this->api('POST', '/assistant/ask', $this->owner, ['question' => 'Wie viele Projekte gibt es?']);
        $prompt = $this->prompt();
        self::assertStringContainsString('Your projects: 1', $prompt);
        self::assertStringNotContainsString('geheim', $prompt);
    }
}
