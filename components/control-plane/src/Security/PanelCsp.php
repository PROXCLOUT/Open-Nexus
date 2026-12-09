<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Content-Security-Policy (ST-13, risk R-13). Two policies, one switch:
 *
 * - `UI`: for the single-page application (index.html and assets). Conservative: same origin only, no inline or eval scripts, no plugins, no framing.
 *   The policy is **delivered by the Caddy of p-panel** (`deploy/Caddyfile`, header name from `PANEL_CSP_HEADER`); this constant is the single reference and
 *   a test keeps both equal. Monaco and xterm run from the same origin (workers as `blob:`).
 * - `API`: for the answers of this application (JSON, event streams, files): nothing may be loaded or embedded. Sent by this listener.
 *
 * Mode (`NEXUS_CSP`, default `enforce` since HP-04): `enforce` sends `Content-Security-Policy`, `report-only` sends `Content-Security-Policy-Report-Only`
 * (violations show up in the browser console, nothing is blocked), `off` sends nothing; an unknown value enforces. docs/betrieb/csp-umschalten.md.
 */
#[AsEventListener(priority: -100)]
final readonly class PanelCsp
{
    public const UI = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https:; font-src 'self' data:; connect-src 'self'; worker-src 'self' blob:; frame-src 'self' https:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'";
    public const API = "default-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function __construct(#[Autowire('%env(NEXUS_CSP)%')] private string $mode = 'enforce')
    {
    }

    public function __invoke(ResponseEvent $event): void
    {
        $header = self::headerName($this->mode);
        if ($header === null || !$event->isMainRequest()) {
            return;
        }
        $response = $event->getResponse();
        if ($response->headers->has('Content-Security-Policy') || $response->headers->has('Content-Security-Policy-Report-Only')) {
            return; // a controller with its own policy keeps it
        }
        // pages the control plane serves for people (HTML: the dev relays of webmail and the database tool) are not API answers
        if (str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')) {
            return;
        }
        $response->headers->set($header, self::API);
    }

    /** @return string|null the header name for a mode; unknown values count as the safe default (enforce, HP-04) */
    public static function headerName(string $mode): ?string
    {
        return match (strtolower(trim($mode))) {
            'off' => null,
            'report-only' => 'Content-Security-Policy-Report-Only',
            default => 'Content-Security-Policy',
        };
    }
}
