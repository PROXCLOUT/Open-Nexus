<?php

declare(strict_types=1);

namespace App\Ai\Assistant;

/**
 * Splits a streamed plain-text answer from its trailer. The model writes the answer as text and, only if it has something to say about them, closes with
 * `@@EVIDENCE 3,5` and `@@SUGGEST restart`. `feed()` returns what may be shown right now (never a half trailer marker); an answer that turns out to be JSON
 * is not shown piece by piece but parsed at the end (`finish()`), so raw JSON never flashes up.
 */
final class StreamSplitter
{
    private string $buffer = '';
    private int $shown = 0;
    private ?bool $json = null;

    public function feed(string $delta): string
    {
        $this->buffer .= $delta;
        if ($this->json === null) {
            $head = ltrim($this->buffer);
            if ($head === '') {
                return '';
            }
            $this->json = $head[0] === '{' || $head[0] === '`';
        }
        if ($this->json) {
            return '';
        }
        $end = strpos($this->buffer, '@@');
        $end === false && $end = str_ends_with($this->buffer, '@') ? strlen($this->buffer) - 1 : strlen($this->buffer);
        $out = (string) substr($this->buffer, $this->shown, max(0, $end - $this->shown));
        $this->shown += strlen($out);

        return $out;
    }

    /** @return array{answer: string, findings: list<array{severity: string, title: string, lines: list<int>}>, evidence: list<int>, suggestion: string, echo: bool} */
    public function finish(): array
    {
        if ($this->json === true) {
            return AnswerParser::parse($this->buffer);
        }
        $pos = strpos($this->buffer, '@@');
        $answer = trim($pos === false ? $this->buffer : substr($this->buffer, 0, $pos));
        $trailer = $pos === false ? '' : substr($this->buffer, $pos);
        $evidence = [];
        if (preg_match('/@@EVIDENCE[ \t]*([0-9 ,]*)/', $trailer, $m) === 1) {
            $evidence = array_slice(array_map('intval', preg_split('/[ ,]+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY) ?: []), 0, 8);
        }

        return [
            'answer' => mb_substr($answer, 0, 4000), 'findings' => [], 'evidence' => $evidence,
            'suggestion' => preg_match('/@@SUGGEST[ \t]*restart/i', $trailer) === 1 ? 'restart' : 'none',
            'echo' => AnswerParser::isEchoAnswer($answer),
        ];
    }
}
