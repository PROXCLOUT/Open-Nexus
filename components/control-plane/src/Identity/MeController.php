<?php

declare(strict_types=1);

namespace App\Identity;

use App\Api\Body;
use App\Api\LocaleResolver;
use App\Api\Op;
use App\Api\ProblemException;
use App\Entity\User;
use App\Security\Capabilities;
use App\Security\Role;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class MeController
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    #[Op('GET', '/me', 'getMe')]
    public function show(#[CurrentUser] User $user): JsonResponse
    {
        return new JsonResponse($this->profile($user));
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
            } + ['capabilities' => Capabilities::forRole($m->getRole())];
        }

        return [
            'id' => $user->getId(),
            'email' => $user->getEmail(),
            'name' => $user->getName(),
            'locale' => $user->getLocale(),
            'memberships' => $memberships,
            'capabilities' => $user->isOperator() ? Capabilities::forRole(Role::Operator) : [],
        ];
    }
}
