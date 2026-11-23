<?php

declare(strict_types=1);

namespace App\Support;

use App\Audit\Audit;
use App\Entity\SupportAccess;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Every request of an `act` impersonation is an audit event (actor `support`, `on_behalf_of` the target, `metadata.impersonation_id` and `mode`): the
 * operator cannot act as a customer without leaving a trace the customer can read. (`view` sessions are logged when they touch customer content: `ContentAccess`.)
 */
#[AsEventListener(priority: -50)]
final readonly class ImpersonationAudit
{
    public function __construct(private Audit $audit)
    {
    }

    public function __invoke(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $access = $request->attributes->get('_impersonation');
        if (!$event->isMainRequest() || !$access instanceof SupportAccess || !$access->isActing() || !is_string($operation = $request->attributes->get('_route'))) {
            return;
        }
        $status = $event->getResponse()->getStatusCode();
        $this->audit->log('support.impersonation.request', [
            'category' => 'support', 'result' => $status < 400 ? 'success' : ($status === 403 ? 'denied' : 'failure'),
            'metadata' => ['operation' => $operation, 'method' => $request->getMethod(), 'status' => $status],
            'resource' => ['type' => 'impersonation', 'id' => $access->getId()],
        ]);
    }
}
