<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\User;
use App\Entity\Webhook;
use App\Notification\NotificationSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class NotificationSettingsController
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    #[Route('/me/notification-settings', methods: 'GET')]
    public function show(#[CurrentUser] User $user): JsonResponse
    {
        return new JsonResponse($this->view($user));
    }

    #[Route('/me/notification-settings', methods: 'PUT')]
    public function update(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        is_array($data) || throw new ProblemException(400, 'request.invalid_json');
        $user->setNotificationSettings(NotificationSettings::validate($data));
        $this->em->flush();

        return new JsonResponse($this->view($user));
    }

    /** @return array<string, mixed> */
    private function view(User $user): array
    {
        // Read-only: webhooks this user may manage (their projects as admin/owner, and platform-wide ones for operators)
        $scopes = array_map(static fn ($p) => $p->getId(), array_filter($user->projects(), static fn ($p) => $user->isGranted('project.manage', $p)));
        $webhooks = [];
        foreach ($this->em->getRepository(Webhook::class)->findBy([], ['createdAt' => 'ASC']) as $webhook) {
            if (in_array($webhook->getProjectId(), $scopes, true) || ($webhook->getProjectId() === null && $user->isGranted('system.read'))) {
                $webhooks[] = $webhook->toArray();
            }
        }

        return NotificationSettings::from($user->getNotificationSettings()) + ['webhooks' => $webhooks];
    }
}
