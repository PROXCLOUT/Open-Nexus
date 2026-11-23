<?php

declare(strict_types=1);

namespace App\Subscription;

use App\Backup\BackupTaker;
use App\Entity\Domain;
use App\Entity\Job;
use App\Entity\Node;
use App\Entity\Subscription;
use App\Event\Events;
use App\Nexusd\Cells;
use App\Nexusd\NexusdClients;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Moves a subscription's cell to another node (contracts/nexusd-ops.md "Zellen-Umzug"):
 * snapshot, export on the source, import on the target, routes, then the source is cleaned up.
 * Every step is idempotent, so a retried job continues where it stopped.
 */
final readonly class CellMover
{
    public function __construct(
        private EntityManagerInterface $em,
        private NexusdClients $clients,
        private Cells $cells,
        private BackupTaker $backups,
        private Events $events,
    ) {
    }

    /** @param string $prefix distinguishes the steps of several moves inside one job (drain) */
    public function move(Subscription $subscription, Node $source, Node $target, Job $job, string $prefix = ''): void
    {
        $from = $this->clients->for($source);
        $to = $this->clients->for($target);
        $step = static fn (string $name): string => $job->step($prefix.$name);
        $limits = $subscription->effectiveLimits();

        if ($this->cells->node($subscription)->getId() === $source->getId()) { // not switched yet
            $backup = $this->backups->take($subscription, "move: {$source->getName()} → {$target->getName()}", 'manual', $job, $prefix.'backup');
            $export = $from->call('cell.export', ['name' => $this->cells->name($subscription), 'snapshotId' => $backup->getNexusdId()], $step('export'));
            $to->call('cell.import', [
                'name' => $this->cells->name($subscription),
                'isolation' => $subscription->getIsolation()->value,
                'limits' => ['cpu' => $limits['cpu'], 'memoryMB' => $limits['memoryMB'], 'diskGB' => $limits['diskGB']],
                'from' => ['address' => $source->exportAddress(), 'exportId' => $export['exportId'], 'transferToken' => $export['transferToken'], 'sha256' => $export['sha256']],
            ], $step('import'));
            foreach ($this->routed($subscription) as $domain) {
                $to->call('route.set', ['host' => $domain->getHostname(), 'cell' => $this->cells->name($subscription), 'service' => $domain->getService()->getName(), 'port' => $domain->getService()->routePort()], $step('route.set:'.$domain->getHostname()));
            }
            $subscription->moveTo($target);
            $this->em->flush();
        }

        foreach ($this->routed($subscription) as $domain) { // the source no longer serves the hostnames
            $this->idempotent(fn () => $from->call('route.delete', ['host' => $domain->getHostname()], $step('route.delete:'.$domain->getHostname())));
        }
        $this->idempotent(fn () => $from->call('cell.delete', ['name' => $this->cells->name($subscription)], $step('cell.delete')));
        $this->events->publish('subscription.moved', ['subscription' => $subscription->getName(), 'node' => $target->getName()], ['customerId' => $subscription->customerId(), 'subscriptionId' => $subscription->getId(), 'nodeId' => $target->getId()], 'subscription.moved:'.$job->getId().$prefix);
    }

    /** @return list<Domain> verified domains that have a deployed service */
    private function routed(Subscription $subscription): array
    {
        return array_values(array_filter(
            $this->em->getRepository(Domain::class)->findBy(['subscription' => $subscription]),
            static fn (Domain $d) => $d->isVerified() && $d->getService() !== null && $d->getService()->routePort() !== null && $d->getService()->getCurrentDeploymentId() !== null,
        ));
    }

    private function idempotent(\Closure $call): void
    {
        try {
            $call();
        } catch (NexusdException $e) {
            in_array($e->httpStatus, [404, 409], true) || throw $e;
        }
    }
}
