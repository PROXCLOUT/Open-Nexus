<?php

declare(strict_types=1);

namespace App\Security;

use App\Api\ProblemException;
use App\Entity\User;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * First line of defence: an operation whose `x-capability` the user holds nowhere (not at any customer or subscription)
 * is refused before the controller runs. The controller then checks the capability at the concrete resource (`Access`).
 */
#[AsEventListener]
final readonly class CapabilityListener
{
    /** operationId => the error code a customer gets instead of `auth.forbidden` (the contract names it: image services are operator-only in phase 1) */
    private const DENIAL = ['resolveImage' => 'image.operator_only'];

    public function __construct(private TokenStorageInterface $tokens)
    {
    }

    public function __invoke(ControllerEvent $event): void
    {
        $capability = $event->getRequest()->attributes->get('_cap');
        if (!is_string($capability) || in_array($capability, Capabilities::META, true) || Capabilities::isScoped($capability)) {
            return;
        }
        $user = $this->tokens->getToken()?->getUser();
        if (!$user instanceof User || !$user->grants()->has($capability)) {
            $code = self::DENIAL[(string) $event->getRequest()->attributes->get('_route')] ?? null;

            throw $code !== null ? new ProblemException(403, $code) : new ProblemException(403, 'auth.forbidden', ['capability' => $capability]);
        }
    }
}
