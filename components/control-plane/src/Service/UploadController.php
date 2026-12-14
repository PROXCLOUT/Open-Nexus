<?php

declare(strict_types=1);

namespace App\Service;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\ProblemException;
use App\Entity\Service;
use App\Entity\User;
use App\Project\Environments;
use App\Security\Access;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Archives of uploaded Node.js apps: the address for the upload and a look into the archive before the deployment starts. */
final class UploadController extends ApiController
{
    public function __construct(private readonly Access $access, private readonly UploadPackages $packages)
    {
    }

    #[Op('POST', '/services/{serviceId}/upload-link', 'createServiceUpload', 'service.deploy')]
    public function link(string $serviceId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $service = $this->upload($serviceId);
        $b = Body::from($request);

        return $this->json($this->packages->link($service, $b->string('fileName', 1, 255), $b->optionalInt('sizeBytes', 0, PHP_INT_MAX), $user));
    }

    #[Op('GET', '/services/{serviceId}/uploads/{uploadId}', 'inspectServiceUpload', 'service.deploy')]
    public function inspect(string $serviceId, string $uploadId): JsonResponse
    {
        return $this->json($this->packages->inspect($this->upload($serviceId), $uploadId));
    }

    private function upload(string $serviceId): Service
    {
        $service = $this->access->load(Service::class, $serviceId);
        ServiceSpec::isUpload($service) || throw ProblemException::conflict('service.kind_invalid');
        Environments::assertUsable($service->getEnvironment());

        return $service;
    }
}
