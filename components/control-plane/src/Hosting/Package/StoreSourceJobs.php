<?php

declare(strict_types=1);

namespace App\Hosting\Package;

use App\Entity\Job;
use App\Entity\StoreSource;
use App\Job\JobAction;
use Doctrine\ORM\EntityManagerInterface;

/**
 * `store.source_sync` records the run. Updating catalog, signatures and vulnerability data of the node mirror is done by the node
 * (nexusd has no operation for it yet), so the job only stamps the source as checked.
 */
final readonly class StoreSourceJobs implements JobAction
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public static function types(): array
    {
        return ['store.source_sync', 'store.source_delete'];
    }

    public function run(Job $job): ?array
    {
        $source = $this->em->find(StoreSource::class, $job->getPayload()['sourceId']);
        if ($source === null) {
            return null;
        }
        if ($job->getType() === 'store.source_delete') {
            $this->em->remove($source);
        } else {
            $source->recordSync(true);
        }
        $this->em->flush();

        return null;
    }

    public function failed(Job $job): void
    {
        $source = $this->em->find(StoreSource::class, $job->getPayload()['sourceId'] ?? '');
        if ($source !== null && $job->getType() === 'store.source_sync') {
            $source->recordSync(false, \App\Hosting\HostingDiagnosis::of('package.source_unreachable', [], ['storeSourceId' => $source->getId()]));
            $this->em->flush();
        }
    }
}
