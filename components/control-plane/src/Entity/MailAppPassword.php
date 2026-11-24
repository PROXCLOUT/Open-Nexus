<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** An app password of a mailbox (one per device or program): only prefix and argon2id hash are kept; the plaintext is shown once at creation. */
#[ORM\Entity]
#[ORM\Table(name: 'mail_app_passwords')]
class MailAppPassword
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Mailbox $mailbox,
        #[ORM\Column(length: 60)]
        private string $name,
        #[ORM\Column(length: 12)]
        private string $prefix,
        #[ORM\Column(type: 'text')]
        private string $hash,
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

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'prefix' => $this->prefix, 'lastUsedAt' => Wire::iso($this->lastUsedAt), 'createdAt' => Wire::iso($this->createdAt)];
    }
}
