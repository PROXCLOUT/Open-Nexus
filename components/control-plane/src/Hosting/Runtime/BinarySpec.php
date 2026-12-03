<?php

declare(strict_types=1);

namespace App\Hosting\Runtime;

use App\Api\Body;
use App\Api\ProblemException;

/**
 * Validates `BinarySettings` (app runtime `binary`: a prebuilt release program that nexusd downloads into the cell, verifies by SHA-256
 * and runs as a systemd unit of the unprivileged user). The same rules are applied by nexusd (`ops.BinaryDeploy.Validate`); this is
 * the early, friendly 422. No shell anywhere: `args` is a list that becomes the argv of the unit.
 */
final class BinarySpec
{
    public const ARCHIVES = ['none', 'tar.gz', 'zip'];
    public const MAX_ARGS = 64;
    public const MAX_ARG_LENGTH = 512;

    /**
     * @param array<string, mixed> $raw   the `binary` object of an app, or the `source` of a `binary` store entry
     * @param string               $field name prefix for error messages
     *
     * @return array{url: string, sha256: string, archive: string, entrypoint: string, args: list<string>, tls: bool}
     *
     * @throws ProblemException 422 validation.failed
     */
    public static function parse(array $raw, string $field = 'app.binary'): array
    {
        $b = Body::of($raw);
        $url = $b->string('url', 1, 500);
        $parts = parse_url($url);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass'])
            || str_starts_with($url, '-') || preg_match('/[\s\x00-\x1f\x7f\\\\\'"`$;|&<>]/', $url) === 1) {
            throw ProblemException::invalid($field.'.url', 'https:// URL without credentials');
        }
        $sha256 = $b->string('sha256', 64, 64);
        preg_match('/^[0-9a-f]{64}$/', $sha256) === 1 || throw ProblemException::invalid($field.'.sha256', '64 lower-case hex digits');
        $archive = $b->optionalString('archive', 1, 10) ?? 'none';
        in_array($archive, self::ARCHIVES, true) || throw ProblemException::invalid($field.'.archive', 'one of: '.implode(', ', self::ARCHIVES));
        $entrypoint = $b->optionalString('entrypoint', 1, 200);
        $entrypoint === null && $archive !== 'none' && throw ProblemException::invalid($field.'.entrypoint', 'required for an archive');
        $entrypoint ??= 'app';
        preg_match('#^[A-Za-z0-9._+-]+(/[A-Za-z0-9._+-]+){0,9}$#', $entrypoint) === 1 && !str_contains($entrypoint, '..') && !str_starts_with($entrypoint, './')
            || throw ProblemException::invalid($field.'.entrypoint', 'relative path inside the archive');
        $archive === 'none' && str_contains($entrypoint, '/') && throw ProblemException::invalid($field.'.entrypoint', 'plain file name without an archive');

        $args = [];
        foreach ($b->optionalList('args', 0, self::MAX_ARGS) ?? [] as $arg) {
            is_string($arg) && strlen($arg) <= self::MAX_ARG_LENGTH && preg_match('/[\x00-\x1f\x7f]/', $arg) !== 1 || throw ProblemException::invalid($field.'.args', 'list of texts without control characters, up to '.self::MAX_ARG_LENGTH.' characters');
            $args[] = $arg;
        }

        return ['url' => $url, 'sha256' => $sha256, 'archive' => $archive, 'entrypoint' => $entrypoint, 'args' => $args, 'tls' => $b->optionalBool('tls') ?? false];
    }
}
