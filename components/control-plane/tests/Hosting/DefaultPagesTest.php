<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Hosting\DefaultPages\DefaultPagesCatalog;
use App\Hosting\DefaultPages\LogoSanitizer;

/** Operator customisation of the default pages: validation, sanitised logo, preview, push to the nodes, dev relay. */
final class DefaultPagesTest extends HostingTestCase
{
    private const LOGO = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 8 8" onload="x()"><script>alert(1)</script><path d="M0 0h8v8z" fill="#fff" style="x:y"/><image href="https://x/y.png"/><circle cx="4" cy="4" r="2" fill="url(#g)"/></svg>';

    private function raw(string $method, string $path, ?\App\Entity\User $as): string
    {
        $server = $as === null ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$this->login($as)];
        $this->client->request($method, (str_starts_with($path, '/__') ? '' : '/api/v1').$path, server: $server);

        return (string) $this->client->getResponse()->getContent();
    }

    public function testDefaultsAndPermissions(): void
    {
        $s = $this->api('GET', '/system/default-pages', $this->operator);
        self::assertSame(200, $this->statusCode(), json_encode($s));
        self::assertSame(['opennexus', 'OpenNexus', null, null], [$s['mode'], $s['productName'], $s['accentColor'], $s['logoSvg']]);
        self::assertSame(['empty-site', 'not-connected', 'service-stopped', 'maintenance', 'suspended', 'error-502'], array_column($s['pages'], 'name'));
        $this->api('GET', '/system/default-pages', $this->owner);
        $this->assertProblem(403, 'auth.forbidden');
        $this->api('PUT', '/system/default-pages', $this->owner, ['version' => 1, 'reset' => true]);
        $this->assertProblem(403, 'auth.forbidden');
    }

    public function testCustomBrandingIsSanitisedPushedToTheNodesAndAudited(): void
    {
        $s = $this->api('PUT', '/system/default-pages', $this->operator, [
            'version' => 1, 'mode' => 'custom', 'productName' => 'Acme Hosting', 'accentColor' => '#FF3366', 'logoSvg' => self::LOGO,
            'texts' => ['empty-site' => ['de' => "Hallo\n<b>Welt</b>", 'en' => '  '], 'maintenance' => ['fr' => 'Bientôt']],
        ]);
        self::assertSame(200, $this->statusCode(), json_encode($s));
        self::assertSame(2, $s['version']);
        self::assertSame(['empty-site' => ['de' => "Hallo\n<b>Welt</b>"], 'maintenance' => ['fr' => 'Bientôt']], $s['texts']);
        foreach (['script', 'onload', 'image', 'style', 'url(', 'xmlns', 'http'] as $bad) {
            self::assertStringNotContainsString($bad, (string) $s['logoSvg']);
        }
        self::assertStringContainsString('<path d="M0 0h8v8z" fill="#fff"/>', $s['logoSvg']);

        $calls = $this->nexusd->callsOf('edge.pages.set');
        self::assertNotEmpty($calls, 'the job pushes the pages');
        $call = end($calls);
        self::assertCount(24, $call['pages']);
        self::assertSame('Acme Hosting', $call['branding']['productName']);
        self::assertSame('#FF3366', $call['branding']['accent']);
        $page = $call['pages']['empty-site.de'];
        self::assertSame(hash('sha256', $page['html']), $page['sha256']);
        self::assertStringContainsString('{{hostname}}', $page['html']);
        self::assertStringContainsString('Acme Hosting', $page['html']);
        self::assertStringContainsString('Hallo<br>&lt;b&gt;Welt&lt;/b&gt;', $page['html']);
        self::assertStringNotContainsString('<script', $page['html']);
        self::assertStringContainsString('--accent:#ff3366', $page['html']);

        $audit = $this->api('GET', '/system/audit', $this->operator);
        self::assertSame(200, $this->statusCode(), json_encode($audit));
        self::assertStringContainsString('default_pages.changed', json_encode($audit));
        self::assertStringNotContainsString('<svg', json_encode($audit));
    }

    public function testResetRestoresTheStandardAndVersionIsChecked(): void
    {
        $this->api('PUT', '/system/default-pages', $this->operator, ['version' => 1, 'mode' => 'custom', 'productName' => 'Acme']);
        $this->api('PUT', '/system/default-pages', $this->operator, ['version' => 1, 'mode' => 'custom']);
        $this->assertProblem(409, 'default_pages.version_conflict');
        $s = $this->api('PUT', '/system/default-pages', $this->operator, ['version' => 2, 'reset' => true]);
        self::assertSame(['opennexus', 'OpenNexus', 3], [$s['mode'], $s['productName'], $s['version']]);
        $call = $this->nexusd->callsOf('edge.pages.set');
        self::assertStringNotContainsString('Acme', end($call)['pages']['empty-site.de']['html']);
    }

    public function testInvalidInputIsRejected(): void
    {
        foreach ([['productName' => ''], ['productName' => 'A<b>'], ['accentColor' => 'red'], ['mode' => 'x'], ['texts' => ['login' => ['de' => 'x']]], ['texts' => ['empty-site' => ['xx' => 'x']]], ['texts' => ['empty-site' => ['de' => str_repeat('a', 501)]]]] as $bad) {
            $this->api('PUT', '/system/default-pages', $this->operator, ['version' => 1] + $bad);
            self::assertSame(422, $this->statusCode(), json_encode($bad));
        }
        $this->api('PUT', '/system/default-pages', $this->operator, ['version' => 1, 'logoSvg' => '<p>no svg</p>']);
        $this->assertProblem(422, 'default_pages.invalid');
        $this->api('PUT', '/system/default-pages', $this->operator, ['version' => 1, 'logoSvg' => '<svg><script>1</script></svg>']);
        $this->assertProblem(422, 'default_pages.invalid');
        $this->api('PUT', '/system/default-pages', $this->operator, ['version' => 1, 'logoSvg' => '<!DOCTYPE svg [<!ENTITY a "b">]><svg><path d="M0 0"/></svg>']);
        $this->assertProblem(422, 'default_pages.invalid');
    }

    public function testPreviewIsRenderedSandboxSafeAndThemeable(): void
    {
        $this->api('PUT', '/system/default-pages', $this->operator, ['version' => 1, 'mode' => 'custom', 'productName' => 'Acme', 'texts' => ['empty-site' => ['en' => 'Hi']]]);
        $html = $this->raw('GET', '/system/default-pages/empty-site/preview?lang=en&theme=dark', $this->operator);
        self::assertSame(200, $this->statusCode());
        self::assertStringContainsString('<html data-theme="dark" lang="en"', $html);
        self::assertStringContainsString('beispiel.de', $html);
        self::assertStringContainsString('Acme', $html);
        self::assertStringContainsString('Hi', $html);
        self::assertStringNotContainsString('{{', $html);
        $raw = $this->raw('GET', '/system/default-pages/empty-site/preview?raw=true', $this->operator);
        self::assertStringContainsString('{{hostname}}', $raw);
        $this->raw('GET', '/system/default-pages/nope/preview', $this->operator);
        self::assertSame(404, $this->statusCode());
    }

    public function testDevRelayServesThePagesWithoutLogin(): void
    {
        $html = $this->raw('GET', '/__default-pages/error-502?lang=de', null);
        self::assertSame(200, $this->statusCode());
        self::assertStringContainsString('Die Website antwortet gerade nicht', $html);
        $this->raw('GET', '/__default-pages/../../etc', null);
        self::assertContains($this->statusCode(), [404]);
        $this->raw('GET', '/__default-pages/unknown', null);
        self::assertSame(404, $this->statusCode());
    }

    public function testLogoSanitizerKeepsOnlyShapes(): void
    {
        $out = (new LogoSanitizer())->sanitize('<svg viewBox="0 0 4 4"><g stroke="#000"><rect x="1" y="1" width="2" height="2" rx="0.5"/></g><use href="#a"/><a href="x"><path d="M0 0"/></a></svg>');
        self::assertSame('<svg viewBox="0 0 4 4" focusable="false"><g stroke="#000"><rect x="1" y="1" width="2" height="2" rx="0.5"/></g></svg>', $out);
        self::assertSame('#ffffff', preg_match('/--on-accent:(#\w+)/', DefaultPagesCatalog::brandCss('#101010'), $m) ? $m[1] : '');
        self::assertSame('#000000', preg_match('/--on-accent:(#\w+)/', DefaultPagesCatalog::brandCss('#ffff00'), $m) ? $m[1] : '');
        self::assertSame('', DefaultPagesCatalog::brandCss('red'));
    }
}
