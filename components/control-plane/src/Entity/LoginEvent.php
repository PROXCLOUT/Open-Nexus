<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** One sign-in attempt of a person (success, wrong password, wrong second factor, blocked): `GET /me/login-history`. */
#[ORM\Entity]
#[ORM\Table(name: 'login_events')]
#[ORM\Index(columns: ['user_id', 'at'])]
class LoginEvent
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $at;

    /** @param array<string, string|null> $device */
    public function __construct(
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $userId,
        /** success | failed | mfa_failed | blocked */
        #[ORM\Column(length: 12)]
        private string $result,
        /** password | passkey | totp | recovery */
        #[ORM\Column(length: 12)]
        private string $method,
        #[ORM\Column(length: 45)]
        private string $ip,
        #[ORM\Column(type: 'json')]
        private array $device,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $sessionId = null,
        #[ORM\Column(length: 100, nullable: true)]
        private ?string $reason = null,
    ) {
        $this->id = Wire::id();
        $this->at = new \DateTimeImmutable();
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'at' => Wire::iso($this->at),
            'result' => $this->result,
            'method' => $this->method,
            'ip' => $this->ip,
            'device' => Wire::object($this->device),
            'sessionId' => $this->sessionId,
            'reason' => $this->reason,
        ];
    }
}
