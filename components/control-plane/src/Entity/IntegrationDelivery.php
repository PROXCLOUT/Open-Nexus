<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** One request to an inbound route, accepted or not. The payload is stored redacted and cut (contracts/integrations.md, section 3). */
#[ORM\Entity]
#[ORM\Table(name: 'integration_deliveries')]
#[ORM\Index(columns: ['integration_id', 'received_at'])]
#[ORM\Index(columns: ['integration_id', 'route_key', 'dedupe_key'])]
class IntegrationDelivery
{
    #[ORM\Id, ORM\Column(length: 26)]
    public string $id;

    #[ORM\Column]
    public \DateTimeImmutable $receivedAt;

    #[ORM\Column(length: 12)]
    public string $status = 'received';

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json')]
    public array $verification = ['result' => 'ok'];

    #[ORM\Column(length: 200, nullable: true)]
    public ?string $dedupeKey = null;

    #[ORM\Column(length: 26, nullable: true)]
    public ?string $duplicateOf = null;

    #[ORM\Column(length: 160, nullable: true)]
    public ?string $eventKey = null;

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    public ?array $error = null;

    #[ORM\Column(length: 45, nullable: true)]
    public ?string $sourceIp = null;

    #[ORM\Column(length: 64)]
    public string $requestId = '';

    #[ORM\Column]
    public int $sizeBytes = 0;

    #[ORM\Column(nullable: true)]
    public ?int $durationMs = null;

    #[ORM\Column(length: 26, nullable: true)]
    public ?string $redeliveryOf = null;

    /** @var array<string, mixed>|null redacted `{truncated, sha256, headers, body}` */
    #[ORM\Column(type: 'json', nullable: true)]
    public ?array $payload = null;

    /** Raw body (encrypted, up to 16 KiB) kept only so the delivery can be repeated; removed with the delivery */
    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $rawEnc = null;

    public function __construct(
        #[ORM\Column(length: 26)]
        public string $integrationId,
        #[ORM\Column(length: 31)]
        public string $routeKey,
    ) {
        $this->id = Wire::id();
        $this->receivedAt = new \DateTimeImmutable();
    }
}
