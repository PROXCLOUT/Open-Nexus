<?php

declare(strict_types=1);

namespace App\Ai\Assistant;

/**
 * Reads what a model said, however it said it (found on the first real host: llama3.2:1b echoed the schema `{"answer": "tools", …, "suggestion": "restart"|"none"}`
 * instead of answering). Lenient on purpose: the first valid JSON object wins (fenced or surrounded by prose), plain text is an answer in its own right,
 * and raw JSON never reaches the person. A schema echo is reported with `echo: true` and an empty answer so the caller can ask again in plain text.
 */
final class AnswerParser
{
    private const SCHEMA_WORDS = ['answer', 'findings', 'evidence', 'suggestion', 'severity', 'title', 'lines', 'string', 'restart', 'none', 'null', 'info', 'warning', 'critical', '...'];

    /** @return array{answer: string, findings: list<array{severity: string, title: string, lines: list<int>}>, evidence: list<int>, suggestion: string, echo: bool} */
    public static function parse(string $raw): array
    {
        $text = trim($raw);
        $empty = ['answer' => '', 'findings' => [], 'evidence' => [], 'suggestion' => 'none', 'echo' => false];
        if ($text === '') {
            return ['echo' => true] + $empty;
        }
        $text = trim((string) preg_replace('/```[a-zA-Z]*/', '', $text));
        $json = self::firstObject($text);
        $schemaEcho = preg_match('/"(?:restart|none)"\s*\|\s*"(?:none|restart)"|"info"\s*\|\s*"warning"|\[\s*line numbers?\s*\]|:\s*string\s*[,}]/i', $text) === 1;

        if ($json !== null && is_string($json['answer'] ?? null) && !$schemaEcho) {
            $answer = trim($json['answer']);
            if (self::isEchoAnswer($answer)) {
                return ['echo' => true] + $empty;
            }
            $ints = static fn (mixed $v): array => is_array($v) ? array_slice(array_values(array_filter($v, 'is_int')), 0, 8) : [];
            $findings = [];
            foreach (array_slice(is_array($json['findings'] ?? null) ? $json['findings'] : [], 0, 8) as $f) {
                if (is_array($f) && is_string($f['title'] ?? null) && !self::isEchoAnswer(trim($f['title']))) {
                    $findings[] = ['severity' => in_array($f['severity'] ?? '', ['info', 'warning', 'critical'], true) ? $f['severity'] : 'info', 'title' => mb_substr($f['title'], 0, 200), 'lines' => $ints($f['lines'] ?? [])];
                }
            }

            return ['answer' => mb_substr($answer, 0, 4000), 'findings' => $findings, 'evidence' => $ints($json['evidence'] ?? []), 'suggestion' => ($json['suggestion'] ?? 'none') === 'restart' ? 'restart' : 'none', 'echo' => false];
        }
        if ($schemaEcho || $json !== null || str_starts_with($text, '{') || preg_match('/"answer"\s*:/', $text) === 1) {
            // JSON-looking but unusable: never show it. A readable "answer" value is still good, a schema echo is not.
            if (!$schemaEcho && preg_match('/"answer"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/s', $text, $m) === 1) {
                $answer = trim((string) json_decode('"'.$m[1].'"'));
                if (!self::isEchoAnswer($answer)) {
                    return ['answer' => mb_substr($answer, 0, 4000)] + $empty;
                }
            }

            return ['echo' => true] + $empty;
        }

        return ['answer' => mb_substr($text, 0, 4000)] + $empty;
    }

    /** True for nothing, a field name or a placeholder: no answer a person could read */
    public static function isEchoAnswer(string $answer): bool
    {
        $answer = trim($answer);

        return $answer === '' || in_array(mb_strtolower($answer), self::SCHEMA_WORDS, true) || preg_match('/^<[^>]*>$/', $answer) === 1;
    }

    /** @return array<string, mixed>|null the first `{…}` of the text that is valid JSON (string- and nesting-aware) */
    private static function firstObject(string $text): ?array
    {
        $from = 0;
        while (($start = strpos($text, '{', $from)) !== false) {
            $depth = 0;
            $inString = false;
            $escaped = false;
            for ($i = $start, $n = strlen($text); $i < $n; ++$i) {
                $c = $text[$i];
                if ($inString) {
                    if ($escaped) {
                        $escaped = false;
                    } elseif ($c === '\\') {
                        $escaped = true;
                    } elseif ($c === '"') {
                        $inString = false;
                    }
                    continue;
                }
                if ($c === '"') {
                    $inString = true;
                } elseif ($c === '{') {
                    ++$depth;
                } elseif ($c === '}' && --$depth === 0) {
                    $data = json_decode(substr($text, $start, $i - $start + 1), true);
                    if (is_array($data) && !array_is_list($data)) {
                        return $data;
                    }
                    break;
                }
            }
            $from = $start + 1;
        }

        return null;
    }
}
