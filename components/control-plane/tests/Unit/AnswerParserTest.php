<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Ai\Assistant\AnswerParser;
use App\Ai\Assistant\StreamSplitter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Recorded bad outputs of small models (llama3.2:1b on the first real host) and what the person gets to see. */
final class AnswerParserTest extends TestCase
{
    public function testTheSchemaEchoOfTheFirstRealHostIsNotAnAnswer(): void
    {
        $p = AnswerParser::parse('{"answer": "tools", "findings": [], "evidence": [], "suggestion": "restart"|"none"}');
        self::assertTrue($p['echo']);
        self::assertSame('', $p['answer']);
    }

    /** @return iterable<string, array{string, string, bool}> raw, expected answer, echo */
    public static function outputs(): iterable
    {
        yield 'valid json' => ['{"answer":"Alles läuft.","findings":[],"evidence":[],"suggestion":"none"}', 'Alles läuft.', false];
        yield 'fenced json' => ["```json\n{\"answer\":\"Der Speicher ist voll.\",\"findings\":[{\"severity\":\"critical\",\"title\":\"OOM\",\"lines\":[1]}],\"evidence\":[1],\"suggestion\":\"restart\"}\n```", 'Der Speicher ist voll.', false];
        yield 'prose around json' => ['Hier ist die Antwort: {"answer":"Zwei Projekte.","evidence":[]} Viel Erfolg!', 'Zwei Projekte.', false];
        yield 'plain text' => ['Ich habe keine Werkzeuge, ich lese nur die Daten.', 'Ich habe keine Werkzeuge, ich lese nur die Daten.', false];
        yield 'one word that is a schema key' => ['{"answer":"findings","findings":[],"evidence":[],"suggestion":"none"}', '', true];
        yield 'empty answer' => ['{"answer":"","findings":[],"evidence":[],"suggestion":"none"}', '', true];
        yield 'placeholder' => ['{"answer":"<your answer>","findings":[],"evidence":[],"suggestion":"none"}', '', true];
        yield 'nothing' => ['   ', '', true];
        yield 'invalid json with a readable answer' => ['{"answer":"Es gibt 3 Projekte.", "findings": [,], "evidence": []', 'Es gibt 3 Projekte.', false];
        yield 'invalid json without answer' => ['{"findings": [, "evidence"', '', true];
        yield 'schema with types' => ['{"answer": string, "findings": [{"severity": "info"|"warning"|"critical", "title": string, "lines": [line numbers]}], "evidence": [line numbers], "suggestion": "restart"|"none"}', '', true];
    }

    #[DataProvider('outputs')]
    public function testLenientParsing(string $raw, string $answer, bool $echo): void
    {
        $p = AnswerParser::parse($raw);
        self::assertSame([$answer, $echo], [$p['answer'], $p['echo']]);
        self::assertStringNotContainsString('{"', $p['answer'], 'raw JSON never reaches the person');
    }

    public function testTheStructuredPartSurvivesAndIsBounded(): void
    {
        $p = AnswerParser::parse('{"answer":"x y","findings":[{"severity":"bogus","title":"T","lines":[1,"a",2]},{"title":5},"no"],"evidence":[3,"x",4],"suggestion":"restart"}');
        self::assertSame([[['severity' => 'info', 'title' => 'T', 'lines' => [1, 2]]], [3, 4], 'restart'], [$p['findings'], $p['evidence'], $p['suggestion']]);
    }

    public function testTheStreamIsSplitFromItsTrailerWithoutLeakingAMarker(): void
    {
        $s = new StreamSplitter();
        $shown = '';
        foreach (['Der Dienst ', 'ist ', 'down.', ' @', '@EVIDENCE 2, 5', "\n@@SUGGEST restart"] as $piece) {
            $shown .= $s->feed($piece);
        }
        self::assertSame('Der Dienst ist down. ', $shown);
        $f = $s->finish();
        self::assertSame(['Der Dienst ist down.', [2, 5], 'restart', false], [$f['answer'], $f['evidence'], $f['suggestion'], $f['echo']]);

        $s = new StreamSplitter();
        self::assertSame('Mail an a@b.de', $s->feed('Mail an a@') . $s->feed('b.de'), 'a single @ is text');
    }

    public function testAStreamedJsonAnswerIsNeverShownRaw(): void
    {
        $s = new StreamSplitter();
        $shown = $s->feed('{"answer": "Drei P') . $s->feed('rojekte.", "evidence": []}');
        self::assertSame('', $shown);
        self::assertSame('Drei Projekte.', $s->finish()['answer']);

        $s = new StreamSplitter();
        $s->feed('{"answer": "tools", "findings": [], "suggestion": "restart"|"none"}');
        self::assertTrue($s->finish()['echo']);
    }
}
