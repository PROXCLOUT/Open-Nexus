<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'audit_entries')]
class AuditEntry
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $at;

    public function __construct(
        #[ORM\Column(length: 255)]
        private string $actor,
        #[ORM\Column(length: 100)]
        private string $action,
        #[ORM\Column(length: 255)]
        private string $target,
        #[ORM\Column(type: 'json')]
        private array $params = [],
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $customerId = null,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $subscriptionId = null,
    ) {
        $this->id = Wire::id();
        $this->at = new \DateTimeImmutable();
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'at' => Wire::iso($this->at),
            'actor' => $this->actor,
            'action' => $this->action,
            'target' => $this->target,
            'customerId' => $this->customerId,
            'subscriptionId' => $this->subscriptionId,
            'params' => Wire::object($this->params),
        ];
    }
}
