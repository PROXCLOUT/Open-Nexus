<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * One chat tab of the assistant. It belongs to ONE user and nobody else can read it (no operator override, no customer sharing); it is not a `Scoped`
 * resource on purpose: the only check is `userId`. Kept for 30 days after the last message, at most 10 per user.
 */
#[ORM\Entity]
#[ORM\Table(name: 'assistant_conversations')]
#[ORM\Index(columns: ['user_id', 'updated_at'])]
class AssistantConversation
{
    public const MAX_PER_USER = 10;
    public const MAX_TURNS = 50;
    public const RETENTION_DAYS = 30;

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /** @var list<array<string, mixed>> `{question, mentions: [{type, id, label}], context, answer: AssistantAnswer}` per turn, oldest first */
    #[ORM\Column(type: 'json')]
    private array $turns = [];

    public function __construct(
        #[ORM\Column(length: 26)]
        private string $userId,
        #[ORM\Column(length: 60, nullable: true)]
        private ?string $title = null,
    ) {
        $this->id = Wire::id();
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function userId(): string
    {
        return $this->userId;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(?string $title): void
    {
        $this->title = $title;
    }

    /** @return list<array<string, mixed>> */
    public function turns(): array
    {
        return $this->turns;
    }

    /** @param array<string, mixed> $turn */
    public function append(array $turn): void
    {
        $this->turns[] = $turn;
        $this->turns = array_slice($this->turns, -self::MAX_TURNS);
        $this->updatedAt = new \DateTimeImmutable();
    }

    /** @return array<string, mixed> */
    public function toArray(bool $withTurns = false): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'createdAt' => Wire::iso($this->createdAt),
            'updatedAt' => Wire::iso($this->updatedAt),
            'turnCount' => count($this->turns),
        ] + ($withTurns ? ['turns' => $this->turns] : []);
    }
}
