<?php

declare(strict_types=1);

namespace App\Store;

use App\Audit\Audit;
use App\Backup\BackupTaker;
use App\Api\Body;
use App\Entity\Environment;
use App\Entity\Job;
use App\Entity\Service;
use App\Entity\StoreItem;
use App\Entity\StoreItemVersion;
use App\Event\Events;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use App\Service\DeployRunner;
use App\Service\ServiceSpec;
use App\Store\Stack\StackSpec;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Job types of the Store editor (ADR-0018): publish, disable, enable, delete, and the test run of the scripts in a disposable clone of an
 * environment. The clone is made from a snapshot (data is not copied), egress is limited to what the entry declares, and it is deleted
 * again whatever the outcome; the chosen environment itself is never touched.
 */
final readonly class StoreItemJobs implements JobAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private LocalStore $local,
        private Events $events,
        private Audit $audit,
        private StoreScripts $scripts,
        private BackupTaker $backups,
        private Cells $cells,
        private DeployRunner $deploy,
    ) {
    }

    public static function types(): array
    {
        return ['store.item_publish', 'store.item_disable', 'store.item_enable', 'store.item_delete', 'store.item_test_run'];
    }

    public function run(Job $job): ?array
    {
        $payload = $job->getPayload();
        $item = $this->em->find(StoreItem::class, $payload['itemId']);
        if ($item === null) {
            if ($job->getType() === 'store.item_delete') {
                return null; // retry of a finished delete
            }
            throw new JobFailure('storeitem.not_found');
        }

        return match ($job->getType()) {
            'store.item_publish' => $this->publish($item, $payload['version'], $job),
            'store.item_disable' => $this->disable($item, $job),
            'store.item_enable' => $this->enable($item, $job),
            'store.item_delete' => $this->delete($item, $job),
            default => $this->testRun($item, $job),
        };
    }

    public function failed(Job $job): void
    {
    }

    private function publish(StoreItem $item, string $version, Job $job): ?array
    {
        $row = $this->local->version($item, $version);
        if (!$row->isSealed()) {
            $this->local->assertValid($row->getContent());
            $row->seal();
            $item->publish($version);
            $this->em->flush();
            $this->done('store.item.published', $item, $job, ['item' => $item->getName(), 'version' => $version], ['version' => $version, 'digest' => $row->getDigest()]);
        }

        return null;
    }

    private function disable(StoreItem $item, Job $job): ?array
    {
        if ($item->getStatus() === 'published') {
            $count = $this->local->installationCount($item->getId());
            $item->disable();
            $this->em->flush();
            $this->done('store.item.disabled', $item, $job, ['item' => $item->getName(), 'installations' => $count], ['installations' => $count]);
        }

        return null;
    }

    private function enable(StoreItem $item, Job $job): ?array
    {
        if ($item->getStatus() === 'disabled') {
            $item->enable();
            $this->em->flush();
            $this->audit->recordIds($job->getActor(), 'store.item.enabled', $item->getId(), ['version' => (string) $item->getPublishedVersion()]);
        }

        return null;
    }

    private function delete(StoreItem $item, Job $job): ?array
    {
        $installations = $this->local->installationCount($item->getId());
        $installations > 0 && throw new JobFailure('storeitem.in_use', ['installations' => $installations]);
        $name = $item->getName();
        foreach ($this->local->versions($item) as $version) {
            $this->em->remove($version);
        }
        $this->em->remove($item);
        $this->em->flush();
        $this->events->publish('store.item.deleted', ['item' => $name], [], 'store.item.deleted:'.$job->getId());
        $this->audit->recordIds($job->getActor(), 'store.item.deleted', $item->getId(), ['name' => $name]);

        return null;
    }

    /**
     * The stack of a template inside the disposable clone (the real database and website of the environment are never touched): a new database
     * with its own credentials and the PHP website with the version, extensions and start directory of the stack. The connection string and the
     * address are built like for a real install and travel as environment values of the script (the connection string as a secret).
     *
     * @param array<string, mixed> $stack
     *
     * @return array{env: array<string, string>, secretKeys: list<string>, secretValues: list<string>}
     */
    private function provisionStack(Environment $environment, string $cell, array $stack, Job $job): array
    {
        $client = $this->cells->client($environment);
        $suffix = strtolower(substr($job->getId(), 0, 25));
        $out = ['env' => [], 'secretKeys' => [], 'secretValues' => []];
        if (($stack['website'] ?? null) !== null) {
            $w = $stack['website'];
            $php = ['version' => $w['php']['version'], 'extensions' => $w['php']['extensions']];
            $parsed = ServiceSpec::parse(Body::of(['kind' => 'website', 'website' => ['runtime' => 'php', 'documentRoot' => $w['documentRoot'], 'php' => $php]]), 'testsite');
            isset($w['node']) && $parsed['spec']['nodeTools'] = $w['node'];
            $service = new Service($environment, 'testsite', 'website', $parsed['spec']); // never persisted: it only carries the payload
            $service->adoptWorkload('s-'.$suffix.'w');
            $payload = $this->deploy->payload($service, null);
            if (isset($payload['php'])) { // as `RuntimeInstaller` does for a PHP version or settings the cell does not have yet
                $client->call('runtime.install', ['cell' => $cell, 'service' => $service->getWorkload(), 'kind' => 'php', 'version' => $php['version'], 'settings' => ['engine' => $payload['php']['engine'], 'workerMode' => $payload['php']['workerMode'], 'extensions' => $payload['php']['extensions']] + $payload['php']['settings']], $job->step('stack:php'));
            }
            $client->call('workload.deploy', ['cell' => $cell, 'service' => $service->getWorkload()] + $payload, $job->step('stack:website'));
        }
        foreach ($stack['requires'] ?? [] as $i => $require) {
            $version = StackSpec::databaseVersion($require);
            $name = 's-'.$suffix.chr(ord('d') + (int) $i); // same shape as a workload name: s- and 26 characters
            $created = $client->call('database.create', ['cell' => $cell, 'service' => $name, 'label' => 'test database', 'engine' => $require['engine'], 'version' => $version, 'database' => 'testdb'], $job->step('stack:database'.$i));
            $value = StackSpec::render($require, ['host' => $created['host'], 'port' => $created['port'], 'database' => $created['database'], 'username' => $created['username']], (string) $created['password'], $version);
            $out['env'][$require['as']] = $value;
            $out['secretKeys'][] = $require['as'];
            $out['secretValues'] = [...$out['secretValues'], $value, (string) $created['password']];
        }

        return $out;
    }

    /** @param array<string, scalar> $params @param array<string, scalar> $audit */
    private function done(string $event, StoreItem $item, Job $job, array $params, array $audit): void
    {
        $this->events->publish($event, $params, [], $event.':'.$item->getId().':'.$job->getId());
        $this->audit->recordIds($job->getActor(), $event, $item->getId(), $audit);
    }

    /** @return array<string, mixed> `StoreTestRunResult` */
    private function testRun(StoreItem $item, Job $job): array
    {
        $payload = $job->getPayload();
        $environment = $this->em->find(Environment::class, $payload['environmentId']) ?? throw new JobFailure('environment.not_found');
        $environment->isActive() || throw JobFailure::notReady();
        $row = $this->local->version($item, $payload['version']);
        $content = $row->getContent();
        $inputs = $this->scripts->unpack($payload['inputs']);
        $temporary = 'c-'.strtolower($job->getId());
        $client = $this->cells->client($environment);

        $backup = $this->backups->take($environment, mb_substr('store test run '.$item->getId(), 0, 80), 'manual', $job, 'testrun-backup');
        $runs = [];
        try {
            try {
                $client->call('cell.clone', [
                    'name' => $temporary, 'from' => ['cell' => $environment->cellId(), 'snapshotId' => (string) $backup->getNexusdId()], 'limits' => $environment->cellLimits(), 'copyData' => false,
                ], $job->step('clone'));
            } catch (NexusdException $e) {
                if ($e->httpStatus !== 409) { // 409: a retry finds its clone
                    throw $e;
                }
            }
            // a template with a stack: the clone gets what the install would create (database, PHP website with its extensions), before the network is closed (packages come from the mirrors)
            $linked = ($content['stack'] ?? null) === null ? null : $this->provisionStack($environment, $temporary, $content['stack'], $job);
            $client->call('cell.egress.set', ['name' => $temporary, 'mode' => 'strict', 'allow' => $content['egress']], $job->step('egress'));
            foreach (['install', 'healthcheck'] as $phase) {
                $run = $this->scripts->runIn($environment, $temporary, $item->getId(), $row->getVersion(), $phase, $content, $inputs, $job, $linked);
                if ($run === null) {
                    continue;
                }
                $runs[] = $run;
                if ($run['exitCode'] !== 0) {
                    break;
                }
            }
        } catch (NexusdException $e) {
            throw $e->isRetryable() ? $e : new JobFailure('store.test_run_failed', ['code' => $e->errorCode]);
        } finally {
            try {
                $client->call('cell.delete', ['name' => $temporary], $job->step('cleanup'));
            } catch (NexusdException) {
                // gone already, or nexusd is unreachable: the reconciler reports stray cells
            }
        }

        $passed = $runs !== [] && array_filter($runs, static fn (array $r) => $r['exitCode'] !== 0) === [];
        $this->audit->recordIds($job->getActor(), 'store.item.test_run', $item->getId(), ['version' => $row->getVersion(), 'environment' => $environment->getId(), 'passed' => $passed ? 'true' : 'false']);

        return ['itemId' => $item->getId(), 'version' => $row->getVersion(), 'environmentId' => $environment->getId(), 'passed' => $passed, 'runs' => $runs];
    }
}
