<?php

declare(strict_types=1);

namespace App\Hosting;

use App\Entity\DnsProvider;
use App\Entity\MailServer;
use App\Entity\Node;
use App\Hosting\DbAccess\ExternalDatabaseAccess;
use App\Hosting\Ingress\IngressSettings;
use App\System\Settings;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * `node.ports.set` replaces the WHOLE list of published ports of a node, so every module that publishes a port goes through here:
 * the list is built from the desired state (edge in direct mode, mail servers, the SSH gateway, the own DNS, and - only where an operator allowed it for the subscription and
 * a customer switched it on - single databases, ADR-0024).
 */
final readonly class PortForwards
{
    public function __construct(private Platform $platform, private EntityManagerInterface $em, private IngressSettings $ingress, private Settings $settings, private LoggerInterface $logger, private ExternalDatabaseAccess $databases)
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
            // no udp 443: HTTP/3 (QUIC) is off at the edge by default (HP review E-8); forward it only if it is enabled on purpose
            // the panel has its own port (installer --panel-port, default 4200) and is not served on 443; p-edge listens on 4200 for it
            if (($panelPort = $stored['panelPort'] ?? null) !== null && is_int($panelPort) && $panelPort >= 1024 && $panelPort <= 65535) {
                $forwards[] = ['role' => 'edge', 'proto' => 'tcp', 'hostPort' => $panelPort, 'cellPort' => 4200];
            }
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

        // ADR-0024: databases are NEVER published by default; only external access that is allowed AND switched on appears here
        array_push($forwards, ...$this->databases->forwards($node));

        return $forwards;
    }

    public function apply(Node $node, ?string $ingressMode = null, ?string $requestId = null): void
    {
        $forwards = $this->forwards($node, $ingressMode);
        try {
            $this->platform->call($node, 'node.ports.set', ['forwards' => $forwards], $requestId);
        } catch (NexusdException $e) {
            // a nexusd that does not know the op yet (first real host, 2026-11): with no forwards nothing is lost (tunnel mode),
            // otherwise the error stays visible
            if ($forwards !== [] || $e->errorCode !== 'op.invalid' || !str_contains($e->getMessage(), 'unknown op')) {
                throw $e;
            }
            $this->logger->warning('node.ports.set is not supported by this nexusd; nothing to publish', ['node' => $node->getName()]);
        }
    }
}
