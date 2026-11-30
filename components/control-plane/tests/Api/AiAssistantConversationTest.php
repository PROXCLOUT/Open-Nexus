<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\AssistantConversation;
use App\Entity\Customer;
use App\Entity\User;

/** The chat tabs: private to their user (foreign id = 404 for everybody, operators included), appended on answer, limited and pruned. */
final class AiAssistantConversationTest extends AiTestCase
{
    private User $owner;
    private User $other;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('kunde@example.test');
        $this->other = $this->user('anderer@example.test');
        $this->customer = $this->customer('Shop', $this->owner);
        $this->customer('Fremd', $this->other);
        $model = $this->model($this->provider('ollama')['id'], 'llama3', ['displayName' => 'Llama 3']);
        $this->assign($this->customer, null, [$model['id']]);
        $this->assign($this->em->getRepository(Customer::class)->findOneBy(['name' => 'Fremd']), null, [$model['id']]);
        $this->http->reset();
    }

    public function testCreateListRenameAndCloseOnlyOwnTabs(): void
    {
        $a = $this->api('POST', '/assistant/conversations', $this->owner, ['title' => 'Mein Shop']);
        self::assertSame(201, $this->statusCode(), json_encode($a));
        self::assertSame(['Mein Shop', 0, []], [$a['title'], $a['turnCount'], $a['turns']]);
        $b = $this->api('POST', '/assistant/conversations', $this->owner);
        self::assertNull($b['title']);
        $this->api('POST', '/assistant/conversations', $this->other, ['title' => 'Geheim des anderen']);

        $list = $this->api('GET', '/assistant/conversations', $this->owner);
        self::assertSame([$b['id'], $a['id']], array_column($list['items'], 'id'), 'most recently created first, only mine');
        self::assertStringNotContainsString('Geheim des anderen', json_encode($list));

        $r = $this->api('PATCH', "/assistant/conversations/{$a['id']}", $this->owner, ['title' => 'Umbenannt']);
        self::assertSame('Umbenannt', $r['title']);
        $this->api('PATCH', "/assistant/conversations/{$a['id']}", $this->owner, ['title' => '']);
        self::assertSame(422, $this->statusCode());

        $this->api('DELETE', "/assistant/conversations/{$a['id']}", $this->owner);
        self::assertSame(204, $this->statusCode());
        self::assertCount(1, $this->api('GET', '/assistant/conversations', $this->owner)['items']);
    }

    public function testAForeignConversationIsAsMissingAsAnUnknownOne(): void
    {
        $mine = $this->api('POST', '/assistant/conversations', $this->owner, ['title' => 'privat'])['id'];
        $unknown = '01JZZZZZZZZZZZZZZZZZZZZZZZ';
        foreach ([$this->other, $this->operator] as $who) {
            foreach ([['GET', ''], ['PATCH', ''], ['DELETE', '']] as [$method, $suffix]) {
                $this->api($method, "/assistant/conversations/{$mine}{$suffix}", $who, $method === 'PATCH' ? ['title' => 'x'] : []);
                $foreign = [$this->statusCode(), $this->lastProblem()['code'] ?? null];
                $this->api($method, "/assistant/conversations/{$unknown}{$suffix}", $who, $method === 'PATCH' ? ['title' => 'x'] : []);
                self::assertSame([$this->statusCode(), $this->lastProblem()['code'] ?? null], $foreign, "$method: no oracle");
                self::assertSame([404, 'assistant.conversation_not_found'], $foreign);
            }
            // asking into a foreign tab is refused before anything reaches a model
            $before = count($this->http->requests);
            $this->api('POST', '/assistant/ask', $who, ['question' => 'Hallo?', 'conversationId' => $mine]);
            self::assertSame(404, $this->statusCode());
            self::assertCount($before, $this->http->requests);
        }
        self::assertSame('privat', $this->api('GET', "/assistant/conversations/{$mine}", $this->owner)['title'], 'still there after the attempts');
    }

    public function testAnAnswerIsAppendedWithItsContextAndNamesTheTab(): void
    {
        $id = $this->api('POST', '/assistant/conversations', $this->owner)['id'];
        $this->openAiAnswer('{"answer":"Zwei Projekte.","findings":[],"evidence":[],"suggestion":"none"}');
        $r = $this->api('POST', '/assistant/ask', $this->owner, ['question' => 'Wie viele Projekte? token=sekret999', 'conversationId' => $id, 'mentions' => [['type' => 'project', 'id' => '01JZZZZZZZZZZZZZZZZZZZZZZZ', 'label' => 'Mein Shop']]]);
        self::assertSame(200, $this->statusCode(), json_encode($r));
        $c = $this->api('GET', "/assistant/conversations/{$id}", $this->owner);
        self::assertSame(1, $c['turnCount']);
        self::assertSame('Zwei Projekte.', $c['turns'][0]['answer']['answer']);
        self::assertSame([['type' => 'project', 'id' => '01JZZZZZZZZZZZZZZZZZZZZZZZ', 'label' => 'Mein Shop']], $c['turns'][0]['mentions']);
        self::assertStringNotContainsString('sekret999', json_encode($c), 'the stored question is scrubbed like the one the model got');
        self::assertStringStartsWith('Wie viele Projekte?', $c['title'], 'an unnamed tab is named after the first question');

        // a second answer: history grows, a renamed tab keeps its name
        $this->api('PATCH', "/assistant/conversations/{$id}", $this->owner, ['title' => 'Mein Name']);
        $this->openAiAnswer('Noch eine.');
        $this->api('POST', '/assistant/ask', $this->owner, ['question' => 'Und jetzt?', 'conversationId' => $id]);
        $c = $this->api('GET', "/assistant/conversations/{$id}", $this->owner);
        self::assertSame([2, 'Mein Name', ['Wie viele Projekte? token=[redacted]', 'Und jetzt?']], [$c['turnCount'], $c['title'], array_column($c['turns'], 'question')]);
    }

    public function testTenAtMostAndOldOnesAreGone(): void
    {
        $first = $this->api('POST', '/assistant/conversations', $this->owner)['id'];
        for ($i = 1; $i < AssistantConversation::MAX_PER_USER; ++$i) {
            $this->api('POST', '/assistant/conversations', $this->owner);
            self::assertSame(201, $this->statusCode());
        }
        $this->api('POST', '/assistant/conversations', $this->owner);
        self::assertSame(409, $this->statusCode());
        self::assertSame('assistant.conversation_limit', $this->lastProblem()['code']);
        $this->api('POST', '/assistant/conversations', $this->other);
        self::assertSame(201, $this->statusCode(), 'the limit is per person');

        // 30 days without a message: gone (also frees a place)
        $this->em->getConnection()->executeStatement('UPDATE assistant_conversations SET updated_at = ? WHERE id = ?', [(new \DateTimeImmutable('-31 days'))->format('Y-m-d H:i:s'), $first]);
        $ids = array_column($this->api('GET', '/assistant/conversations', $this->owner)['items'], 'id');
        self::assertNotContains($first, $ids);
        self::assertCount(9, $ids);
    }

    public function testTheStreamAppendsToo(): void
    {
        $id = $this->api('POST', '/assistant/conversations', $this->owner)['id'];
        $this->http->reset();
        $chunks = array_map(static fn (string $t) => 'data: '.json_encode(['choices' => [['delta' => ['content' => $t]]]])."\n\n", ['Hallo ', 'da.']);
        $chunks[] = 'data: '.json_encode(['choices' => [['delta' => [], 'finish_reason' => 'stop']]])."\n\n";
        $chunks[] = 'data: '.json_encode(['choices' => [], 'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 3]])."\n\n";
        $chunks[] = "data: [DONE]\n\n";
        $this->http->sse($chunks);
        $this->api('POST', '/assistant/ask/stream', $this->owner, ['question' => 'Hallo?', 'conversationId' => $id]);
        self::assertSame(200, $this->statusCode());
        self::assertStringContainsString('"type":"done"', (string) $this->client->getInternalResponse()->getContent());
        $c = $this->api('GET', "/assistant/conversations/{$id}", $this->owner);
        self::assertSame(['Hallo?'], array_column($c['turns'], 'question'));
        $this->api('POST', '/assistant/ask/stream', $this->other, ['question' => 'Hallo?', 'conversationId' => $id]);
        self::assertSame(404, $this->statusCode());
    }
}
