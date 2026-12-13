<?php

declare(strict_types=1);

namespace App\Service;

use App\Api\ApiController;
use App\Api\Op;
use App\Entity\Environment;
use App\Entity\Service;
use App\Entity\User;
use App\Project\Environments;
use App\Security\Access;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Deploy key of a service with a private GitHub repository (ADR-0031): show the public key, rotate, delete, check the connection. */
final class PrivateGitController extends ApiController
{
    public function __construct(private readonly Access $access, private readonly PrivateGit $privateGit)
    {
    }

    #[Op('GET', '/environments/{environmentId}/private-git', 'getEnvironmentPrivateGit', 'service.read')]
    public function availability(string $environmentId): JsonResponse
    {
        return $this->json($this->privateGit->availability($this->access->load(Environment::class, $environmentId)));
    }

    #[Op('GET', '/services/{serviceId}/git-key', 'getServiceGitKey', 'service.read')]
    public function show(string $serviceId, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json($this->privateGit->show($this->service($serviceId), $user->getEmail()));
    }

    #[Op('POST', '/services/{serviceId}/git-key/rotate', 'rotateServiceGitKey', 'service.manage')]
    public function rotate(string $serviceId, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json($this->privateGit->rotate($this->service($serviceId), $user->getEmail()));
    }

    #[Op('DELETE', '/services/{serviceId}/git-key', 'deleteServiceGitKey', 'service.manage')]
    public function delete(string $serviceId, #[CurrentUser] User $user): Response
    {
        $this->privateGit->delete($this->service($serviceId), $user->getEmail());

        return new Response(status: 204);
    }

    #[Op('POST', '/services/{serviceId}/git-key/check', 'checkServiceGitKey', 'service.manage')]
    public function check(string $serviceId, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json($this->privateGit->check($this->service($serviceId), $user->getEmail()));
    }

    private function service(string $serviceId): Service
    {
        $service = $this->access->load(Service::class, $serviceId);
        Environments::assertUsable($service->getEnvironment());

        return $service;
    }
}
