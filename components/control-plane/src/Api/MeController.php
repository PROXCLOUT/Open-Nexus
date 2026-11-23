<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\User;
use App\Security\Capabilities;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class MeController
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    #[Route('/me', methods: 'GET')]
    public function show(#[CurrentUser] User $user): JsonResponse
    {
        return new JsonResponse($this->profile($user));
    }

    #[Route('/me', methods: 'PATCH')]
    public function update(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $body = Body::from($request);
        if ($name = $body->optionalString('name', 1, 255)) {
            $user->setName($name);
        }
        if ($locale = $body->optionalString('locale')) {
            in_array($locale, LocaleResolver::LOCALES, true) || throw ProblemException::invalid('locale', 'one of: '.implode(', ', LocaleResolver::LOCALES));
            $user->setLocale($locale);
        }
        $this->em->flush();

        return new JsonResponse($this->profile($user));
    }

    private function profile(User $user): array
    {
        $memberships = [];
        $capabilities = [];
        foreach ($user->getMemberships() as $membership) {
            $memberships[] = ['projectId' => $membership->getProject()?->getId(), 'role' => $membership->getRole()->value];
            if ($membership->getProject() === null) {
                $capabilities = [...$capabilities, ...Capabilities::forRole($membership->getRole())];
            }
        }

        return [
            'id' => $user->getId(),
            'email' => $user->getEmail(),
            'name' => $user->getName(),
            'locale' => $user->getLocale(),
            'memberships' => $memberships,
            'capabilities' => array_values(array_unique($capabilities)),
        ];
    }
}
