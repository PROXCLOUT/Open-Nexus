<?php

declare(strict_types=1);

namespace App\Ai\Assistant;

use App\Api\ProblemException;
use App\Entity\AssistantConversation;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/** Access to and appending of the chat tabs. The only access rule: it is the person's own (id AND user). */
final readonly class Conversations
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function own(User $user, string $id): AssistantConversation
    {
        $c = $this->em->find(AssistantConversation::class, $id);

        return $c !== null && $c->userId() === $user->getId() ? $c : throw ProblemException::notFound('assistant.conversation_not_found');
    }

    /** Conversations that saw no message for 30 days are gone */
    public function prune(): void
    {
        $this->em->createQuery('DELETE FROM '.AssistantConversation::class.' c WHERE c.updatedAt < :t')
            ->setParameter('t', new \DateTimeImmutable('-'.AssistantConversation::RETENTION_DAYS.' days'))->execute();
    }

    /**
     * @param array<string, mixed> $scope  the request's `context` and `mentions` (kept with the turn, so a tab keeps its own context)
     * @param array<string, mixed> $answer the finished `AssistantAnswer`
     */
    public function append(AssistantConversation $c, string $question, array $scope, array $answer): void
    {
        $mentions = [];
        foreach (is_array($scope['mentions'] ?? null) ? $scope['mentions'] : [] as $m) {
            is_array($m) && $mentions[] = ['type' => (string) $m['type'], 'id' => (string) $m['id'], 'label' => mb_substr(is_string($m['label'] ?? null) ? $m['label'] : '', 0, 80)];
        }
        $context = array_intersect_key($scope, array_flip(['serviceId', 'subscriptionId', 'jobId', 'view']));
        $c->append(['question' => $question, 'mentions' => $mentions, 'context' => (object) $context, 'answer' => $answer]);
        $c->getTitle() === null && $c->setTitle(mb_substr(trim($question), 0, 40));
        $this->em->flush();
    }
}
