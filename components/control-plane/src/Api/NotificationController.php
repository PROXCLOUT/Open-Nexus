<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\User;
use App\Notification\NotificationFeed;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class NotificationController
{
    public function __construct(private readonly NotificationFeed $feed)
    {
    }

    #[Route('/notifications', methods: 'GET')]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return new JsonResponse($this->feed->for($user, $request->query->getBoolean('unread')));
    }

    #[Route('/notifications/{notificationId}/read', methods: 'POST')]
    public function read(string $notificationId, #[CurrentUser] User $user): Response
    {
        $this->feed->markRead($user, $notificationId) || throw ProblemException::notFound('notification.not_found');

        return new Response(status: 204);
    }
}
