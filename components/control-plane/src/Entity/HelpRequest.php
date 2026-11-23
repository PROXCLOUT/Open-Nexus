<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\Scoped;
use Doctrine\ORM\Mapping as ORM;

/** A customer's "something is wrong". The technical context is for operators only (never in toArray()). */
#[ORM\Entity]
#[ORM\Table(name: 'help_requests')]
class HelpRequest implements Scoped
{
    public const STATUSES = ['open', 'in_progress', 'resolved'];

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    /** open, in_progress, resolved */
    #[ORM\Column(length: 20)]
    private string $status = 'open';

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $reply = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /** @param array<string, mixed> $context captured server-side; logs are stored as plain text, never interpreted */
    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Subscription $subscription,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $serviceId,
        #[ORM\Column(length: 255)]
        private string $createdBy,
        #[ORM\Column(length: 120)]
        private string $subject,
        #[ORM\Column(type: 'text')]
        private string $message,
        #[ORM\Column(type: 'json')]
        private array $context,
    ) {
        $this->id = Wire::id();
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function customerId(): string
    {
        return $this->subscription->customerId();
    }

    public function subscriptionId(): ?string
    {
        return $this->subscription->getId();
    }

    public function getSubscription(): Subscription
    {
        return $this->subscription;
    }

    public function getSubject(): string
    {
        return $this->subject;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    /** @return bool whether anything changed */
    public function update(string $status, ?string $reply): bool
    {
        $changed = $status !== $this->status || ($reply !== null && $reply !== $this->reply);
        $this->status = $status;
        $this->reply = $reply ?? $this->reply;
        if ($changed) {
            $this->updatedAt = new \DateTimeImmutable();
        }

        return $changed;
    }

    /** Customer view: no context */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'subscriptionId' => $this->subscription->getId(),
            'serviceId' => $this->serviceId,
            'subject' => $this->subject,
            'message' => $this->message,
            'status' => $this->status,
            'reply' => $this->reply,
            'createdAt' => Wire::iso($this->createdAt),
            'updatedAt' => Wire::iso($this->updatedAt),
        ];
    }

    /** Operator view (`help.manage`) */
    public function toOperatorArray(): array
    {
        return $this->toArray() + [
            'customerId' => $this->subscription->customerId(),
            'customerName' => $this->subscription->getCustomer()->getName(),
            'subscriptionName' => $this->subscription->getName(),
            'createdBy' => $this->createdBy,
            'context' => Wire::object($this->context),
        ];
    }
}
