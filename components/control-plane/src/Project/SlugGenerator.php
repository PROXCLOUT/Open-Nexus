<?php

declare(strict_types=1);

namespace App\Project;

final class SlugGenerator
{
    private const TRANSLITERATE = ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'à' => 'a', 'ç' => 'c', 'ñ' => 'n'];

    /** "Bäckerei Müller" → "baeckerei-mueller" */
    public static function slugify(string $text, int $max = 30): string
    {
        $text = strtr(mb_strtolower($text), self::TRANSLITERATE);
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', $text) ?? '', '-');

        return rtrim(substr($slug, 0, $max), '-') ?: 'x';
    }

    /** Cell name: `p-<slug>`, matches ^[a-z][a-z0-9-]{1,40}$ */
    public static function cellName(string $projectName, string $suffix = ''): string
    {
        return 'p-'.self::slugify($projectName).($suffix === '' ? '' : '-'.$suffix);
    }
}
