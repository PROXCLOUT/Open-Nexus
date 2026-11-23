<?php

declare(strict_types=1);

namespace App\Api;

use App\Audit\Audit;
use App\Entity\User;
use App\Update\MaintenanceSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class MaintenanceController extends ApiController
{
    public function __construct(
        private readonly Access $access,
        private readonly MaintenanceSettings $settings,
        private readonly Audit $audit,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('/system/maintenance', methods: 'GET')]
    public function show(): JsonResponse
    {
        $this->access->require('system.read');

        return $this->json($this->settings->get());
    }

    #[Route('/system/maintenance', methods: 'PUT')]
    public function update(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->access->require('system.update');
        $data = json_decode($request->getContent(), true);
        is_array($data) || throw new ProblemException(400, 'request.invalid_json');
        $saved = $this->settings->save($data);
        $this->audit->record($user->getEmail(), 'system.maintenance.update', 'host', $saved);
        $this->em->flush();

        return $this->json($saved);
    }
}
