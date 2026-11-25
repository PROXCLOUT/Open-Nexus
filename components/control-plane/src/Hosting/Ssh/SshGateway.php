<?php

declare(strict_types=1);

namespace App\Hosting\Ssh;

use App\Entity\Environment;
use App\Entity\Node;
use App\Hosting\Platform;
use App\Hosting\PortForwards;
use App\System\Settings;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** The SSH/SFTP gateway of a node (`p-ssh`): created and configured when the first login of the node is set (`platform.cell.ensure`, `ssh.gateway.set`). */
final readonly class SshGateway
{
    public const DEFAULTS = ['enabled' => true, 'port' => 2222, 'allowedKeyTypes' => ['ed25519', 'ecdsa', 'rsa'], 'rsaMinBits' => 3072, 'ftps' => ['enabled' => false]];

    public function __construct(private Platform $platform, private Settings $settings, private PortForwards $ports, #[Autowire('%env(NEXUS_BASE_DOMAIN)%')] private string $baseDomain)
    {
    }

    /** @return array{enabled: bool, port: int, allowedKeyTypes: list<string>, rsaMinBits: int, ftps: array<string, mixed>} */
    public function settings(): array
    {
        return ($this->settings->getJson('ssh.gateway') ?? []) + self::DEFAULTS;
    }

    /** @return list<string> */
    public function hostKeys(): array
    {
        return $this->settings->getJson('ssh.hostKeys') ?? [];
    }

    public function host(): string
    {
        return 'ssh.'.$this->baseDomain;
    }

    /** Idempotent: the gateway of the node is there and configured. */
    public function ensure(Node $node, ?string $requestId = null): void
    {
        $applied = $this->settings->getJson('ssh.applied') ?? [];
        if (in_array($node->getId(), $applied, true)) {
            return;
        }
        $this->platform->ensure($node, 'ssh', $requestId === null ? null : $requestId.':cell');
        $s = $this->settings();
        $result = $this->platform->call($node, 'ssh.gateway.set', ['enabled' => $s['enabled'], 'port' => $s['port'], 'allowedKeyTypes' => $s['allowedKeyTypes'], 'rsaMinBits' => $s['rsaMinBits'], 'ftps' => $s['ftps']], $requestId === null ? null : $requestId.':gateway');
        $this->settings->setJson('ssh.hostKeys', array_values($result['hostKeyFingerprints'] ?? []));
        $this->settings->setJson('ssh.applied', [...$applied, $node->getId()]);
        try {
            // the port forward is computed from `ssh.applied`; when it cannot be set (nexusd without node.ports.set, or down) the
            // marker goes again, otherwise the next call returns early and the gateway stays unreachable (Host E2E 2026-11-25)
            $this->ports->apply($node, null, $requestId === null ? null : $requestId.':ports');
        } catch (\Throwable $e) {
            $this->settings->setJson('ssh.applied', $applied);

            throw $e;
        }
    }

    /** `<user>@<slug>`: the slug names the environment at the gateway (only a login name, never an address) */
    public static function slug(Environment $environment): string
    {
        $slug = $environment->getProject()->getSlug();

        return $environment->isProduction() ? $slug : $slug.'-'.trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($environment->getName())) ?? '', '-');
    }
}
