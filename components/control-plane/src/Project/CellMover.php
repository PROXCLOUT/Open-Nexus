<?php

declare(strict_types=1);

namespace App\Project;

use App\Backup\BackupTaker;
use App\Entity\Domain;
use App\Entity\Environment;
use App\Entity\Job;
use App\Entity\Node;
use App\Nexusd\Cells;
use App\Nexusd\NexusdClientInterface;
use App\Nexusd\NexusdClients;
use App\Nexusd\NexusdException;
use App\Node\RelayGateway;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Moves the cell of an environment to another node (contracts/nexusd-ops.md "Zellen-Umzug"): snapshot, export on the
 * source, import on the target, routes there (`copy`), and after the project switched its node, clean up the source (`retire`).
 * Every step is idempotent, so a retried job continues where it stopped.
 */
final readonly class CellMover
{
    public function __construct(private EntityManagerInterface $em, private NexusdClients $clients, private Cells $cells, private BackupTaker $backups, private RelayGateway $relay)
    {
    }

    /** @param string $prefix distinguishes the steps of several moves inside one job */
    public function copy(Environment $environment, Node $source, Node $target, Job $job, string $prefix): void
    {
        $from = $this->clients->for($source);
        $to = $this->clients->for($target);
        $step = static fn (string $name): string => $job->step($prefix.$name);
        $name = $environment->cellId();

        if (!$this->hasCell($to, $name)) {
            $backup = $this->backups->take($environment, "move: {$source->getName()} → {$target->getName()}", 'manual', $job, $prefix.'backup');
            $export = $from->call('cell.export', ['name' => $name, 'snapshotId' => $backup->getNexusdId()], $step('export'));
            if ($source->isLocal() && $target->isLocal()) { // nexusd instances on one host (development): the target pulls
                $origin = ['address' => $source->exportAddress(), 'exportId' => $export['exportId'], 'transferToken' => $export['transferToken'], 'sha256' => $export['sha256']];
            } else { // ADR-0029, MN-30: a worker has no route to another node; the relay carries the bytes into the target's staging area
                $staged = $to->call('cell.import.prepare', ['sha256' => $export['sha256'], 'sizeBytes' => (int) $export['sizeBytes']], $step('import.prepare'));
                $this->relay->transfer($source, $target, $export, (string) $staged['ticket']);
                $origin = ['importId' => $staged['importId'], 'sha256' => $export['sha256']];
            }
            $to->call('cell.import', [
                'name' => $name,
                'isolation' => $environment->getProject()->getIsolation()->value,
                'limits' => $environment->cellLimits(),
                'from' => $origin,
            ], $step('import'));
        }
        foreach ($this->routed($environment) as $domain) {
            $to->call('route.set', ['host' => $domain->getHostname(), 'cell' => $name, 'service' => $domain->getService()->getWorkload(), 'port' => $domain->getService()->routePort()], $step('route.set:'.$domain->getHostname()));
        }
    }

    /** The source no longer serves the hostnames; its cell is marked for deletion. */
    public function retire(Environment $environment, Node $source, Job $job, string $prefix): void
    {
        $from = $this->clients->for($source);
        foreach ($this->routed($environment) as $domain) {
            $this->idempotent(fn () => $from->call('route.delete', ['host' => $domain->getHostname()], $job->step($prefix.'route.delete:'.$domain->getHostname())));
        }
        $this->idempotent(fn () => $from->call('cell.delete', ['name' => $environment->cellId()], $job->step($prefix.'cell.delete')));
    }

    private function hasCell(NexusdClientInterface $client, string $name): bool
    {
        return array_filter($client->call('cell.list')['cells'] ?? [], static fn (array $c) => $c['name'] === $name) !== [];
    }

    /** @return list<Domain> verified domains that have a deployed service */
    private function routed(Environment $environment): array
    {
        return array_values(array_filter(
            $this->em->getRepository(Domain::class)->findBy(['environment' => $environment]),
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
