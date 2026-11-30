<?php

declare(strict_types=1);

namespace App\Ai\Docs;

/**
 * Lexical retrieval over the docs chunks: BM25 over German/English/French/Spanish tokens, no external service. Tokens are lower-cased, folded
 * (umlauts, accents), cut by a light suffix stripper and, for compound words ("Umgebung zurücksetzen" vs "zurückgesetzt"), matched by substring
 * at a lower weight. Title and heading count more than the body. The audience filter is applied BEFORE scoring: a customer never sees (and
 * cannot influence the ranking with) operator chunks.
 */
final class DocsSearch
{
    private const K1 = 1.4;
    private const B = 0.75;
    private const STOP = [
        // de
        'der', 'die', 'das', 'den', 'dem', 'des', 'ein', 'eine', 'einen', 'einem', 'einer', 'und', 'oder', 'aber', 'ich', 'du', 'wir', 'sie', 'er', 'es', 'mein', 'meine', 'meinen',
        'ist', 'sind', 'war', 'wird', 'werden', 'wurde', 'hat', 'haben', 'kann', 'kannst', 'koennen', 'muss', 'mus', 'soll', 'wie', 'was', 'wo', 'wer', 'wann', 'warum', 'wieso',
        'welche', 'welcher', 'welches', 'mit', 'von', 'vom', 'zu', 'zum', 'zur', 'fur', 'auf', 'aus', 'bei', 'nach', 'in', 'im', 'an', 'am', 'um', 'als', 'auch', 'nicht', 'kein', 'keine',
        'dass', 'wenn', 'dann', 'noch', 'nur', 'mich', 'mir', 'dir', 'uns', 'ihr', 'ihre', 'man', 'bitte', 'gibt', 'dies', 'diese', 'dieser', 'dieses', 'sich', 'so', 'da', 'hier', 'ab', 'bis',
        // en
        'the', 'a', 'an', 'and', 'or', 'but', 'i', 'you', 'we', 'they', 'it', 'my', 'is', 'are', 'was', 'be', 'been', 'has', 'have', 'can', 'could', 'should', 'would', 'how', 'what', 'where',
        'who', 'when', 'why', 'which', 'with', 'of', 'to', 'for', 'on', 'at', 'by', 'from', 'this', 'that', 'do', 'does', 'not', 'no', 'there', 'please', 'me',
        // fr / es (few, the common ones)
        'le', 'la', 'les', 'un', 'une', 'des', 'et', 'ou', 'je', 'mon', 'ma', 'est', 'sont', 'comment', 'que', 'qui', 'quoi', 'pour', 'dans', 'sur', 'avec', 'du', 'de', 'au', 'aux',
        'el', 'los', 'las', 'una', 'unos', 'y', 'o', 'yo', 'mi', 'es', 'son', 'como', 'que', 'para', 'por', 'con', 'en', 'del', 'al', 'se',
    ];
    private const SUFFIXES = ['ungen', 'ung', 'lich', 'keit', 'heit', 'ern', 'ten', 'tes', 'te', 'en', 'er', 'es', 'em', 'st', 'e', 'n', 's', 't'];

    /** @var array<string, array{n: int, avg: float, df: array<string, int>, docs: list<array{tf: array<string, float>, len: float}>, vocab: list<string>}> */
    private static array $cache = [];

    public function __construct(private readonly DocsIndex $index)
    {
    }

    /**
     * @param 'kunden'|'all' $audience customers: only `kunden`; operators: everything
     *
     * @return list<array{chunk: array<string, string>, score: float}> best first, at most `$limit`; only chunks that reach `$relative` of the best score
     */
    public function search(string $query, string $audience, int $limit = 4, float $relative = 0.35): array
    {
        $terms = array_values(array_unique(self::tokens($query)));
        if ($terms === []) {
            return [];
        }
        $chunks = array_values(array_filter($this->index->chunks(), static fn (array $c) => $audience === 'all' || $c['audience'] === 'kunden'));
        if ($chunks === []) {
            return [];
        }
        $stats = $this->stats($audience, $chunks);
        $weights = [];
        foreach ($terms as $term) {
            $weights[$term] = ['exact' => [$term => 1.0]];
            if (mb_strlen($term) >= 5) {
                foreach ($stats['vocab'] as $word) {
                    if ($word !== $term && mb_strlen($word) >= 4 && (str_contains($word, $term) || (mb_strlen($word) >= 5 && str_contains($term, $word)))) {
                        $weights[$term]['exact'][$word] = 0.5;
                    }
                }
            }
        }
        $hits = [];
        foreach ($stats['docs'] as $i => $doc) {
            $score = 0.0;
            $matched = 0;
            foreach ($weights as $variants) {
                $best = 0.0;
                foreach ($variants['exact'] as $word => $w) {
                    $tf = $doc['tf'][$word] ?? 0.0;
                    if ($tf <= 0.0) {
                        continue;
                    }
                    $df = $stats['df'][$word] ?? 0;
                    $idf = log(1 + ($stats['n'] - $df + 0.5) / ($df + 0.5));
                    $best = max($best, $w * $idf * ($tf * (self::K1 + 1)) / ($tf + self::K1 * (1 - self::B + self::B * $doc['len'] / max(1.0, $stats['avg']))));
                }
                $best > 0.0 && ++$matched;
                $score += $best;
            }
            // chunks that match more of the question's words beat chunks that match one word often
            // at least half of the question's words must be found, else a data question ("how many projects?") drags in unrelated pages
            $score > 0.0 && $matched >= (int) ceil(count($terms) / 2) && $hits[] = ['i' => $i, 'score' => $score * (0.6 + 0.4 * $matched / count($terms))];
        }
        usort($hits, static fn (array $a, array $b) => $b['score'] <=> $a['score'] ?: $a['i'] <=> $b['i']);
        if ($hits === []) {
            return [];
        }
        $top = $hits[0]['score'];
        $out = [];
        foreach ($hits as $h) {
            if (count($out) >= $limit || $h['score'] < $top * $relative) {
                break;
            }
            $out[] = ['chunk' => $chunks[$h['i']], 'score' => round($h['score'], 4)];
        }

        return $out;
    }

    /**
     * @param list<array<string, string>> $chunks
     *
     * @return array{n: int, avg: float, df: array<string, int>, docs: list<array{tf: array<string, float>, len: float}>, vocab: list<string>}
     */
    private function stats(string $audience, array $chunks): array
    {
        $key = $audience.'|'.count($chunks).'|'.md5(($chunks[0]['id'] ?? '').($chunks[count($chunks) - 1]['id'] ?? '').strlen(implode('', array_column($chunks, 'text'))));
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }
        $docs = [];
        $df = [];
        $total = 0.0;
        foreach ($chunks as $c) {
            $tf = [];
            $len = 0.0;
            // title and heading weigh more than the body
            foreach ([[$c['title'], 3.0], [$c['heading'], 3.0], [$c['text'], 1.0]] as [$text, $w]) {
                foreach (self::tokens($text) as $t) {
                    $tf[$t] = ($tf[$t] ?? 0.0) + $w;
                    $len += $w;
                }
            }
            foreach (array_keys($tf) as $t) {
                $df[$t] = ($df[$t] ?? 0) + 1;
            }
            $docs[] = ['tf' => $tf, 'len' => $len];
            $total += $len;
        }

        return self::$cache[$key] = ['n' => count($docs), 'avg' => $total / count($docs), 'df' => $df, 'docs' => $docs, 'vocab' => array_map('strval', array_keys($df))];
    }

    /** @return list<string> */
    public static function tokens(string $text): array
    {
        $text = mb_strtolower($text);
        $text = strtr($text, ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'â' => 'a', 'á' => 'a', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ô' => 'o', 'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ç' => 'c', 'ñ' => 'n']);
        preg_match_all('/[\p{L}\p{N}]+/u', $text, $m);
        $out = [];
        foreach ($m[0] as $word) {
            // "Freigabe-Passkey" is two words; "passkey", "api" stay
            if (in_array($word, self::STOP, true) || mb_strlen($word) < 2) {
                continue;
            }
            $out[] = self::stem($word);
        }

        return $out;
    }

    private static function stem(string $word): string
    {
        if (mb_strlen($word) < 5 || ctype_digit($word)) {
            return $word;
        }
        foreach (self::SUFFIXES as $suffix) {
            if (str_ends_with($word, $suffix) && mb_strlen($word) - strlen($suffix) >= 4) {
                return substr($word, 0, -strlen($suffix));
            }
        }

        return $word;
    }
}
