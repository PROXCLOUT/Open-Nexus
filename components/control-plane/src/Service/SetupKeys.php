<?php

declare(strict_types=1);

namespace App\Service;

use App\Audit\Redactor;

/**
 * One-time setup keys that installed programs print to their log (Lodestone: `First time setup key: Qh07…`). Whoever reads one
 * first can claim the owner account of the program, so log readers without `service.manage` and the AI assistant never see it.
 */
final class SetupKeys
{
    private const PATTERN = '/\b((?:first[ -]time )?(?:setup|initial(?: admin)?|bootstrap)[ -](?:key|token|password|code)\s*[:=]\s*)(?:\e\[[0-9;]*m)*[^\s\e]+/i';

    public static function mask(string $line): string
    {
        return (string) preg_replace(self::PATTERN, '$1'.Redactor::MASK, $line);
    }
}
