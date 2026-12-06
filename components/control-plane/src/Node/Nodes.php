<?php

declare(strict_types=1);

namespace App\Node;

use App\Api\ProblemException;
use App\Entity\Node;
use App\Entity\Environment;
use App\Entity\Job;
use App\Nexusd\NexusdClients;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** The directory of nodes: the local one (registered from NEXUSD_URL), placement of new cells. */
final class Nodes
{
    public const LOCAL_ROLES = ['web', 'db', 'backup', 'build'];

    private ?Node $local = null;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NexusdClients $clients,
        #[Autowire('%env(NEXUSD_URL)%')]
        private readonly string $localUrl,
    ) {
    }

    /** The node the control plane runs on; created from NEXUSD_URL on first use and kept in sync with it. */
    public function local(): Node
    {
        if ($this->local === null) {
            $this->local = $this->em->getRepository(Node::class)->findOneBy(['local' => true]);
            if ($this->local === null) {
                $this->local = new Node('local', self::LOCAL_ROLES, $this->localUrl, true);
                $this->em->persist($this->local);
                $this->em->flush();
            } elseif ($this->local->getEndpoint() !== $this->localUrl) {
                $this->local->setEndpoint($this->localUrl);
                $this->em->flush();
            }
        }

        return $this->local;
    }

    /** Number of cells (environments that are not being deleted) the node should hold */
    public function cellCount(Node $node): int
    {
        return (int) $this->em->createQuery('SELECT COUNT(e.id) FROM '.Environment::class." e JOIN e.project p WHERE p.node = :n AND e.status <> 'deleting'")
            ->setParameter('n', $node)->getSingleScalarResult();
    }

    /** Where a new cell goes: the online `web` node with the fewest cells. @throws ProblemException 409 node.no_target */
    public function place(?Node $exclude = null): Node
    {
        $this->local(); // makes sure a fresh installation has its node
        $candidates = array_filter(
            $this->em->getRepository(Node::class)->findAll(),
            static fn (Node $n) => $n->canPlace() && $n->getId() !== $exclude?->getId(),
        );
        usort($candidates, fn (Node $a, Node $b) => $this->cellCount($a) <=> $this->cellCount($b) ?: strcmp($a->getName(), $b->getName()));

        return $candidates[0] ?? throw ProblemException::conflict('node.no_target');
    }

    /** An explicitly chosen target must be online and have the `web` role. @throws ProblemException */
    public function assertPlaceable(Node $node): void
    {
        $node->isOnline() || throw ProblemException::conflict('node.offline');
        $node->hasRole('web') || throw new ProblemException(422, 'node.role_missing', ['role' => 'web']);
        $node->baselineGreen() || throw ProblemException::conflict('node.baseline_failed'); // ADR-0029: placement only on nodes with a green baseline
    }

    /**
     * Removes the node's trust keys, the relay key and its join state (`node.decommission`, second signature checked by nexusd itself).
     *
     * @param array<string, mixed>|null $approval
     */
    public function decommission(Node $node, ?array $approval, Job $job): void
    {
        $this->clients->for($node)->call('node.decommission', [], $job->step('node.decommission'), $approval);
    }
}
