<?php

declare(strict_types=1);

namespace App\Node;

use App\Entity\Node;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** The public addresses of a server for mail and DNS: those stored on the node, else the environment (`NEXUS_PUBLIC_IPV4/IPV6`, local node only). */
final readonly class PublicAddresses
{
    public function __construct(
        private EntityManagerInterface $em,
        #[Autowire('%env(NEXUS_PUBLIC_IPV4)%')]
        private string $envIpv4 = '',
        #[Autowire('%env(NEXUS_PUBLIC_IPV6)%')]
        private string $envIpv6 = '',
    ) {
    }

    /** @return array{ipv4: string|null, ipv6: string|null, hostname: string|null} */
    public function of(?Node $node): array
    {
        $local = $node === null || $node->isLocal();

        return [
            'ipv4' => $node?->getPublicIPv4() ?? ($local && $this->envIpv4 !== '' ? $this->envIpv4 : null),
            'ipv6' => $node?->getPublicIPv6() ?? ($local && $this->envIpv6 !== '' ? $this->envIpv6 : null),
            'hostname' => $node?->getPublicHostname(),
        ];
    }

    /** @return array{ipv4: string|null, ipv6: string|null, hostname: string|null} */
    public function forLocal(): array
    {
        return $this->of($this->em->getRepository(Node::class)->findOneBy(['local' => true]));
    }
}
