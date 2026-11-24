<?php

declare(strict_types=1);

namespace App\Hosting\Runtime;

use App\Api\ProblemException;

/**
 * Splits the command of a node service (`installCommand`, `buildCommand`, `startCommand`) into an argument list by a strict grammar:
 * words separated by blanks, no quotes, no operators, first word from a short list (nexusd-ops.md, "Laufzeiten und Pakete"). A shell never sees it.
 */
final class CommandLine
{
    public const PROGRAMS = ['node', 'npm', 'npx', 'pnpm', 'yarn'];
    private const ARG = '/^[A-Za-z0-9._:\/@=,+-]{1,200}$/';

    /**
     * @return non-empty-list<string>
     *
     * @throws ProblemException 422 runtime.command_invalid
     */
    public static function parse(string $command, string $field): array
    {
        $words = preg_split('/ +/', trim($command), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === [] || !in_array($words[0], self::PROGRAMS, true) || count($words) > 32) {
            throw new ProblemException(422, 'runtime.command_invalid', ['field' => $field]);
        }
        foreach ($words as $word) {
            preg_match(self::ARG, $word) === 1 || throw new ProblemException(422, 'runtime.command_invalid', ['field' => $field]);
        }

        return $words;
    }
}
