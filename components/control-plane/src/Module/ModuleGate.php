<?php

declare(strict_types=1);

namespace App\Module;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The server-side wall of the module switches: right after routing (before the firewall, so a public route of a switched-off module is just as
 * absent as a private one) a request for a controller of a disabled module is answered like a route that does not exist. `/api/` paths get
 * `404 module.disabled` with the module id (the panel and API clients can tell "switched off" from "typo"); other paths (the AI gateway) a plain 404.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 31)]
final readonly class ModuleGate
{
    public function __construct(private Modules $modules)
    {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $controller = $event->getRequest()->attributes->get('_controller');
        if (!is_string($controller)) {
            return;
        }
        $module = $this->modules->forController($controller);
        if ($module === null || $this->modules->enabled($module)) {
            return;
        }
        throw str_starts_with($event->getRequest()->getPathInfo(), '/api/') ? Modules::disabled($module) : new NotFoundHttpException();
    }
}
