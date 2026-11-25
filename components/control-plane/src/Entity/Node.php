<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * One nexusd instance (a server). The local node talks over `endpoint` (Unix socket or loopback), workers over WireGuard.
 * `publicKey` is the pinned Ed25519 identity from registration: `node.info` must report the same key.
 */
#[ORM\Entity]
#[ORM\Table(name: 'nodes')]
class Node
{
    public const ROLES = ['web', 'mail', 'db', 'backup', 'build', 'ai'];
    /** After this many failed polls in a row the node counts as offline */
    public const MAX_MISSED_POLLS = 3;

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    /** joining, online, offline, draining */
    #[ORM\Column(length: 20)]
    private string $status;

    /** @var array<string, mixed> last `node.info` and `host.health` */
    #[ORM\Column(type: 'json')]
    private array $info = [];

    #[ORM\Column(name: 'public_ipv4', length: 15, nullable: true)]
    private ?string $publicIPv4 = null;

    #[ORM\Column(name: 'public_ipv6', length: 45, nullable: true)]
    private ?string $publicIPv6 = null;

    #[ORM\Column(name: 'public_hostname', length: 253, nullable: true)]
    private ?string $publicHostname = null;

    #[ORM\Column]
    private int $missedPolls = 0;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastSeenAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $joinedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @param list<string> $roles */
    public function __construct(
        #[ORM\Column(length: 60, unique: true)]
        private string $name,
        #[ORM\Column(type: 'simple_array')]
        private array $roles,
        /** `http://host:port` or `unix:///path` */
        #[ORM\Column(length: 255)]
        private string $endpoint,
        #[ORM\Column]
        private bool $local = false,
        /** Pinned Ed25519 identity (SPKI PEM); null for nodes that never registered (local, dev) */
        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $publicKey = null,
        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $wireguardPublicKey = null,
        /** Address inside the WireGuard network, e.g. 10.77.0.5 */
        #[ORM\Column(length: 45, nullable: true, unique: true)]
        private ?string $wireguardAddress = null,
        string $status = 'online',
    ) {
        $this->id = Wire::id();
        $this->status = $status;
        $this->createdAt = new \DateTimeImmutable();
        $this->joinedAt = $status === 'online' ? $this->createdAt : null;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** @return list<string> */
    public function getRoles(): array
    {
        return $this->roles;
    }

    public function hasRole(string $role): bool
    {
        return in_array($role, $this->roles, true);
    }

    public function getEndpoint(): string
    {
        return $this->endpoint;
    }

    public function setEndpoint(string $endpoint): void
    {
        $this->endpoint = $endpoint;
    }

    public function isLocal(): bool
    {
        return $this->local;
    }

    public function getPublicKey(): ?string
    {
        return $this->publicKey;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isOnline(): bool
    {
        return $this->status === 'online';
    }

    /** May receive new subscriptions */
    public function canPlace(): bool
    {
        return $this->isOnline() && $this->hasRole('web');
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
        $this->joinedAt ??= $status === 'online' ? new \DateTimeImmutable() : null;
    }

    /** @param list<string> $roles */
    public function rename(string $name, array $roles): void
    {
        $this->name = $name;
        $this->roles = $this->local && !in_array('web', $roles, true) ? [...$roles, 'web'] : $roles; // the local node keeps `web`
    }

    public function getPublicIPv4(): ?string
    {
        return $this->publicIPv4;
    }

    public function getPublicIPv6(): ?string
    {
        return $this->publicIPv6;
    }

    public function getPublicHostname(): ?string
    {
        return $this->publicHostname;
    }

    /** Public addresses for mail and DNS (already validated, see `PublicAddress`); null clears */
    public function setPublicAddress(?string $ipv4, ?string $ipv6, ?string $hostname): void
    {
        $this->publicIPv4 = $ipv4;
        $this->publicIPv6 = $ipv6;
        $this->publicHostname = $hostname;
    }

    public function getMissedPolls(): int
    {
        return $this->missedPolls;
    }

    /** @param array<string, mixed>|null $info null = no answer */
    public function recordPoll(?array $info): void
    {
        if ($info === null) {
            ++$this->missedPolls;

            return;
        }
        $this->missedPolls = 0;
        $this->info = $info;
        $this->lastSeenAt = new \DateTimeImmutable();
    }

    /** `host:port` the other nodes reach this one at; null for the local node (Unix socket) */
    public function address(): ?string
    {
        return $this->local ? null : (parse_url($this->endpoint, PHP_URL_HOST).':'.(parse_url($this->endpoint, PHP_URL_PORT) ?: 7701));
    }

    /** `host:port` a target node pulls cell exports from: over WireGuard for workers, loopback for the local node */
    public function exportAddress(): string
    {
        return str_starts_with($this->endpoint, 'http') ? parse_url($this->endpoint, PHP_URL_HOST).':'.(parse_url($this->endpoint, PHP_URL_PORT) ?: 7701) : '127.0.0.1:7701';
    }

    /** @param array{memoryUsedMB?: int|null, cpuPercent?: float|null} $usage newest samples of the metric store */
    public function toArray(int $cells, array $usage = []): array
    {
        $health = $this->info['health'] ?? [];

        return [
            'id' => $this->id,
            'name' => $this->name,
            'status' => $this->status,
            'roles' => $this->roles,
            'local' => $this->local,
            'address' => $this->address(),
            'publicIPv4' => $this->publicIPv4,
            'publicIPv6' => $this->publicIPv6,
            'publicHostname' => $this->publicHostname,
            'version' => $this->info['version'] ?? null,
            'channel' => $this->info['channel'] ?? null,
            'backend' => $this->info['backend'] ?? null,
            'healthy' => $health['ok'] ?? null,
            'checks' => $health['checks'] ?? [],
            'cpuCount' => $this->info['cpuCount'] ?? null,
            'memoryTotalMB' => $this->info['memoryTotalMB'] ?? null,
            'memoryUsedMB' => $usage['memoryUsedMB'] ?? $this->info['memoryUsedMB'] ?? null,
            'cpuPercent' => $usage['cpuPercent'] ?? null,
            'uptimeSeconds' => $this->info['uptimeSeconds'] ?? null,
            'cells' => $cells,
            'lastSeenAt' => Wire::iso($this->lastSeenAt),
            'joinedAt' => Wire::iso($this->joinedAt),
        ];
    }
}
