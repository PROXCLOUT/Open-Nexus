<?php

declare(strict_types=1);

namespace App\Policy;

use App\Audit\AuditCheckpoints;
use App\Audit\AuditExport;
use App\Audit\AuditIngest;
use App\Entity\Node;
use App\Entity\PolicyException;
use App\Event\Events;
use App\Support\SupportAccessService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The periodic security housekeeping behind `nexus:security:run`: takes over the nodes' audit events, signs a checkpoint (hourly) and pushes the copy outside,
 * lets expired support grants, impersonations and policy exceptions lapse (with notification), runs the detective rules and announces overdue findings.
 */
final readonly class SecurityMaintenance
{
    public const CHECKPOINT_INTERVAL = '-1 hour';

    public function __construct(
        private EntityManagerInterface $em,
        private AuditIngest $ingest,
        private AuditCheckpoints $checkpoints,
        private AuditExport $export,
        private SupportAccessService $support,
        private ChecksRunner $runner,
        private Findings $findings,
        private Events $events,
        private \App\SecurityOps\SecurityOpsMaintenance $secOps,
    ) {
    }

    /** @return array<string, int> what was done */
    public function run(bool $forceCheckpoint = false): array
    {
        $done = ['ingested' => 0, 'checkpoint' => 0, 'exported' => 0, 'support_expired' => 0, 'exceptions_expired' => 0, 'checks' => 0, 'overdue' => 0];
        foreach ($this->em->getRepository(Node::class)->findAll() as $node) {
            $done['ingested'] += $this->ingest->run($node);
        }
        $done['support_expired'] = $this->support->expireDue();
        $done['exceptions_expired'] = $this->expireExceptions();
        $latest = $this->checkpoints->latest();
        $checkpoint = null;
        if ($forceCheckpoint || $latest === null || $latest->getAt() < new \DateTimeImmutable(self::CHECKPOINT_INTERVAL)) {
            $checkpoint = $this->checkpoints->create();
            $done['checkpoint'] = $checkpoint === null ? 0 : 1;
        }
        $done['exported'] = $this->export->push($checkpoint);
        $done['checks'] = $this->runner->runAll();
        $done['overdue'] = $this->findings->announceOverdue();
        $done += $this->secOps->run();

        return $done;
    }

    private function expireExceptions(): int
    {
        $count = 0;
        foreach ($this->em->getRepository(PolicyException::class)->findAll() as $exception) {
            if ($exception->status() === 'expired' && !$exception->wasNotified()) {
                $exception->markNotified();
                $this->em->flush();
                $this->events->publish('policy.exception_expired', ['rule' => $exception->getRuleId(), 'scope' => $exception->getScopeType()], ['exceptionId' => $exception->getId()]);
                ++$count;
            }
        }

        return $count;
    }
}
