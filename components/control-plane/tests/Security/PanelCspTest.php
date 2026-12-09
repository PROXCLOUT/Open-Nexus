<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\PanelCsp;
use App\Tests\ApiTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/** ST-13, HP-04: CSP of the panel: enforced by default, report-only only on request, the Caddy policy equals the reference. */
final class PanelCspTest extends ApiTestCase
{
    private function send(string $mode, ?Response $response = null): Response
    {
        $response ??= new Response('{}', 200, ['Content-Type' => 'application/json']);
        (new PanelCsp($mode))(new ResponseEvent($this->createMock(HttpKernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $response));

        return $response;
    }

    public function testEnforceIsTheDefault(): void
    {
        $r = $this->send('report-only');
        self::assertSame(PanelCsp::API, $r->headers->get('Content-Security-Policy-Report-Only'));
        self::assertFalse($r->headers->has('Content-Security-Policy'));
        self::assertSame('Content-Security-Policy', PanelCsp::headerName('nonsense'), 'an unknown value never weakens the policy');
        self::assertSame('Content-Security-Policy', PanelCsp::headerName(''));
    }

    public function testEnforceAndOff(): void
    {
        $e = $this->send('enforce');
        self::assertSame(PanelCsp::API, $e->headers->get('Content-Security-Policy'));
        self::assertFalse($e->headers->has('Content-Security-Policy-Report-Only'));
        $o = $this->send('off');
        self::assertFalse($o->headers->has('Content-Security-Policy') || $o->headers->has('Content-Security-Policy-Report-Only'));
    }

    public function testHtmlAndOwnPoliciesStayUntouched(): void
    {
        $html = $this->send('enforce', new Response('<p>x</p>', 200, ['Content-Type' => 'text/html; charset=utf-8']));
        self::assertFalse($html->headers->has('Content-Security-Policy'));
        $own = $this->send('enforce', new Response('{}', 200, ['Content-Type' => 'application/json', 'Content-Security-Policy' => "default-src 'self'"]));
        self::assertSame("default-src 'self'", $own->headers->get('Content-Security-Policy'));
    }

    public function testApiAnswersCarryThePolicyThroughTheKernel(): void
    {
        $this->rawApi('GET', '/health');
        self::assertSame(PanelCsp::API, $this->client->getResponse()->headers->get('Content-Security-Policy'));
    }

    public function testTheCaddyfilePolicyEqualsTheReference(): void
    {
        $caddy = (string) file_get_contents(__DIR__.'/../../deploy/Caddyfile');
        self::assertStringContainsString(PanelCsp::UI, $caddy);
        self::assertStringContainsString('{$PANEL_CSP_HEADER:Content-Security-Policy}', $caddy, 'enforce is the default of the switch (HP-04)');
        self::assertStringNotContainsString('unsafe-eval', PanelCsp::UI);
        self::assertDoesNotMatchRegularExpression('/script-src[^;]*unsafe-inline/', PanelCsp::UI);
        self::assertStringContainsString("object-src 'none'", PanelCsp::UI);
        self::assertStringContainsString("frame-ancestors 'none'", PanelCsp::UI);
    }
}
