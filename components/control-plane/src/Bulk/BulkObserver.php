<?php

declare(strict_types=1);

namespace App\Bulk;

use App\Entity\Job;

/** A handler that wants to know when an operation of its resource has ended (the software handler reports applied and failed updates). */
interface BulkObserver
{
    /** @param list<array<string, mixed>> $items `BulkItemResult` of the finished operation */
    public function finished(Job $parent, array $items): void;
}
