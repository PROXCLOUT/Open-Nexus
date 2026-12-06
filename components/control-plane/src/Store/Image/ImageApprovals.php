<?php

declare(strict_types=1);

namespace App\Store\Image;

use App\Entity\Node;
use App\Hosting\Platform;
use App\Nexusd\Actor;
use App\Nexusd\NexusdException;
use App\Node\Nodes;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What the nodes say about an image (BC-04, ADR-0028): every node keeps its OWN list of approved images (`registry/name@sha256:digest`), a root-owned
 * file on the host that only the operator changes (`sudo opennexus images approve …`). This class can only READ it (`image.approvals.list`): the
 * control plane has no way to approve anything, so a compromised control plane cannot add an image to a node. It shows the operator which node still
 * lacks the approval and the exact command to run there.
 */
final readonly class ImageApprovals
{
    public const STATES = ['approved', 'pending', 'unreachable', 'insecure'];

    public function __construct(private Platform $platform, private Actor $actor, private Nodes $nodes, private EntityManagerInterface $em)
    {
    }

    /** The key nexusd uses: registry host, repository (docker.io: with `library/`), digest. Tags play no role. */
    public static function key(string $name, string $digest): string
    {
        $first = explode('/', $name)[0];
        $hasHost = str_contains($name, '/') && (str_contains($first, '.') || $first === 'localhost');
        $registry = $hasHost ? $first : 'docker.io';
        $repo = $hasHost ? substr($name, strlen($first) + 1) : $name;
        $registry === 'docker.io' && !str_contains($repo, '/') && $repo = 'library/'.$repo;

        return $registry.'/'.$repo.'@'.$digest;
    }

    /** The one command the operator runs on the server. The key consists of `[a-z0-9._/@:-]` only (validated by `ImageSpec`), quoted anyway. */
    public static function command(string $key): string
    {
        return "sudo opennexus images approve '".$key."'";
    }

    /** @return list<Node> the nodes an image service can run on (role `web`), the local node first */
    public function targets(): array
    {
        $this->nodes->local();
        $all = array_values(array_filter($this->em->getRepository(Node::class)->findAll(), static fn (Node $n) => $n->hasRole('web') && !in_array($n->getStatus(), ['joining', 'pending_approval', 'revoked'], true))); // a node the relay does not know (yet) cannot be asked
        usort($all, static fn (Node $a, Node $b) => [!$a->isLocal(), $a->getName()] <=> [!$b->isLocal(), $b->getName()]);

        return $all;
    }

    /**
     * The state of one image on every node: `approved`, `pending` (the node does not list it, or has no list), `insecure` (the list is there but
     * nexusd refuses it: wrong owner or mode, nothing is approved) or `unreachable`.
     *
     * @return list<array{id: string, name: string, state: string}>
     */
    public function status(string $name, string $digest): array
    {
        $key = self::key($name, $digest);
        $out = [];
        foreach ($this->targets() as $node) {
            $out[] = ['id' => $node->getId(), 'name' => $node->getName(), 'state' => $this->stateOn($node, $key)];
        }

        return $out;
    }

    private function stateOn(Node $node, string $key): string
    {
        try {
            // a read of the node's list; nexusd answers image operations only to the system actor (ADR-0028)
            $res = $this->actor->asSystem(fn () => $this->platform->call($node, 'image.approvals.list', []));
        } catch (NexusdException) {
            return 'unreachable';
        }
        if (($res['state'] ?? null) === 'insecure') {
            return 'insecure';
        }
        foreach (is_array($res['entries'] ?? null) ? $res['entries'] : [] as $entry) {
            if (($res['state'] ?? null) === 'ok' && is_array($entry) && ($entry['image'] ?? null) === $key) {
                return 'approved';
            }
        }

        return 'pending';
    }
}
