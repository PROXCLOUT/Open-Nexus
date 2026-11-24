<?php

declare(strict_types=1);

namespace App\Hosting\DbAdmin;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\ProblemException;
use App\Entity\Service;
use App\Entity\User;
use App\Security\Access;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** phpMyAdmin / Adminer in the browser (see `DatabaseAdminSessions`). Re-authentication and the support grant for operators come from the contract flags. */
final class DatabaseAdminController extends ApiController
{
    public function __construct(private readonly Access $access, private readonly DatabaseAdminSessions $sessions)
    {
    }

    #[Op('POST', '/services/{serviceId}/database/admin-session', 'createDatabaseAdminSession', 'database.admin')]
    public function create(string $serviceId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $service = $this->access->load(Service::class, $serviceId);
        $b = Body::from($request);
        $tool = $b->optionalString('tool', 1, 20);
        $tool === null || in_array($tool, ['phpmyadmin', 'adminer'], true) || throw ProblemException::invalid('tool', 'one of: phpmyadmin, adminer');
        $started = $this->sessions->start($service, $user, $tool, $b->optionalBool('readOnly') ?? false);

        return $this->json($started['session']->toArray($started['url']), 201);
    }

    #[Op('DELETE', '/services/{serviceId}/database/admin-session', 'deleteDatabaseAdminSession', 'database.admin')]
    public function delete(string $serviceId, #[CurrentUser] User $user): Response
    {
        $service = $this->access->load(Service::class, $serviceId);
        $service->isDatabase() || throw ProblemException::conflict('service.kind_invalid');
        $this->sessions->stopActive($service, $user, 'closed');

        return new Response(status: 204);
    }
}
