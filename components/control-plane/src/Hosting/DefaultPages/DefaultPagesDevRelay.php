<?php

declare(strict_types=1);

namespace App\Hosting\DefaultPages;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Development only: in production the edge and the website cells serve the default pages. This route shows the
 * saved customisation at `/__default-pages/<name>?lang=de&theme=dark` (404 outside dev/test), so that the preview link of a
 * service without files works without an edge (`scripts/dev.sh`).
 */
final class DefaultPagesDevRelay
{
    public function __construct(private readonly DefaultPagesService $pages, private readonly DefaultPagesCatalog $catalog, #[Autowire('%kernel.environment%')] private readonly string $environment)
    {
    }

    #[Route('/__default-pages/{name}', name: 'default_pages_dev_relay', requirements: ['name' => '[a-z0-9-]{1,32}'], methods: ['GET'])]
    public function __invoke(string $name, Request $request): Response
    {
        if (!in_array($this->environment, ['dev', 'test'], true) || !$this->catalog->has($name)) {
            return new Response('Not found', 404, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
        }

        return DefaultPagesController::htmlResponse($this->pages, $name, $request->query->getString('lang'), $request->query->getString('theme'), false);
    }
}
