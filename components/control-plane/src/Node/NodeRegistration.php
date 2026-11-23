<?php

declare(strict_types=1);

namespace App\Node;

use App\Api\Body;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\JoinToken;
use App\Entity\Node;
use App\Nexusd\Signer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Steps 3-4 of "Node verbinden" (contracts/nexusd-ops.md): token in, node (status `joining`) and WireGuard/trust data out. */
final readonly class NodeRegistration
{
    private const NEXUSD_PORT = 7701;

    public function __construct(
        private EntityManagerInterface $em,
        private Nodes $nodes,
        private Signer $signer,
        private Audit $audit,
        #[Autowire('%env(NEXUS_WG_NETWORK)%')]
        private string $network,
        #[Autowire('%env(NEXUS_WG_PUBLIC_KEY)%')]
        private string $wireguardPublicKey,
        #[Autowire('%env(NEXUS_WG_ENDPOINT)%')]
        private string $wireguardEndpoint,
    ) {
    }

    /**
     * @return array<string, mixed> NodeRegistrationResult
     *
     * @throws ProblemException 401 jointoken.*, 422 validation.failed
     */
    public function register(Body $body): array
    {
        $token = $body->string('token', 1, 200);
        $nexusdKey = $body->string('nexusdPublicKey', 1, 2000);
        $wgKey = $body->string('wireguardPublicKey', 1, 100);
        $key = @openssl_pkey_get_public($nexusdKey);
        ($key !== false && openssl_pkey_get_details($key)['type'] === OPENSSL_KEYTYPE_ED25519) || throw ProblemException::invalid('nexusdPublicKey', 'Ed25519 public key (SPKI PEM)');
        strlen((string) base64_decode($wgKey, true)) === 32 || throw ProblemException::invalid('wireguardPublicKey', 'base64 WireGuard key');

        $joinToken = $this->consume($token);
        $address = $this->nodes->nextWireguardAddress($this->network);
        $name = $this->em->getRepository(Node::class)->findOneBy(['name' => $joinToken->getName()]) === null
            ? $joinToken->getName() : $joinToken->getName().'-'.strtolower(substr($joinToken->getId(), -4));
        $node = new Node($name, $joinToken->getRoles(), 'http://'.$address.':'.self::NEXUSD_PORT, false, $nexusdKey, $wgKey, $address, 'joining');
        $this->em->persist($node);
        $joinToken->consumedBy($node);
        $this->audit->record('node:'.$name, 'node.register', $name, ['nodeId' => $node->getId()]);
        $this->em->flush();

        return [
            'nodeId' => $node->getId(),
            'name' => $name,
            'roles' => $node->getRoles(),
            'wireguard' => [
                'address' => $address.'/32',
                'peerPublicKey' => $this->wireguardPublicKey,
                'endpoint' => $this->wireguardEndpoint,
                'allowedIps' => [$this->network.'.0/24'],
                'keepaliveSeconds' => 25,
            ],
            'controlPlanePublicKey' => $this->signer->publicKey(),
            'nexusdListen' => $address.':'.self::NEXUSD_PORT,
        ];
    }

    /** Atomic: of two simultaneous registrations only one gets the token. */
    private function consume(string $token): JoinToken
    {
        $joinToken = $this->em->getRepository(JoinToken::class)->findOneBy(['tokenHash' => JoinToken::hash($token)]);
        if ($joinToken === null || $joinToken->isRevoked()) {
            throw new ProblemException(401, 'jointoken.invalid');
        }
        $joinToken->isUsed() && throw new ProblemException(401, 'jointoken.used');
        $joinToken->isExpired() && throw new ProblemException(401, 'jointoken.expired');

        $now = new \DateTimeImmutable();
        $claimed = $this->em->createQuery('UPDATE '.JoinToken::class.' t SET t.usedAt = :now WHERE t.id = :id AND t.usedAt IS NULL AND t.revokedAt IS NULL AND t.expiresAt > :now')
            ->setParameter('now', $now)->setParameter('id', $joinToken->getId())->execute();
        $claimed === 1 || throw new ProblemException(401, 'jointoken.used');
        $this->em->refresh($joinToken);

        return $joinToken;
    }
}
