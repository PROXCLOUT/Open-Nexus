<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A one-time webmail sign-in (Roundcube SSO). Only the SHA-256 of the token is stored; the mailbox password is never involved. */
#[ORM\Entity]
#[ORM\Table(name: 'mail_webmail_sessions')]
#[ORM\Index(columns: ['mailbox_id'])]
#[ORM\UniqueConstraint(columns: ['token_hash'])]
class MailWebmailSession
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $usedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Mailbox $mailbox,
        #[ORM\Column(length: 26)]
        private string $userId,
        #[ORM\Column(length: 64)]
        private string $tokenHash,
        #[ORM\Column]
        private \DateTimeImmutable $expiresAt,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getMailbox(): Mailbox
    {
        return $this->mailbox;
    }

    public function getUserId(): string
    {
        return $this->userId;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function isUsable(?\DateTimeImmutable $now = null): bool
    {
        return $this->usedAt === null && $this->expiresAt > ($now ?? new \DateTimeImmutable());
    }

    public function markUsed(): void
    {
        $this->usedAt = new \DateTimeImmutable();
    }
}
