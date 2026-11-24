<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * One check result of one monitor at one location. Numbers and an error key only: never a response body, header or text of the target.
 * `(monitor, location, ts)` is unique, so an agent that repeats a batch (Idempotency-Key) changes nothing.
 */
#[ORM\Entity]
#[ORM\Table(name: 'monitor_results')]
#[ORM\UniqueConstraint(columns: ['monitor_id', 'location_id', 'ts'])]
#[ORM\Index(columns: ['ts'])]
class MonitorResult
{
    public const ERRORS = ['timeout', 'dns_failed', 'tls_invalid', 'unexpected_status', 'unexpected_body', 'connection_refused', 'other'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column(length: 26)]
        private string $monitorId,
        #[ORM\Column(length: 26)]
        private string $locationId,
        /** unix seconds */
        #[ORM\Column]
        private int $ts,
        #[ORM\Column]
        private bool $ok,
        #[ORM\Column(nullable: true)]
        private ?int $responseMs = null,
        #[ORM\Column(nullable: true)]
        private ?int $statusCode = null,
        #[ORM\Column(length: 20, nullable: true)]
        private ?string $errorKey = null,
        #[ORM\Column(nullable: true)]
        private ?int $tlsDaysLeft = null,
        /** a run-now check: shown, but never counts towards outages or uptime */
        #[ORM\Column]
        private bool $manual = false,
    ) {
    }

    /** @return array<string, mixed> `MonitorResult` */
    public function toArray(): array
    {
        return [
            'time' => gmdate('Y-m-d\TH:i:s\Z', $this->ts),
            'locationId' => $this->locationId,
            'ok' => $this->ok,
            'responseMs' => $this->responseMs,
            'statusCode' => $this->statusCode,
            'errorKey' => $this->errorKey,
            'tlsDaysLeft' => $this->tlsDaysLeft,
        ];
    }
}
