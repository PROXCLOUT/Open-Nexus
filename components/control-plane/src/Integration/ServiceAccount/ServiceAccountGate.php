<?php

declare(strict_types=1);

namespace App\Integration\ServiceAccount;

use App\Api\ProblemException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerEvent;

/**
 * A service account is not a person: it manages no sessions, passkeys, MFA, recovery codes or personal tokens (everything under `/me` and `/auth`),
 * nor service accounts or integrations (those capabilities cannot be granted to it either). Checked before the controller, whatever capabilities it holds.
 */
#[AsEventListener(priority: 10)]
final readonly class ServiceAccountGate
{
    private const PERSONAL = ['/api/v1/me', '/api/v1/auth', '/api/v1/system/service-accounts', '/api/v1/system/integrations'];

    public function __invoke(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        if ($request->attributes->get('_service_account') === null) {
            return;
        }
        $path = $request->getPathInfo();
        foreach (self::PERSONAL as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                throw new ProblemException(403, 'serviceaccount.operation_not_allowed');
            }
        }
    }
}
