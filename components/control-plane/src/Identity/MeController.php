<?php

declare(strict_types=1);

namespace App\Identity;

use App\Api\Body;
use App\Api\LocaleResolver;
use App\Api\Op;
use App\Api\ProblemException;
use App\Auth\Authentication;
use App\Entity\SupportAccess;
use App\Entity\User;
use App\Entity\Wire;
use App\Security\Capabilities;
use App\Security\Role;
use App\Security\SecuritySettings;
use Symfony\Component\HttpFoundation\RequestStack;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class MeController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SecuritySettings $settings,
        private readonly Authentication $auth,
        private readonly RequestStack $requests,
        private readonly \App\Billing\BillingConfig $billing,
        private readonly \App\Security\DeletionPolicy $deletion,
        private readonly \App\System\SingleOwner $singleOwner,
        private readonly \App\Module\Modules $modules,
        private readonly \App\Security\OperatorPasskeyPolicy $passkeyPolicy,
    ) {
    }

    #[Op('GET', '/me', 'getMe')]
    public function show(#[CurrentUser] User $user): JsonResponse
    {
        return new JsonResponse($this->profile($user));
    }

    /** The deletion policy for the dialogs: operators see the settings, customers always the plain default. */
    #[Op('GET', '/me/deletion-policy', 'getDeletionPolicy')]
    public function deletionPolicy(#[CurrentUser] User $user): JsonResponse
    {
        return new JsonResponse($this->deletion->forUser($user));
    }

    #[Op('PATCH', '/me', 'updateMe')]
    public function update(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $body = Body::from($request);
        if ($name = $body->optionalString('name', 1, 120)) {
            $user->setName($name);
        }
        if ($locale = $body->optionalString('locale')) {
            in_array($locale, LocaleResolver::LOCALES, true) || throw ProblemException::invalid('locale', 'one of: '.implode(', ', LocaleResolver::LOCALES));
            $user->setLocale($locale);
        }
        $this->em->flush();

        return new JsonResponse($this->profile($user));
    }

    /** @return array<string, mixed> */
    private function profile(User $user): array
    {
        $memberships = [];
        foreach ($user->getMemberships() as $m) {
            if (!$m->isActive()) {
                continue;
            }
            $memberships[] = match (true) {
                $m->getRole() === Role::Operator => ['scope' => 'platform', 'id' => null, 'name' => null, 'role' => 'operator'],
                $m->getSubscription() !== null => ['scope' => 'subscription', 'id' => $m->getSubscription()->getId(), 'name' => $m->getSubscription()->getName(), 'role' => $m->getRole()->value],
                default => ['scope' => 'customer', 'id' => $m->getCustomer()?->getId(), 'name' => $m->getCustomer()?->getName(), 'role' => $m->getRole()->value],
            } + ['capabilities' => $m->getRole() === Role::Operator ? $this->operatorCapabilities($user) : Capabilities::forRole($m->getRole())];
        }

        $single = $this->singleOwner->enabled();
        $required = $this->settings->mfaRequirementFor($user);
        $impersonation = $this->requests->getCurrentRequest()?->attributes->get('_impersonation');

        return [
            'id' => $user->getId(),
            'email' => $user->getEmail(),
            'name' => $user->getName(),
            'locale' => $user->getLocale(),
            'memberships' => $memberships,
            'billingEnabled' => $this->billing->isEnabled() && !$single,
            'singleOwnerMode' => $single,
            'modules' => $this->modules->states(),
            'security' => ['mfaEnabled' => $this->auth->hasSecondFactor($user), 'mfaRequired' => $required['required'], 'passkeys' => count($this->auth->passkeys($user)), 'passkeyEnrolmentRequired' => $this->passkeyPolicy->enrolmentPending($user)],
            'impersonation' => $impersonation instanceof SupportAccess ? [
                'id' => $impersonation->getId(),
                'mode' => $impersonation->getMode(),
                'expiresAt' => Wire::iso($impersonation->getExpiresAt()),
                'reason' => $impersonation->getReason(),
                'operator' => ['id' => $impersonation->getOperator()?->getId(), 'name' => $impersonation->getOperator()?->getName()],
            ] : null,
            'operatorRole' => $this->operatorRole($user),
            'capabilities' => $user->isOperator() ? $this->operatorCapabilities($user) : [],
        ];
    }

    /** @return list<string> what the role of the operator holds (ADR-0021) */
    private function operatorCapabilities(User $user): array
    {
        $grants = $user->grants();

        return array_values(array_filter(Capabilities::forRole(Role::Operator), static fn (string $c) => $grants->has($c)));
    }

    /** @return array{id: string, name: string, builtin: bool}|null */
    private function operatorRole(User $user): ?array
    {
        foreach ($user->getMemberships() as $m) {
            if ($m->isActive() && $m->getRole() === Role::Operator) {
                $role = \App\Team\OperatorTeamController::roleOf($m);

                return ['id' => $role['id'], 'name' => $role['name'], 'builtin' => $role['builtin']];
            }
        }

        return null;
    }
}
