<?php

declare(strict_types=1);

namespace App\Api;

use App\Audit\Audit;
use App\Entity\Project;
use App\Entity\User;
use App\Entity\Webhook;
use App\Notification\Delivery\UnsafeWebhookUrl;
use App\Notification\Delivery\UrlGuard;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Webhooks per project (project.manage) and platform-wide (operators). Format: contracts/webhooks.md */
final class WebhookController extends ApiController
{
    private const MAX_PER_SCOPE = 20;

    public function __construct(
        private readonly Access $access,
        private readonly EntityManagerInterface $em,
        private readonly UrlGuard $guard,
        private readonly Audit $audit,
    ) {
    }

    #[Route('/projects/{projectId}/webhooks', methods: 'GET')]
    public function listForProject(string $projectId): JsonResponse
    {
        $project = $this->access->load(Project::class, $projectId, 'project.manage');

        return $this->listScope($project->getId());
    }

    #[Route('/projects/{projectId}/webhooks', methods: 'POST')]
    public function createForProject(string $projectId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $project = $this->access->load(Project::class, $projectId, 'project.manage');

        return $this->create($request, $user, $project->getId());
    }

    #[Route('/projects/{projectId}/webhooks/{webhookId}', methods: 'DELETE')]
    public function deleteForProject(string $projectId, string $webhookId, #[CurrentUser] User $user): Response
    {
        $project = $this->access->load(Project::class, $projectId, 'project.manage');

        return $this->delete($webhookId, $project->getId(), $user);
    }

    #[Route('/system/webhooks', methods: 'GET')]
    public function listSystem(): JsonResponse
    {
        $this->access->require('system.read');

        return $this->listScope(null);
    }

    #[Route('/system/webhooks', methods: 'POST')]
    public function createSystem(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->access->require('system.update');

        return $this->create($request, $user, null);
    }

    #[Route('/system/webhooks/{webhookId}', methods: 'DELETE')]
    public function deleteSystem(string $webhookId, #[CurrentUser] User $user): Response
    {
        $this->access->require('system.update');

        return $this->delete($webhookId, null, $user);
    }

    private function listScope(?string $projectId): JsonResponse
    {
        $hooks = $this->em->getRepository(Webhook::class)->findBy(['projectId' => $projectId], ['createdAt' => 'ASC']);

        return $this->json(array_map(static fn (Webhook $w) => $w->toArray(), $hooks));
    }

    private function create(Request $request, User $user, ?string $projectId): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            throw new ProblemException(400, 'request.invalid_json');
        }
        $url = $data['url'] ?? null;
        if (!is_string($url) || $url === '' || strlen($url) > 2048) {
            throw ProblemException::invalid('url', 'https URL');
        }
        $events = $data['events'] ?? null;
        if (!is_array($events) || !array_is_list($events) || $events === [] || count($events) > 20) {
            throw ProblemException::invalid('events', 'list of 1-20 event keys');
        }
        foreach ($events as $event) {
            if (!is_string($event) || !preg_match('/^(\*|[a-z][a-z0-9_]*(\.[a-z0-9_]+)*(\.\*)?)$/', $event)) {
                throw ProblemException::invalid('events', 'keys like update.applied, prefixes like update.* or *');
            }
        }
        try {
            $this->guard->check($url);
        } catch (UnsafeWebhookUrl $e) {
            throw new ProblemException(422, 'webhook.url_forbidden', ['reason' => $e->reason]);
        }
        if ($this->em->getRepository(Webhook::class)->count(['projectId' => $projectId]) >= self::MAX_PER_SCOPE) {
            throw new ProblemException(409, 'webhook.limit_reached');
        }

        $secret = 'whsec_'.bin2hex(random_bytes(24));
        $webhook = new Webhook($projectId, $url, $secret, array_values(array_unique($events)));
        $this->em->persist($webhook);
        $this->audit->record($user->getEmail(), 'webhook.create', $projectId ?? 'system', ['webhookId' => $webhook->getId(), 'url' => $url]);
        $this->em->flush();

        return $this->json($webhook->toArray() + ['secret' => $secret], 201);
    }

    private function delete(string $webhookId, ?string $projectId, User $user): Response
    {
        $webhook = $this->em->getRepository(Webhook::class)->findOneBy(['id' => $webhookId, 'projectId' => $projectId])
            ?? throw ProblemException::notFound('webhook.not_found');
        $this->audit->record($user->getEmail(), 'webhook.delete', $projectId ?? 'system', ['webhookId' => $webhookId]);
        $this->em->remove($webhook);
        $this->em->flush();

        return new Response(status: 204);
    }
}
