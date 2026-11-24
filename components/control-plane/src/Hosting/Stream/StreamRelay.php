<?php

declare(strict_types=1);

namespace App\Hosting\Stream;

use App\Entity\Node;

/**
 * The seam to the stream relay (`nexus-relay`, components/nexusd/cmd/nexus-relay): terminal WebSocket and binary file up- and
 * download between browser and nexusd. The control plane never carries these bytes itself.
 *
 * `register()` announces a stream (kind, the nexusd ticket, limits) with a signed request and returns the token for the
 * browser; the relay keeps only its SHA-256 and consumes it with the first request (60 s, single use). Without a configured
 * relay (`RELAY_URL` empty) `enabled()` is false and the callers keep their previous behaviour (signed addresses, text upload).
 */
interface StreamRelay
{
    public const TERMINAL = 'terminal';
    public const DOWNLOAD = 'download';
    public const UPLOAD = 'upload';

    public function enabled(): bool;

    /**
     * @param string $kind     one of the constants above
     * @param string $ticket   single-use ticket of nexusd (`terminal.open`, `files.download.prepare`, `files.upload.prepare`)
     * @param int    $maxBytes upload: limit; download: size; terminal: 0
     *
     * @return string token for the address the browser is given (`/ws/terminal/<token>`, `/stream/download/<token>`, `/stream/upload/<token>`)
     *
     * @throws \App\Api\ProblemException 502 relay.unavailable
     */
    public function register(Node $node, string $kind, string $ticket, int $maxBytes = 0, string $fileName = ''): string;
}
