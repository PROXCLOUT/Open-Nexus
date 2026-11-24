<?php

declare(strict_types=1);

namespace App\Hosting\DefaultPages;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\User;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Operator settings page "Standardseiten": `GET|PUT /system/default-pages` and the preview of one page. */
final class DefaultPagesController extends ApiController
{
    public const PREVIEW_HOST = 'beispiel.de';
    public const CSP = "default-src 'none'; style-src 'unsafe-inline'; img-src data:; base-uri 'none'; form-action 'none'";

    public function __construct(private readonly DefaultPagesService $pages, private readonly DefaultPagesCatalog $catalog, private readonly Audit $audit)
    {
    }

    #[Op('GET', '/system/default-pages', 'getDefaultPages', 'settings.read')]
    public function show(): JsonResponse
    {
        return $this->json($this->pages->get());
    }

    #[Op('PUT', '/system/default-pages', 'updateDefaultPages', 'settings.manage')]
    public function update(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $b = Body::from($request);
        $in = ['version' => $b->int('version', 1)];
        $in['reset'] = $b->optionalBool('reset') ?? false;
        if (!$in['reset']) {
            $mode = $b->optionalString('mode', 1, 20);
            $mode === null || in_array($mode, ['opennexus', 'custom'], true) || throw ProblemException::invalid('mode', 'one of: opennexus, custom');
            $mode === null || $in['mode'] = $mode;
            if ($b->has('productName')) {
                $name = $b->string('productName', 1, 60);
                preg_match('/[<>&"\'\x00-\x1f]/', $name) && throw ProblemException::invalid('productName', 'no markup');
                $in['productName'] = $name;
            }
            if ($b->has('accentColor')) {
                $accent = $b->optionalString('accentColor', 7, 7);
                $accent === null || preg_match('/^#[0-9A-Fa-f]{6}$/', $accent) || throw ProblemException::invalid('accentColor', 'format');
                $in['accentColor'] = $accent;
            }
            if ($b->has('logoSvg')) {
                $in['logoSvg'] = $b->optionalString('logoSvg', 0, 32768);
            }
            if ($b->has('texts')) {
                $in['texts'] = $this->texts($b->object('texts'));
            }
        }
        $result = $this->pages->update($in, $user);
        $this->audit->log('default_pages.changed', [
            'category' => 'configuration', 'actor' => ['type' => 'user', 'id' => $user->getId()], 'resource' => ['type' => 'settings', 'id' => 'default-pages'],
            'metadata' => ['fields' => implode(',', $result['changed']), 'reset' => $in['reset'] ? 'true' : 'false'],
        ]);

        return $this->json($result['settings']);
    }

    #[Op('GET', '/system/default-pages/{name}/preview', 'previewDefaultPage', 'settings.read')]
    public function preview(string $name, Request $request): Response
    {
        $this->catalog->has($name) || throw ProblemException::notFound('default_pages.not_found');

        return $this->html($this->pages, $name, $request);
    }

    /** @param array<string, mixed> $raw */
    private function texts(array $raw): array
    {
        $out = [];
        foreach ($raw as $page => $langs) {
            $this->catalog->has((string) $page) || throw ProblemException::invalid('texts', 'unknown page');
            is_array($langs) || throw ProblemException::invalid('texts', 'object expected');
            foreach ($langs as $lang => $text) {
                in_array($lang, DefaultPagesCatalog::LANGS, true) || throw ProblemException::invalid('texts', 'unknown language');
                is_string($text) && mb_strlen($text) <= DefaultPagesService::MAX_TEXT || throw ProblemException::invalid('texts', 'max '.DefaultPagesService::MAX_TEXT.' characters');
                if (trim($text) !== '') {
                    $out[(string) $page][(string) $lang] = $text;
                }
            }
        }

        return $out;
    }

    /** Rendered page with the safe headers for a sandboxed `iframe` (shared with the development relay). */
    public static function htmlResponse(DefaultPagesService $pages, string $name, ?string $lang, ?string $theme, bool $raw): Response
    {
        $lang = in_array($lang, DefaultPagesCatalog::LANGS, true) ? $lang : 'de';
        $theme = in_array($theme, ['light', 'dark'], true) ? $theme : null;

        return new Response($pages->render($name, $lang, self::PREVIEW_HOST, $theme, $raw), 200, [
            'Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => self::CSP,
        ]);
    }

    private function html(DefaultPagesService $pages, string $name, Request $request): Response
    {
        return self::htmlResponse($pages, $name, $request->query->getString('lang'), $request->query->getString('theme'), $request->query->getBoolean('raw'));
    }
}
