<?php

declare(strict_types=1);

namespace App\SecurityOps\Ips;

use App\Api\ProblemException;
use App\Entity\Node;
use App\SecurityOps\Cidr;
use App\SecurityOps\SectionSettings;
use App\System\Settings;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Section `intrusionPrevention` (`SettingsIntrusionPrevention`). The allowlist is a floor against locking oneself out: addresses of the operator
 * (`security.operatorIpAllowlist`) and of the control plane and nodes are always part of it and cannot be removed. The enrollment key is write-only.
 */
final readonly class IpsSettings
{
    public const ENGINES = ['crowdsec', 'fail2ban'];
    private const DEFAULTS = [
        'engine' => 'crowdsec',
        'banDurationSeconds' => 14400,
        'maxManualBanDays' => 30,
        'allowlist' => [],
        'protectedServices' => ['web', 'login', 'ssh_gateway', 'mail', 'sftp'],
        'communityBlocklist' => true,
        'shareSignals' => false,
        'console' => ['enabled' => false],
        'eventRetentionDays' => 30,
        'banSpikeAlert' => ['enabled' => true, 'bansPerHour' => 100],
    ];
    private const EPOCH = '2026-01-01T00:00:00Z';

    public function __construct(private Settings $settings, private EntityManagerInterface $em, private \App\Security\Secrets $secrets)
    {
    }

    public function section(): SectionSettings
    {
        return new SectionSettings($this->settings, 'intrusionPrevention', self::DEFAULTS, [
            'version' => ['readonly'], 'engine' => ['readonly'], 'nodeEngines' => ['readonly'], 'console.enrollmentKeySet' => ['readonly'], 'console.enrolledAt' => ['readonly'],
            'banDurationSeconds' => ['int', 60, 2592000],
            'maxManualBanDays' => ['int', 1, 365],
            'allowlist' => ['list', self::allowlistItem(...), 500],
            'protectedServices' => ['list', static fn (mixed $v) => in_array($v, ['web', 'login', 'ssh_gateway', 'mail', 'sftp'], true), 5],
            'communityBlocklist' => ['bool'],
            'shareSignals' => ['bool'],
            'console.enabled' => ['bool'],
            'console.enrollmentKey' => ['string', 200],
            'eventRetentionDays' => ['int', 1, 365],
            'banSpikeAlert.enabled' => ['bool'],
            'banSpikeAlert.bansPerHour' => ['int', 1, 10000000],
        ], ['console.enrollmentKey'], $this->secrets);
    }

    /** @return array<string, mixed> `SettingsIntrusionPrevention` */
    public function view(): array
    {
        $section = $this->section();
        $view = $section->get();
        unset($view['_state']);
        $nodes = [];
        foreach ($this->em->getRepository(Node::class)->findAll() as $node) {
            $nodes[] = ['nodeId' => $node->getId(), 'engine' => $this->engineOf($node->getId())];
        }
        $key = (string) $section->raw('console.enrollmentKey', '');
        $view['engine'] = $this->engine();
        $view['nodeEngines'] = $nodes;
        $view['console'] = ($view['console'] ?? []) + ['enrollmentKeySet' => $key !== '', 'enrolledAt' => $section->raw('_state.enrolledAt')];
        $view['allowlist'] = array_map(static fn (array $e) => array_intersect_key($e, array_flip(['cidr', 'note', 'expiresAt', 'id', 'source'])), (new IpsAllowlist($this, $this->em, $this->settings))->entries());

        return $view;
    }

    public function engine(): string
    {
        return (string) $this->section()->raw('engine');
    }

    public function engineOf(string $nodeId): string
    {
        return (string) ($this->section()->raw('_state.nodeEngines', [])[$nodeId] ?? $this->engine());
    }

    public function setEngine(string $nodeId, string $engine): void
    {
        $map = (array) $this->section()->raw('_state.nodeEngines', []);
        $map[$nodeId] = $engine;
        $this->section()->put('_state.nodeEngines', $map);
    }

    public function int(string $path): int
    {
        return (int) $this->section()->raw($path);
    }

    /** @return list<array<string, mixed>> the always-present addresses (source operator, control_plane) */
    public function floor(): array
    {
        $entries = [];
        $operator = $this->settings->getJson('security.operatorIpAllowlist') ?? [];
        foreach (is_array($operator) ? $operator : [] as $cidr) {
            is_string($cidr) && ($n = Cidr::normalize($cidr)) !== null && $entries[] = self::floorEntry($n, 'operator', 'op_');
        }
        $addresses = ['127.0.0.1', '::1'];
        foreach ($this->em->getRepository(Node::class)->findAll() as $node) {
            $host = parse_url($node->getEndpoint(), PHP_URL_HOST);
            is_string($host) && filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false && $addresses[] = trim($host, '[]');
        }
        foreach (array_unique($addresses) as $address) {
            $entries[] = self::floorEntry((string) Cidr::normalize($address), 'control_plane', 'cp_');
        }

        return $entries;
    }

    /** @return array<string, mixed> */
    private static function floorEntry(string $cidr, string $source, string $prefix): array
    {
        return ['id' => $prefix.substr(sha1($cidr), 0, 20), 'cidr' => $cidr, 'note' => null, 'source' => $source, 'removable' => false, 'expiresAt' => null, 'createdBy' => null, 'createdAt' => self::EPOCH];
    }

    /** Item rule of the stored allowlist: a valid address or range that is not wider than /16 (IPv4) or /32 (IPv6) */
    private static function allowlistItem(mixed $item): bool
    {
        if (!is_array($item) || !is_string($item['cidr'] ?? null) || ($n = Cidr::normalize($item['cidr'])) === null) {
            return false;
        }
        IpsAllowlist::assertNarrow($n);

        return true;
    }
}
