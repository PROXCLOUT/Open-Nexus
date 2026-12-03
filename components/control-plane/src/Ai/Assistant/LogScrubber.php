<?php

declare(strict_types=1);

namespace App\Ai\Assistant;

use App\Audit\Redactor;

/**
 * What must never reach a model (ADR-0009 no. 4): tokens, passwords, keys, e-mail addresses, long hex strings; for customers also IP addresses.
 * Applied to every log line and status text before it goes into a prompt, and again to the evidence lines shown back to the person.
 */
final class LogScrubber
{
    private const MAX_LINE = 600;

    public static function scrub(string $text, bool $maskIps): string
    {
        $text = \App\Service\SetupKeys::mask(Redactor::scrub($text)); // one-time setup keys never reach the assistant
        $text = (string) preg_replace('/\b((?:password|passwd|pwd|secret|token|api[_-]?key|apikey|authorization|cookie|private[_-]?key|access[_-]?key)["\']?\s*[:=]\s*["\']?)[^\s"\',;&]+/i', '$1'.Redactor::MASK, $text);
        $text = (string) preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', '[email]', $text);
        $text = (string) preg_replace('/\b[0-9a-fA-F]{32,}\b/', Redactor::MASK, $text);
        if ($maskIps) {
            $text = (string) preg_replace('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '[ip]', $text);
            $text = (string) preg_replace('/(?<![\w:])(?:(?:[0-9a-f]{1,4}:){7}[0-9a-f]{1,4}|(?:[0-9a-f]{1,4}(?::[0-9a-f]{1,4}){0,6})?::(?:[0-9a-f]{1,4}(?::[0-9a-f]{1,4}){0,6})?)(?![\w:])/i', '[ip]', $text); // full or `::` compressed, never a clock time like 12:30:45
        }

        return mb_strlen($text) > self::MAX_LINE ? mb_substr($text, 0, self::MAX_LINE).'…' : $text;
    }
}
