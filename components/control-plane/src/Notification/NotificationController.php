<?php

declare(strict_types=1);

namespace App\Notification;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Entity\Subscription;
use App\Entity\User;
use App\Entity\Webhook;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class NotificationController extends ApiController
{
    public function __construct(private readonly NotificationFeed $feed, private readonly EntityManagerInterface $em)
    {
    }

    #[Op('GET', '/notifications', 'listNotifications')]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $page = Page::from($request);
        $sort = $page->sortField(['createdAt', 'severity'], '-createdAt');
        $items = $this->feed->for($user, $request->query->getBoolean('unread'), $request->query->get('subscriptionId'), $this->enum($request, 'severity', array_keys(NotificationSettings::SEVERITIES)), $this->enum($request, 'category', NotificationCategories::ALL));
        if ($sort !== '-createdAt') {
            $rank = NotificationSettings::SEVERITIES;
            $dir = str_starts_with($sort, '-') ? -1 : 1;
            usort($items, static fn (array $a, array $b) => $dir * match (ltrim($sort, '-')) {
                'severity' => $rank[$a['severity']] <=> $rank[$b['severity']],
                default => strcmp($a['createdAt'], $b['createdAt']),
            });
        }

        return $this->json($page->slice($items, static fn (array $n) => $n['key'].' '.json_encode($n['params'])));
    }

    #[Op('POST', '/notifications/read-all', 'markAllNotificationsRead')]
    public function readAll(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json(['marked' => $this->feed->markAllRead($user, $request->query->get('subscriptionId'), $this->enum($request, 'severity', array_keys(NotificationSettings::SEVERITIES)), $this->enum($request, 'category', NotificationCategories::ALL))]);
    }

    #[Op('POST', '/notifications/{notificationId}/read', 'markNotificationRead')]
    public function read(string $notificationId, #[CurrentUser] User $user): Response
    {
        $this->feed->markRead($user, $notificationId) || throw ProblemException::notFound('notification.not_found');

        return new Response(status: 204);
    }

    #[Op('GET', '/me/notification-settings', 'getNotificationSettings')]
    public function settings(#[CurrentUser] User $user): JsonResponse
    {
        return $this->json($this->settingsOf($user));
    }

    #[Op('PUT', '/me/notification-settings', 'setNotificationSettings')]
    public function saveSettings(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $user->setNotificationSettings(NotificationSettings::validate(Body::from($request)->all()));
        $this->em->flush();

        return $this->json($this->settingsOf($user));
    }

    /** @param list<string> $allowed */
    private function enum(Request $request, string $name, array $allowed): ?string
    {
        $value = $request->query->get($name);
        $value === null && $value = null;

        return $value === null || $value === '' ? null : (in_array($value, $allowed, true) ? $value : throw ProblemException::invalid($name, 'one of: '.implode(', ', $allowed)));
    }

    /** @return array<string, mixed> */
    private function settingsOf(User $user): array
    {
        $grants = $user->grants();
        $webhooks = array_filter(
            $this->em->getRepository(Webhook::class)->findBy([], ['createdAt' => 'ASC']),
            fn (Webhook $w) => $w->getSubscriptionId() === null
                ? $grants->operator
                : $grants->has('webhook.manage', $this->em->find(Subscription::class, $w->getSubscriptionId())),
        );

        return NotificationSettings::from($user->getNotificationSettings()) + ['webhooks' => array_map(static fn (Webhook $w) => $w->toArray(), array_values($webhooks))];
    }
}
