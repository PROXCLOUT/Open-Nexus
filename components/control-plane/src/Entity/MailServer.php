<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A mail server: the cell `p-mail` on a node (`local-cell`, `remote-node`) or an external provider. Operators manage it; relay credentials are write-only. */
#[ORM\Entity]
#[ORM\Table(name: 'mail_servers')]
class MailServer
{
    public const TYPES = ['local-cell', 'remote-node', 'external-provider'];

    /** provisioning, online, degraded, offline, error */
    #[ORM\Column(length: 20)]
    private string $status = 'provisioning';

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $diagnosis = null;

    /** @var array{role: string, peerServerId: string|null, status: string, lagSeconds: int|null, lastSyncAt: string|null} */
    #[ORM\Column(type: 'json')]
    private array $replication = ['role' => 'none', 'peerServerId' => null, 'status' => 'off', 'lagSeconds' => null, 'lastSyncAt' => null];

    /** @var array{status: string, found: string|null, expected: string} */
    #[ORM\Column(type: 'json')]
    private array $ptr;

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @param array{mode: string, host: string|null, port: int|null, username: string|null, password: string|null} $relay `password` is encrypted */
    public function __construct(
        #[ORM\Column(length: 80)]
        private string $name,
        #[ORM\Column(length: 20)]
        private string $type,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $nodeId,
        #[ORM\Column(length: 253)]
        private string $hostname,
        #[ORM\Column(type: 'json')]
        private array $relay,
        #[ORM\Column]
        private int $sendLimitPerHour = 500,
        #[ORM\Column]
        private bool $managedMailboxes = true,
        #[ORM\Column]
        private bool $isDefault = false,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
        $this->ptr = ['status' => 'unknown', 'found' => null, 'expected' => $hostname];
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getNodeId(): ?string
    {
        return $this->nodeId;
    }

    public function getHostname(): string
    {
        return $this->hostname;
    }

    public function isDefault(): bool
    {
        return $this->isDefault;
    }

    public function isManaged(): bool
    {
        return $this->managedMailboxes;
    }

    public function isExternal(): bool
    {
        return $this->type === 'external-provider';
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
    }

    /** @param array<string, mixed>|null $diagnosis */
    public function setDiagnosis(?array $diagnosis): void
    {
        $this->diagnosis = $diagnosis;
    }

    /** @return array<string, mixed> */
    public function getRelay(): array
    {
        return $this->relay;
    }

    public function getSendLimit(): int
    {
        return $this->sendLimitPerHour;
    }

    /** @param array<string, mixed>|null $relay */
    public function change(?string $name, ?string $hostname, ?array $relay, ?int $limit, ?bool $default): void
    {
        $this->name = $name ?? $this->name;
        if ($hostname !== null) {
            $this->hostname = $hostname;
            $this->ptr['expected'] = $hostname;
        }
        $this->relay = $relay ?? $this->relay;
        $this->sendLimitPerHour = $limit ?? $this->sendLimitPerHour;
        $this->isDefault = $default ?? $this->isDefault;
    }

    /** @return array<string, mixed> */
    public function getReplication(): array
    {
        return $this->replication;
    }

    /** @param array<string, mixed> $replication */
    public function setReplication(array $replication): void
    {
        $this->replication = $replication + $this->replication;
    }

    /** @param array{status: string, found: string|null} $ptr */
    public function setPtr(array $ptr): void
    {
        $this->ptr = $ptr + $this->ptr;
    }

    /** @return array<string, mixed> */
    public function toArray(int $domainCount): array
    {
        $relay = $this->relay;
        $relay = ['mode' => $relay['mode'], 'host' => $relay['host'], 'port' => $relay['port'], 'username' => $relay['username'], 'passwordSet' => ($relay['password'] ?? null) !== null];

        return [
            'id' => $this->id, 'name' => $this->name, 'type' => $this->type, 'nodeId' => $this->nodeId, 'hostname' => $this->hostname, 'publicIp' => null, 'status' => $this->status,
            'diagnosis' => $this->diagnosis, 'engine' => $this->isExternal() ? 'external' : 'postfix-dovecot', 'relay' => $relay, 'sendLimitPerHour' => $this->sendLimitPerHour,
            'managedMailboxes' => $this->managedMailboxes, 'isDefault' => $this->isDefault, 'ptr' => $this->ptr, 'replication' => $this->replication, 'domainCount' => $domainCount,
            'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
