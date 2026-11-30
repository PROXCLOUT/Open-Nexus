<?php

declare(strict_types=1);

namespace App\Ai\Assistant;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\ProblemException;
use App\Entity\AssistantConversation;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The chat tabs of the assistant (`/assistant/conversations`): list, open, rename and close. Messages are appended by the server when an answer is
 * finished (`askAssistant`/`askAssistantStream` with `conversationId`). A conversation is private to its user: every lookup is by id AND user, so a
 * foreign id answers 404 like an unknown one, for operators too.
 */
final class ConversationController extends ApiController
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Conversations $conversations)
    {
    }

    #[Op('GET', '/assistant/conversations', 'listAssistantConversations', 'ai.use')]
    public function list(#[CurrentUser] User $user): JsonResponse
    {
        $this->conversations->prune();
        $items = $this->em->getRepository(AssistantConversation::class)->findBy(['userId' => $user->getId()], ['updatedAt' => 'DESC'], AssistantConversation::MAX_PER_USER);

        return $this->json(['items' => array_map(static fn (AssistantConversation $c) => $c->toArray(), $items)]);
    }

    #[Op('POST', '/assistant/conversations', 'createAssistantConversation', 'ai.use')]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->conversations->prune();
        $title = Body::from($request)->optionalString('title', 1, 60);
        $open = $this->em->getRepository(AssistantConversation::class)->count(['userId' => $user->getId()]);
        $open < AssistantConversation::MAX_PER_USER || throw ProblemException::conflict('assistant.conversation_limit', ['max' => AssistantConversation::MAX_PER_USER]);
        $this->em->persist($c = new AssistantConversation($user->getId(), $title));
        $this->em->flush();

        return $this->json($c->toArray(true), 201);
    }

    #[Op('GET', '/assistant/conversations/{conversationId}', 'getAssistantConversation', 'ai.use')]
    public function show(string $conversationId, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json($this->conversations->own($user, $conversationId)->toArray(true));
    }

    #[Op('PATCH', '/assistant/conversations/{conversationId}', 'renameAssistantConversation', 'ai.use')]
    public function rename(string $conversationId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $c = $this->conversations->own($user, $conversationId);
        $c->setTitle(Body::from($request)->string('title', 1, 60));
        $this->em->flush();

        return $this->json($c->toArray());
    }

    #[Op('DELETE', '/assistant/conversations/{conversationId}', 'deleteAssistantConversation', 'ai.use')]
    public function delete(string $conversationId, #[CurrentUser] User $user): JsonResponse
    {
        $this->em->remove($this->conversations->own($user, $conversationId));
        $this->em->flush();

        return new JsonResponse(null, 204);
    }
}
