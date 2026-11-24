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

    public function fact(string $text): void
    {
        $this->facts[] = $text;
    }

    public function line(string $source, ?string $time, string $text): int
    {
        $this->lines[$id = count($this->lines) + 1] = ['source' => $source, 'time' => $time, 'text' => $text];

        return $id;
    }

    public function isEmpty(): bool
    {
        return $this->lines === [] && $this->facts === [];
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

        return $out;
    }
}
