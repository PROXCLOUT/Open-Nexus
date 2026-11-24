<?php

declare(strict_types=1);

namespace App\Hosting;

use App\Entity\DnsProvider;
use App\Entity\MailServer;
use App\Entity\Node;
use App\Hosting\Ingress\IngressSettings;
use App\System\Settings;
use Doctrine\ORM\EntityManagerInterface;

/**
 * `node.ports.set` replaces the WHOLE list of published ports of a node, so every module that publishes a port goes through here:
 * the list is built from the desired state (edge in direct mode, mail servers, the SSH gateway, the own DNS).
 */
final readonly class PortForwards
{
    public function __construct(private Platform $platform, private EntityManagerInterface $em, private IngressSettings $ingress, private Settings $settings)
    {
    }

    /**
     * @param string|null $ingressMode the mode about to be applied (the stored one is not saved yet)
     *
     * @return list<array<string, mixed>>
     */
    public function forwards(Node $node, ?string $ingressMode = null): array
    {
        $forwards = [];
        $local = $this->platform->node();
        $stored = $this->ingress->all();
        if (($ingressMode ?? ($stored['mode'] ?? null)) === 'direct' && ($ingressMode !== null || isset($stored['configured'])) && $node->getId() === $local->getId()) {
            $forwards[] = ['role' => 'edge', 'proto' => 'tcp', 'hostPort' => 80, 'cellPort' => 80];
            $forwards[] = ['role' => 'edge', 'proto' => 'tcp', 'hostPort' => 443, 'cellPort' => 443];
            $forwards[] = ['role' => 'edge', 'proto' => 'udp', 'hostPort' => 443, 'cellPort' => 443];
        }
        foreach ($this->em->getRepository(MailServer::class)->findAll() as $server) {
            if (!$server->isExternal() && ($server->getNodeId() ?? $local->getId()) === $node->getId()) {
                foreach ([25, 465, 587, 993] as $port) {
                    $forwards[] = ['role' => 'mail', 'proto' => 'tcp', 'hostPort' => $port, 'cellPort' => $port];
                }
                break;
            }
        }
        if (in_array($node->getId(), $this->settings->getJson('ssh.applied') ?? [], true)) {
            $forwards[] = ['role' => 'ssh', 'proto' => 'tcp', 'hostPort' => (int) (($this->settings->getJson('ssh.gateway')['port'] ?? 2222)), 'cellPort' => 22];
        }
        foreach ($this->em->getRepository(DnsProvider::class)->findBy(['type' => 'powerdns-local']) as $provider) {
            if (in_array($node->getId(), [$provider->getPrimaryNodeId() ?? $local->getId(), ...$provider->getSecondaryNodeIds()], true)) {
                $forwards[] = ['role' => 'dns', 'proto' => 'tcp', 'hostPort' => 53, 'cellPort' => 53];
                $forwards[] = ['role' => 'dns', 'proto' => 'udp', 'hostPort' => 53, 'cellPort' => 53];
                break;
            }
        }

        return $forwards;
    }

    public function apply(Node $node, ?string $ingressMode = null, ?string $requestId = null): void
    {
        $this->platform->call($node, 'node.ports.set', ['forwards' => $this->forwards($node, $ingressMode)], $requestId);
    }
}
