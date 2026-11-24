<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\Scoped;
use Doctrine\ORM\Mapping as ORM;

/** A mailbox. Only the argon2id hash of the password is kept (nexusd gets nothing else); the plaintext never touches the database. */
#[ORM\Entity]
#[ORM\Table(name: 'mailboxes')]
#[ORM\UniqueConstraint(columns: ['domain_id', 'local_part'])]
class Mailbox implements Scoped
{
    /** active, disabled, over_quota, blocked_abuse, pending_deletion */
    #[ORM\Column(length: 20)]
    private string $status = 'active';

    #[ORM\Column]
    private int $usedMB = 0;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $passwordHash = null;

    #[ORM\Column]
    private bool $mustChangePassword = false;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastLoginAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $purgeAfter = null;

    /** @var array{enabled: bool, subject: string, body: string, from: string|null, until: string|null} */
    #[ORM\Column(type: 'json')]
    private array $autoresponder = ['enabled' => false, 'subject' => '', 'body' => '', 'from' => null, 'until' => null];

    /** @var list<string> */
    #[ORM\Column(type: 'json')]
    private array $forward = [];

    #[ORM\Column]
    private bool $forwardKeepCopy = true;

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private MailDomain $domain,
        #[ORM\Column(length: 64)]
        private string $localPart,
        #[ORM\Column(length: 80, nullable: true)]
        private ?string $displayName,
        #[ORM\Column]
        private int $quotaMB,
        #[ORM\Column(nullable: true)]
        private ?int $sendLimitPerHour = null,
        #[ORM\Column]
        private bool $enabled = true,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function customerId(): string
    {
        return $this->domain->customerId();
    }

    public function subscriptionId(): ?string
    {
        return $this->domain->subscriptionId();
    }

    public function getDomain(): MailDomain
    {
        return $this->domain;
    }

    public function getLocalPart(): string
    {
        return $this->localPart;
    }

    public function address(): string
    {
        return $this->localPart.'@'.$this->domain->getDomain();
    }

    public function getDisplayName(): ?string
    {
        return $this->displayName;
    }

    public function getQuotaMB(): int
    {
        return $this->quotaMB;
    }

    public function getUsedMB(): int
    {
        return $this->usedMB;
    }

    public function setUsedMB(int $usedMB): void
    {
        $this->usedMB = $usedMB;
        $this->status === 'active' && $usedMB >= $this->quotaMB && $this->status = 'over_quota';
    }

    public function getSendLimitPerHour(): ?int
    {
        return $this->sendLimitPerHour;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isPendingDeletion(): bool
    {
        return $this->status === 'pending_deletion';
    }

    /** @param array{displayName?: string|null, quotaMB?: int, enabled?: bool, sendLimitPerHour?: int|null} $c */
    public function change(array $c): void
    {
        array_key_exists('displayName', $c) && $this->displayName = $c['displayName'];
        $this->quotaMB = $c['quotaMB'] ?? $this->quotaMB;
        array_key_exists('sendLimitPerHour', $c) && $this->sendLimitPerHour = $c['sendLimitPerHour'];
        if (isset($c['enabled'])) {
            $this->enabled = $c['enabled'];
        }
        $this->status = $this->isPendingDeletion() ? $this->status : (!$this->enabled ? 'disabled' : ($this->usedMB >= $this->quotaMB ? 'over_quota' : 'active'));
    }

    public function setPasswordHash(string $hash, bool $mustChange): void
    {
        [$this->passwordHash, $this->mustChangePassword] = [$hash, $mustChange];
    }

    public function getPasswordHash(): ?string
    {
        return $this->passwordHash;
    }

    /** @return array<string, mixed> */
    public function getAutoresponder(): array
    {
        return $this->autoresponder;
    }

    /** @param array<string, mixed> $autoresponder */
    public function setAutoresponder(array $autoresponder): void
    {
        $this->autoresponder = $autoresponder + $this->autoresponder;
    }

    /** @return array{enabled: bool, destinations: list<string>, keepCopy: bool} */
    public function getForward(): array
    {
        return ['enabled' => $this->forward !== [], 'destinations' => $this->forward, 'keepCopy' => $this->forwardKeepCopy];
    }

    /** @param list<string> $destinations empty = forwarding off */
    public function setForward(array $destinations, bool $keepCopy): void
    {
        [$this->forward, $this->forwardKeepCopy] = [$destinations, $keepCopy];
    }

    public function markDeleted(\DateTimeImmutable $purgeAfter): void
    {
        $this->status = 'pending_deletion';
        $this->purgeAfter = $purgeAfter;
    }

    public function getPurgeAfter(): ?\DateTimeImmutable
    {
        return $this->purgeAfter;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'mailDomainId' => $this->domain->getId(), 'address' => $this->address(), 'displayName' => $this->displayName, 'status' => $this->status, 'enabled' => $this->enabled,
            'quotaMB' => $this->quotaMB, 'usedMB' => $this->usedMB, 'sendLimitPerHour' => $this->sendLimitPerHour, 'passwordSet' => $this->passwordHash !== null,
            'mustChangePassword' => $this->mustChangePassword, 'lastLoginAt' => Wire::iso($this->lastLoginAt), 'purgeAfter' => Wire::iso($this->purgeAfter), 'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
