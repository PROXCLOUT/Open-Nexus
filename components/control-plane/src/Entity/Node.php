<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * One nexusd instance (a server). The local node talks over `endpoint` (Unix socket or loopback), workers over the relay (mTLS 1.3 hybrid, ADR-0029).
 * `publicKey` is the pinned Ed25519 identity (join proof, admission): `node.info` must report the same key.
 */
#[ORM\Entity]
#[ORM\Table(name: 'nodes')]
class Node
{
    public const ROLES = ['web', 'mail', 'db', 'backup', 'build', 'ai'];
    /** Roles of a worker in the first stage (ADR-0029, O-5): mail, DNS and AI stay on the main server */
    public const WORKER_ROLES = ['web'];
    /** After this many failed polls in a row the node counts as offline */
    public const MAX_MISSED_POLLS = 3;

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    /** joining, pending_approval, online, offline, draining, quarantined, revoked */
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

    /** Fingerprint of the key set the worker proved at first contact (64 hex); the candidate until the operator admits it */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $fingerprint = null;

    /** @var list<string>|null SPKI PEMs of the candidate key set (never trusted before `node.admit`) */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $candidateKeys = null;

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

    /** May receive new subscriptions: online, `web`, and (workers) a green baseline (ADR-0029, Betrieb) */
    public function canPlace(): bool
    {
        return $this->isOnline() && $this->hasRole('web') && $this->baselineGreen();
    }

    /** The local node reports no stored baseline (its health is the monitor's business); a worker is green only with an `ok: true` result */
    public function baselineGreen(): bool
    {
        return $this->local || ($this->info['baseline']['ok'] ?? false) === true;
    }

    /** @return array{ok: bool, checkedAt: string, failed: list<string>}|null */
    public function baseline(): ?array
    {
        $b = $this->info['baseline'] ?? null;

        return is_array($b) ? ['ok' => ($b['ok'] ?? false) === true, 'checkedAt' => (string) ($b['checkedAt'] ?? ''), 'failed' => array_values(array_filter((array) ($b['failed'] ?? []), 'is_string'))] : null;
    }

    /** @param array<string, mixed> $result `node.baseline` */
    public function recordBaseline(array $result): void
    {
        $failed = [];
        foreach (is_array($result['checks'] ?? null) ? $result['checks'] : [] as $c) {
            is_array($c) && ($c['ok'] ?? false) !== true && is_string($c['id'] ?? null) && $failed[] = $c['id'];
        }
        $this->info['baseline'] = ['ok' => ($result['ok'] ?? false) === true && $failed === [], 'checkedAt' => gmdate('Y-m-d\TH:i:s\Z'), 'failed' => $failed];
    }

    public function getFingerprint(): ?string
    {
        return $this->fingerprint;
    }

    /** @return list<string> */
    public function getCandidateKeys(): array
    {
        return $this->candidateKeys ?? [];
    }

    /** @param list<string> $keys */
    public function setCandidate(array $keys, string $fingerprint): void
    {
        $this->candidateKeys = $keys;
        $this->fingerprint = $fingerprint;
        $this->publicKey = $keys[0] ?? null; // the pinned identity once admitted (NodeMonitor compares node.info against it)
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
        $baseline = $this->info['baseline'] ?? null; // kept: the monitor refreshes it on its own schedule
        $this->info = $info;
        $baseline === null || $this->info['baseline'] = $baseline;
        $this->lastSeenAt = new \DateTimeImmutable();
    }

    /** `apiLevel` of the last `node.info`; null before the first poll (MN-32) */
    public function apiLevel(): ?int
    {
        return isset($this->info['apiLevel']) ? (int) $this->info['apiLevel'] : null;
    }

    /** `version` of the last `node.info` */
    public function version(): ?string
    {
        return isset($this->info['version']) ? (string) $this->info['version'] : null;
    }

    /** `uptimeSeconds` of the last `node.info` (a smaller value means a restart, MN-32) */
    public function uptime(): ?int
    {
        return isset($this->info['uptimeSeconds']) ? (int) $this->info['uptimeSeconds'] : null;
    }

    /** `host:port` the other nodes reach this one at; null for the local node (Unix socket) */
    public function address(): ?string
    {
        return $this->local ? null : (parse_url($this->endpoint, PHP_URL_HOST).':'.(parse_url($this->endpoint, PHP_URL_PORT) ?: 7701));
    }

    /** `host:port` a target node pulls cell exports from: through the relay for workers (ADR-0029, phase 3), loopback for the local node */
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
            'fingerprint' => $this->fingerprint,
            'apiLevel' => isset($this->info['apiLevel']) ? (int) $this->info['apiLevel'] : null,
            'baseline' => $this->baseline(),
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
