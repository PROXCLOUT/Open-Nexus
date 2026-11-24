<?php

declare(strict_types=1);

namespace App\SecurityOps\Ips;

use App\Entity\IpsDecision;
use App\Entity\Job;
use App\Entity\Node;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\SecurityOps\SecAudit;
use Doctrine\ORM\EntityManagerInterface;

/** `ips.engine.switch`: the new engine is configured first (nexusd stops the old one only after the new one is healthy), then the state is updated. */
final readonly class IpsJobs implements JobAction
{
    public function __construct(private EntityManagerInterface $em, private IpsSettings $ips, private IpsEngine $engine, private SecAudit $audit)
    {
    }

    public static function types(): array
    {
        return ['ips.engine.switch'];
    }

    public function run(Job $job): ?array
    {
        $to = (string) ($job->getPayload()['engine'] ?? '');
        in_array($to, IpsSettings::ENGINES, true) || throw new JobFailure('validation.failed');
        $ids = (array) ($job->getPayload()['nodeIds'] ?? []);
        $all = $this->em->getRepository(Node::class)->findAll();
        $nodes = $ids === [] ? $all : array_values(array_filter($all, static fn (Node $n) => in_array($n->getId(), $ids, true)));
        $from = $this->ips->engine();
        foreach ($nodes as $node) {
            $result = $this->engine->push([$node], $to, 'ips-'.$job->getId());
            if (!($result[$node->getId()]['applied'] ?? true) || ($result[$node->getId()]['engine'] ?? $to) !== $to) {
                throw new JobFailure('ips.engine_unhealthy', ['node' => $node->getName()]);
            }
            $this->ips->setEngine($node->getId(), $to);
        }
        if (count($nodes) === count($all)) {
            $this->ips->section()->put('engine', $to);
        }
        if ($to === 'fail2ban') { // bans only CrowdSec knows (community list, console) end with it
            /** @var IpsDecision $d */
            foreach ($this->em->getRepository(IpsDecision::class)->findBy(['active' => true]) as $d) {
                in_array($d->origin, ['community', 'console'], true) && $d->active = false;
            }
            $this->em->flush();
        }
        $this->audit->log($job->getActor(), 'ips.engine.switched', $to, ['from' => $from, 'to' => $to, 'nodes' => count($nodes)], null, 'security');

        return ['engine' => $to, 'nodes' => count($nodes)];
    }

    public function failed(Job $job): void
    {
    }
}
