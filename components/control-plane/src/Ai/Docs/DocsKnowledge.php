<?php

declare(strict_types=1);

namespace App\Ai\Docs;

/**
 * What the assistant may take from the documentation for one question: the best few chunks for the person's audience (customers: `kunden` only;
 * operators: everything), bounded so that small local models are not drowned, and the citation rules: an answer may only point at chunks it was
 * given. `[D1]` markers and `[text](/docs/...)` links in the answer are rewritten to the real link of the chunk or removed.
 */
final readonly class DocsKnowledge
{
    public const MAX_CHUNKS = 4;
    /** characters of one excerpt in the prompt (about 350 tokens) */
    public const MAX_EXCERPT = 1400;
    /** characters of all excerpts together (about 1200 tokens) */
    public const MAX_TOTAL = 4800;

    public function __construct(private DocsSearch $search)
    {
    }

    /** @return list<array{ref: string, label: string, link: string, text: string}> */
    public function lookup(string $question, bool $operator): array
    {
        $out = [];
        $budget = self::MAX_TOTAL;
        foreach ($this->search->search($question, $operator ? 'all' : 'kunden', self::MAX_CHUNKS) as $hit) {
            $c = $hit['chunk'];
            $text = self::excerpt($c['text'], min(self::MAX_EXCERPT, $budget));
            if ($text === '') {
                break;
            }
            $budget -= mb_strlen($text);
            $out[] = ['ref' => 'D'.(count($out) + 1), 'label' => self::label($c), 'link' => self::link($c), 'text' => $text];
        }

        return $out;
    }

    /**
     * @param list<array{ref: string, label: string, link: string, text: string}> $docs
     *
     * @return array{string, list<array{source: string, time: null, text: string, link: string}>} the answer with real citations and the evidence of the cited chunks
     */
    public static function cite(string $answer, array $docs): array
    {
        $byRef = [];
        $byLink = [];
        foreach ($docs as $d) {
            $byRef[$d['ref']] = $d;
            $byLink[$d['link']] = $d;
        }
        $used = [];
        $answer = preg_replace_callback('/\[(D\d+(?:\s*,\s*D\d+)*)\]/', static function (array $m) use ($byRef, &$used): string {
            $parts = [];
            foreach (preg_split('/\s*,\s*/', $m[1]) ?: [] as $ref) {
                if (isset($byRef[$ref])) {
                    $used[$ref] = $byRef[$ref];
                    $parts[] = '['.$byRef[$ref]['label'].']('.$byRef[$ref]['link'].')';
                }
            }

            return implode(' ', $parts); // an unknown number disappears: it cannot be a source
        }, $answer) ?? $answer;
        $answer = preg_replace_callback('/\[([^\]]*)\]\((\/docs\/[^)\s]*)\)/', static function (array $m) use ($byLink, &$used): string {
            $known = $byLink[$m[2]] ?? null;
            if ($known === null) {
                return $m[1]; // a link the model made up: only its text stays
            }
            $used[$known['ref']] = $known;

            return '['.$known['label'].']('.$known['link'].')';
        }, $answer) ?? $answer;
        ksort($used);
        $evidence = array_map(static fn (array $d) => ['source' => 'docs', 'time' => null, 'text' => $d['label'], 'link' => $d['link']], array_values($used));

        return [$answer, $evidence];
    }

    /** @param array<string, string> $chunk */
    private static function label(array $chunk): string
    {
        return $chunk['heading'] === '' ? $chunk['title'] : $chunk['title'].' › '.$chunk['heading'];
    }

    /** @param array<string, string> $chunk */
    private static function link(array $chunk): string
    {
        return '/docs/'.$chunk['page'].($chunk['anchor'] === '' ? '' : '#'.$chunk['anchor']);
    }

    private static function excerpt(string $text, int $max): string
    {
        if ($max < 200) {
            return '';
        }
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max);
        $para = mb_strrpos($cut, "\n");

        return rtrim($para !== false && $para > $max * 0.5 ? mb_substr($cut, 0, $para) : $cut).' …';
    }
}
