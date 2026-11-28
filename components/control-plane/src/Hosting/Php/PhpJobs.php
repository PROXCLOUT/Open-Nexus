<?php

declare(strict_types=1);

namespace App\Hosting\Php;

use App\Entity\Job;
use App\Entity\Service;
use App\Hosting\Runtime\RuntimeSpecs;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * `php.apply`: new settings or version for one service. `php.defaults_apply`: the changed system defaults for every service that follows them (same staggered, per-service rollback run).
 * `php.upgrade_bulk`: patch updates for many services, one after the other with a pause
 * between them (staggered); every service is checked and rolled back on its own, a failure does not stop the others.
 */
final readonly class PhpJobs implements JobAction
{
    public function __construct(private EntityManagerInterface $em, private PhpApplier $applier, private PhpInventory $inventory, private PhpPolicy $policy)
    {
    }

    public static function types(): array
    {
        return ['php.apply', 'php.upgrade_bulk', 'php.defaults_apply'];
    }

    public function run(Job $job): ?array
    {
        return $job->getType() === 'php.apply' ? $this->apply($job) : $this->bulk($job);
    }

    public function failed(Job $job): void
    {
    }

    /** @return array<string, mixed> */
    private function apply(Job $job): array
    {
        $p = $job->getPayload();
        $service = $this->em->find(Service::class, $p['serviceId']) ?? throw new JobFailure('service.not_found');
        PhpInventory::isPhp($service) || throw new JobFailure('service.kind_invalid');
        $service->getEnvironment()->getStatus() === 'provisioning' && throw JobFailure::notReady();

        return $this->applier->apply($service, $p['php'], $job, (string) ($p['reason'] ?? 'settings'));
    }

    /** @return array<string, mixed> */
    private function bulk(Job $job): array
    {
        $p = $job->getPayload();
        $ids = $p['serviceIds'];
        $items = [];
        foreach ($ids as $i => $id) {
            $items[] = $job->getType() === 'php.defaults_apply' ? $this->defaultsItem($id, $job) : $this->item($id, $job);
            $job->setResult(['items' => $items]);
            $this->em->flush();
            $pause = (int) ($p['staggerSeconds'] ?? 0);
            $pause > 0 && $i < count($ids) - 1 && sleep($pause);
        }
        $failed = count(array_filter($items, static fn (array $r) => $r['status'] === 'failed'));
        $failed === 0 || throw new JobFailure($job->getType() === 'php.defaults_apply' ? 'php.defaults_partial' : 'php.upgrade_partial', ['failed' => $failed, 'succeeded' => count(array_filter($items, static fn (array $r) => $r['status'] === 'succeeded'))]);

        return ['items' => $items];
    }

    /** @return array<string, mixed> */
    private function defaultsItem(string $id, Job $job): array
    {
        $service = $this->em->find(Service::class, $id);
        if ($service === null || !PhpInventory::isPhp($service)) {
            return ['serviceId' => $id, 'status' => 'skipped', 'reason' => 'service.not_found'];
        }
        if (!$this->policy->pendingDefaults($service)) {
            return ['serviceId' => $id, 'name' => $service->getName(), 'status' => 'skipped', 'reason' => 'php.defaults_up_to_date'];
        }
        try {
            $this->applier->apply($service, RuntimeSpecs::phpFilled($service->getSpec()['php'] ?? []), $job, 'defaults');

            return ['serviceId' => $id, 'name' => $service->getName(), 'status' => 'succeeded'];
        } catch (NexusdException|JobFailure $e) {
            return ['serviceId' => $id, 'name' => $service->getName(), 'status' => 'failed', 'code' => $e->errorCode, 'rolledBack' => !($e instanceof NexusdException && $e->isRetryable())];
        }
    }

    /** @return array<string, mixed> */
    private function item(string $id, Job $job): array
    {
        $service = $this->em->find(Service::class, $id);
        if ($service === null || !PhpInventory::isPhp($service)) {
            return ['serviceId' => $id, 'status' => 'skipped', 'reason' => 'service.not_found'];
        }
        $row = $this->inventory->describe($service);
        if ($row['upgrade']['patch'] === null) {
            return ['serviceId' => $id, 'name' => $service->getName(), 'status' => 'skipped', 'reason' => 'php.already_current'];
        }
        $php = RuntimeSpecs::phpFilled($service->getSpec()['php'] ?? []);
        try {
            $r = $this->applier->apply($service, $php, $job, 'bulk');

            return ['serviceId' => $id, 'name' => $service->getName(), 'status' => 'succeeded', 'from' => $r['fromPatch'], 'to' => $r['patch']];
        } catch (NexusdException|JobFailure $e) {
            // a node that could not be reached was not touched and not rolled back; everything else was put back by the applier
            return ['serviceId' => $id, 'name' => $service->getName(), 'status' => 'failed', 'code' => $e->errorCode, 'rolledBack' => !($e instanceof NexusdException && $e->isRetryable())];
        }
    }
}
