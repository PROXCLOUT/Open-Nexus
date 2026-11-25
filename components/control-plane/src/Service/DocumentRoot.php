<?php

declare(strict_types=1);

namespace App\Service;

use App\Api\ProblemException;

/**
 * The start directory of a website (`WebsiteSpec.documentRoot`): relative to the web root of the environment (`www`), `.` = `www` itself.
 * The same rules as nexusd (`ops.ValidDocumentRoot`): normalized, no `..`, no absolute path, at most 10 levels, letters, digits and `. - _` per level.
 */
final class DocumentRoot
{
    public const DEFAULT = '.';
    public const MAX_DEPTH = 10;
    private const SEGMENT = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/';

    /**
     * `''`, `/`, `.` and `./` mean the web root; `public/` and `./public` are written as `public`.
     *
     * @throws ProblemException 422 validation.failed
     */
    public static function normalize(string $raw, string $field = 'documentRoot'): string
    {
        $path = trim($raw);
        if ($path === '' || $path === '/' || $path === '.' || $path === './') {
            return self::DEFAULT;
        }
        strlen($path) > 255 && throw ProblemException::invalid($field, 'at most 255 characters');
        str_starts_with($path, '/') && throw ProblemException::invalid($field, 'relative to the web root, not absolute');
        str_starts_with($path, './') && $path = substr($path, 2);
        $path = rtrim($path, '/');
        $segments = explode('/', $path);
        count($segments) > self::MAX_DEPTH && throw ProblemException::invalid($field, 'at most '.self::MAX_DEPTH.' levels');
        foreach ($segments as $segment) {
            $segment === '..' && throw ProblemException::invalid($field, 'no ".." allowed');
            preg_match(self::SEGMENT, $segment) === 1 || throw ProblemException::invalid($field, 'letters, digits and . - _ per level, no empty or "." levels');
        }

        return implode('/', $segments);
    }

    /** What is stored in an older spec (`/`, missing, or something that no longer validates) becomes the web root. */
    public static function stored(mixed $value): string
    {
        try {
            return is_string($value) ? self::normalize($value) : self::DEFAULT;
        } catch (ProblemException) {
            return self::DEFAULT;
        }
    }
}
