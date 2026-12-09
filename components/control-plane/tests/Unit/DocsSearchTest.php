<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Ai\Docs\DocsIndex;
use App\Ai\Docs\DocsKnowledge;
use App\Ai\Docs\DocsSearch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Indexing, audience filter, scoring and citations of the assistant's documentation knowledge (the real handbook of this repository). */
final class DocsSearchTest extends TestCase
{
    private static string $cache;
    private static DocsIndex $index;

    public static function setUpBeforeClass(): void
    {
        self::$cache = sys_get_temp_dir().'/nexus-docs-test-'.bin2hex(random_bytes(4));
        self::$index = new DocsIndex(dirname(__DIR__, 4).'/docs', dirname(__DIR__, 2), self::$cache);
    }

    public static function tearDownAfterClass(): void
    {
        array_map('unlink', glob(self::$cache.'/*') ?: []);
        @rmdir(self::$cache);
    }

    public function testTheHandbookIsChunkedByHeadingWithAudiencePageAndAnchor(): void
    {
        $chunks = self::$index->rebuild();
        self::assertFileExists(self::$cache.'/nexus-docs-index.json');
        self::assertGreaterThan(300, count($chunks));
        $audiences = array_keys(array_count_values(array_column($chunks, 'audience')));
        sort($audiences);
        self::assertSame(['admin', 'betrieb', 'entwickler', 'kunden'], $audiences);
        foreach ($chunks as $c) {
            self::assertLessThanOrEqual(DocsIndex::MAX_CHARS, mb_strlen($c['text']), $c['id']);
            self::assertNotSame('', trim($c['text']));
            self::assertSame($c['audience'], str_starts_with($c['page'], 'kunden/') ? 'kunden' : $c['audience']);
            self::assertNotSame('index', $c['page'], 'the generated overview is no knowledge');
        }
        // the anchor is the slug the docs build gives the heading
        $umgebung = array_values(array_filter($chunks, static fn (array $c) => $c['page'] === 'kunden/umgebung-zuruecksetzen-loeschen' && $c['heading'] === 'Schritt für Schritt'));
        self::assertCount(1, $umgebung);
        self::assertSame('schritt-für-schritt', $umgebung[0]['anchor']);
        // the file is what a second process reads (no rebuild)
        self::assertCount(count($chunks), (new DocsIndex(dirname(__DIR__, 4).'/nonexistent', dirname(__DIR__, 2), self::$cache))->chunks());
    }

    public function testChunkingKeepsSectionsAndSplitsLongOnes(): void
    {
        $long = "# Seite\n\nEinleitung.\n\n## Lang\n\n".implode("\n\n", array_fill(0, 40, str_repeat('Wort ', 40)))."\n\n## Kurz\n\nnur eine Zeile\n\n## Kurz\n\nnoch eine\n";
        $chunks = self::$index->chunk('kunden/seite', 'kunden', $long);
        self::assertSame('Seite', $chunks[0]['title']);
        foreach ($chunks as $c) {
            self::assertLessThanOrEqual(DocsIndex::MAX_CHARS, mb_strlen($c['text']));
        }
        self::assertGreaterThan(1, count(array_filter($chunks, static fn (array $c) => $c['anchor'] === 'lang')), 'a long section is cut at blank lines');
        $last = $chunks[count($chunks) - 1];
        self::assertStringContainsString('noch eine', $last['text']);
        self::assertStringContainsString('nur eine Zeile', $last['text'], 'tiny sections are merged, not lost');
    }

    /** @return iterable<string, array{string, string}> question, page of the best chunk (operator) */
    public static function questions(): iterable
    {
        yield 'passkey' => ['Wie lege ich einen Freigabe-Passkey an?', 'admin/freigaben-einrichten'];
        yield 'reset environment' => ['Wie setze ich eine Umgebung zurück?', 'kunden/umgebung-zuruecksetzen-loeschen'];
    }

    #[DataProvider('questions')]
    public function testTheRelevantChunkComesFirst(string $question, string $page): void
    {
        $hits = (new DocsSearch(self::$index))->search($question, 'all');
        self::assertNotSame([], $hits);
        self::assertContains($page, array_column(array_column(array_slice($hits, 0, 2), 'chunk'), 'page'), json_encode(array_map(static fn (array $h) => [$h['chunk']['id'], $h['score']], $hits)));
        self::assertLessThanOrEqual(4, count($hits));
    }

    public function testACustomerNeverGetsOperatorOrDeveloperChunks(): void
    {
        $search = new DocsSearch(self::$index);
        foreach (['Wie lege ich einen Freigabe-Passkey an?', 'Wie richte ich Stripe ein?', 'Wie öffne ich als Betreiber das Kunden-Terminal als root?', 'Wie installiere ich OpenNexus und richte den Server ein?', 'Wie funktioniert die Architektur von nexusd?'] as $question) {
            foreach ($search->search($question, 'kunden', 10, 0.0) as $hit) {
                self::assertSame('kunden', $hit['chunk']['audience'], $question.' -> '.$hit['chunk']['id']);
                self::assertStringNotContainsString('admin/', $hit['chunk']['page']);
                self::assertStringNotContainsString('contracts/', $hit['chunk']['page']);
            }
        }
        $operator = array_column(array_column($search->search('Wie öffne ich als Betreiber das Kunden-Terminal als root?', 'all'), 'chunk'), 'audience');
        self::assertContains('admin', $operator);
    }

    public function testNoMatchNoChunks(): void
    {
        self::assertSame([], (new DocsSearch(self::$index))->search('xyzzy qwertz plugh', 'all'));
        self::assertSame([], (new DocsSearch(self::$index))->search('wie ist das?', 'all'), 'only stop words');
    }

    public function testThePromptShareIsBoundedAndNumbered(): void
    {
        $docs = (new DocsKnowledge(new DocsSearch(self::$index)))->lookup('Wie funktioniert die Datensicherung und Wiederherstellung einer Umgebung?', true);
        self::assertNotSame([], $docs);
        self::assertLessThanOrEqual(DocsKnowledge::MAX_CHUNKS, count($docs));
        self::assertLessThanOrEqual(DocsKnowledge::MAX_TOTAL + 20, array_sum(array_map(static fn (array $d) => mb_strlen($d['text']), $docs)));
        foreach ($docs as $i => $d) {
            self::assertSame('D'.($i + 1), $d['ref']);
            self::assertLessThanOrEqual(DocsKnowledge::MAX_EXCERPT + 2, mb_strlen($d['text']));
            self::assertMatchesRegularExpression('#^/docs/[a-z0-9/-]+(\#.+)?$#u', $d['link']);
        }
    }

    public function testOnlyGivenChunksCanBeCited(): void
    {
        $docs = [
            ['ref' => 'D1', 'label' => 'Sicherheit › Passkey', 'link' => '/docs/kunden/sicherheit#passkey', 'text' => '…'],
            ['ref' => 'D2', 'label' => 'FAQ', 'link' => '/docs/faq', 'text' => '…'],
        ];
        [$text, $evidence] = DocsKnowledge::cite('Legen Sie ihn an [D1]. Mehr dazu [D7] und [Erfunden](/docs/admin/geheim#x) sowie [Selbst](/docs/faq).', $docs);
        self::assertSame('Legen Sie ihn an [Sicherheit › Passkey](/docs/kunden/sicherheit#passkey). Mehr dazu  und Erfunden sowie [FAQ](/docs/faq).', $text);
        self::assertSame([
            ['source' => 'docs', 'time' => null, 'text' => 'Sicherheit › Passkey', 'link' => '/docs/kunden/sicherheit#passkey'],
            ['source' => 'docs', 'time' => null, 'text' => 'FAQ', 'link' => '/docs/faq'],
        ], $evidence);
        self::assertSame(['Nichts zitiert.', []], DocsKnowledge::cite('Nichts zitiert.', $docs));
    }
}
