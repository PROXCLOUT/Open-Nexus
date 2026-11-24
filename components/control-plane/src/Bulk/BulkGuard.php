<?php

declare(strict_types=1);

namespace App\Bulk;

use App\Entity\Job;
use Doctrine\ORM\EntityManagerInterface;

/** Asked by the job runner before a child of a bulk operation starts: a canceled operation, or one with `onError: stop` after a failure, does not start further items. */
final readonly class BulkGuard
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function mustSkip(Job $job): bool
    {
        $parentId = $job->getParentJobId();
        if ($parentId === null) {
            return false;
        }
        $parent = $this->em->find(Job::class, $parentId);
        if ($parent === null || $parent->getType() !== BulkOperations::TYPE) {
            return false;
        }
        if (($parent->getResult()['canceled'] ?? false) === true) {
            return true;
        }
        if (($parent->getPayload()['onError'] ?? 'continue') === 'stop') {
            foreach ($this->em->getRepository(Job::class)->findBy(['parentJobId' => $parentId, 'status' => 'failed']) as $sibling) {
                if ($sibling->getErrorCode() !== 'bulk.canceled') {
                    return true;
                }
            }
        }

        return false;
    }
}
