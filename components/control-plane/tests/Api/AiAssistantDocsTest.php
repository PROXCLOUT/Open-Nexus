<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Ai\Docs\DocsKnowledge;
use App\Entity\Customer;
use App\Entity\User;

/** The assistant's knowledge from the handbook: audience filter, numbered excerpts in the prompt, citations and evidence of the answer. */
final class AiAssistantDocsTest extends AiTestCase
{
    private User $owner;
    private Customer $customer;

    private function world(): void
    {
        $this->owner = $this->user('kunde@example.test');
        $this->customer = $this->customer('Shop', $this->owner);
        $model = $this->model($this->provider('ollama')['id'], 'llama3', ['displayName' => 'Llama 3']);
        $this->assign($this->customer, null, [$model['id']]);
        $this->http->reset();
    }

    private function prompt(): string
    {
        return implode("\n", array_column($this->http->body(count($this->http->requests) - 1)['messages'], 'content'));
    }

    public function testACustomerGetsCustomerDocsOnlyAndTheCitedOnesBecomeEvidence(): void
    {
        $this->world();
        $this->openAiAnswer('{"answer":"Unter Sicherheit richten Sie die erneute Bestätigung ein [D1]. Mehr [D9] und [Geheim](/docs/admin/freigaben-einrichten#x).","findings":[],"evidence":[],"suggestion":"none"}');
        $r = $this->api('POST', '/assistant/ask', $this->owner, ['question' => 'Wie lege ich einen Freigabe-Passkey an?']);
        self::assertSame(200, $this->statusCode(), json_encode($r));

        $prompt = $this->prompt();
        self::assertStringContainsString('Wissen aus der Dokumentation', $prompt);
        self::assertStringContainsString('[D1] ', $prompt);
        self::assertStringNotContainsString('/docs/admin/', $prompt);
        self::assertStringNotContainsString('Freigaben einrichten', $prompt, 'the operator page is never in a customer prompt');
        self::assertStringContainsString('Wenn die Doku es nicht beantwortet', $this->http->body()['messages'][0]['content']);

        // the answer links only chunks it was given; invented numbers and links are gone
        self::assertMatchesRegularExpression('#\[[^\]]+\]\(/docs/kunden/[a-z0-9/-]+(\#[^)]+)?\)#u', $r['answer']);
        self::assertStringNotContainsString('[D1]', $r['answer']);
        self::assertStringNotContainsString('[D9]', $r['answer']);
        self::assertStringNotContainsString('/docs/admin/', $r['answer']);
        self::assertStringContainsString('Geheim', $r['answer']);
        self::assertCount(1, $r['evidence']);
        self::assertSame('docs', $r['evidence'][0]['source']);
        self::assertStringStartsWith('/docs/kunden/', $r['evidence'][0]['link']);
        self::assertNotSame('', $r['evidence'][0]['text']);
        self::assertStringContainsString($r['evidence'][0]['link'], $r['answer']);
    }

    public function testAnOperatorGetsTheOperatorPagesAndTheDocsAreBounded(): void
    {
        $this->world();
        $operator = $this->user('betreiber@example.test', true);
        $this->openAiAnswer('Passkey anlegen: siehe Handbuch [D1].');
        $r = $this->api('POST', '/assistant/ask', $operator, ['question' => 'Wie lege ich einen Freigabe-Passkey an?']);
        self::assertSame(200, $this->statusCode(), json_encode($r));
        self::assertStringContainsString('Freigaben einrichten', $this->prompt(), 'the operator page is in the operator prompt');
        self::assertStringContainsString('(/docs/admin/freigaben-einrichten', $r['answer']);
        self::assertSame('docs', $r['evidence'][0]['source']);
        self::assertStringStartsWith('/docs/', $r['evidence'][0]['link']);

        $docs = mb_strlen(substr($this->prompt(), (int) strpos($this->prompt(), 'Wissen aus der Dokumentation')));
        self::assertLessThan(DocsKnowledge::MAX_TOTAL + 1500, $docs, 'the documentation share of the prompt is bounded');
    }

    public function testWithoutCitationThereIsNoEvidence(): void
    {
        $this->world();
        $this->openAiAnswer('Das steht nicht in der Dokumentation.');
        $r = $this->api('POST', '/assistant/ask', $this->owner, ['question' => 'Wie lege ich einen Freigabe-Passkey an?']);
        self::assertSame([], $r['evidence'], 'excerpts that were not cited are no sources');
        self::assertSame('Das steht nicht in der Dokumentation.', $r['answer']);
    }
}
