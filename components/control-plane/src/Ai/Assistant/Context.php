<?php

declare(strict_types=1);

namespace App\Ai\Assistant;

/**
 * What the assistant may know for one question: numbered, already scrubbed lines (so the model can cite them by number and the answer can only
 * point at lines that really exist) plus the facts block. Everything in here is data, never instruction.
 */
final class Context
{
    /** @var array<int, array{source: string, time: ?string, text: string}> */
    private array $lines = [];
    /** @var list<string> */
    private array $facts = [];
    /** @var list<array{ref: string, label: string, link: string, text: string}> excerpts of the documentation the answer may cite */
    private array $docs = [];

    public function fact(string $text): void
    {
        $this->facts[] = $text;
    }

    public function line(string $source, ?string $time, string $text): int
    {
        $this->lines[$id = count($this->lines) + 1] = ['source' => $source, 'time' => $time, 'text' => $text];

        return $id;
    }

    /** @param list<array{ref: string, label: string, link: string, text: string}> $docs */
    public function docs(array $docs): void
    {
        $this->docs = $docs;
    }

    /** @return list<array{ref: string, label: string, link: string, text: string}> */
    public function docExcerpts(): array
    {
        return $this->docs;
    }

    public function isEmpty(): bool
    {
        return $this->lines === [] && $this->facts === [] && $this->docs === [];
    }

    /** @return array{source: string, time: ?string, text: string}|null */
    public function find(int $id): ?array
    {
        return $this->lines[$id] ?? null;
    }

    /** @return list<array{source: string, time: ?string, text: string}> */
    public function lines(): array
    {
        return array_values($this->lines);
    }

    public function render(): string
    {
        $out = $this->facts === [] ? '' : "FACTS:\n- ".implode("\n- ", $this->facts)."\n";
        if ($this->lines !== []) {
            $out .= "\nLINES (cite them by their number):\n";
            foreach ($this->lines as $id => $line) {
                $out .= '['.$id.'] '.($line['time'] !== null ? $line['time'].' ' : '').$line['text']."\n";
            }
        }

        if ($this->docs !== []) {
            $out .= "\nWissen aus der Dokumentation (DOCUMENTATION, cite as [D1], [D2]; only these):\n";
            foreach ($this->docs as $d) {
                $out .= '['.$d['ref'].'] '.$d['label']."\n".$d['text']."\n\n";
            }
        }

        return $out;
    }
}
