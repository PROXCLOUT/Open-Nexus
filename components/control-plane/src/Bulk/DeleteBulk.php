<?php

declare(strict_types=1);

namespace App\Bulk;

use App\Api\ProblemException;
use App\Audit\Audit;
use App\Customer\CustomerController;
use App\Entity\Backup;
use App\Entity\Customer;
use App\Entity\Domain;
use App\Entity\Environment;
use App\Entity\Job;
use App\Entity\Project;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Entity\User;
use App\Job\JobFailure;
use App\Job\JobLog;
use App\Project\EnvironmentController;
use App\Project\ProjectController;
use App\Project\PurgeNowPlan;
use App\Security\Access;
use App\Security\InProject;
use App\Security\PurgeNow;
use App\Service\ServiceController;
use App\Subscription\SubscriptionController;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * `POST /system/bulk-delete`: deleting several services, environments, projects, subscriptions and customers in one go (`delete`: with retention period;
 * `purge_now`: "Endgültig löschen", `system.purge`). The items are keys `<type>:<id>`. Nothing is re-implemented: the dry run and the execution of every item are the
 * single actions of the controllers (`deleteProject`, `purgeProjectNow`, ...), run with the capability of that action, so a bulk deletion can never do what the
 * single one refuses, and the second signature of nexusd is demanded exactly as there (`Approvals::forCells`, one signature per server for all its cells).
 * An item that another selected item already takes along (a project of a selected subscription) is skipped with the reason, never deleted twice.
 */
final class DeleteBulk extends AbstractBulkHandler implements BulkObserver
{
    public const TYPES = ['environment' => Environment::class, 'project' => Project::class, 'subscription' => Subscription::class, 'service' => Service::class, 'customer' => Customer::class];
    /** capability of the single action "delete" per type (`purge_now` always needs `system.purge`) */
    private const DELETE_CAPABILITY = ['environment' => 'project.manage', 'project' => 'project.delete', 'subscription' => 'subscription.delete', 'service' => 'service.manage', 'customer' => 'customer.delete'];
    /** what the job of "Endgültig löschen" audits itself as `<kind>.purged` (with the reason) */
    private const PURGED_BY_JOB = ['environment', 'project', 'subscription'];
    public const MAX_REASON = 500;

    /** @var array<string, array<string, mixed>> */
    private array $probed = [];

    public function __construct(
        EntityManagerInterface $em,
        BulkCall $call,
        private readonly Access $access,
        private readonly Audit $audit,
        private readonly JobLog $log,
        private readonly PurgeNowPlan $purgePlan,
        private readonly EnvironmentController $environments,
        private readonly ProjectController $projects,
        private readonly SubscriptionController $subscriptions,
        private readonly ServiceController $services,
        private readonly CustomerController $customers,
    ) {
        parent::__construct($em, $call);
    }

    public function resource(): string
    {
        return 'deletions';
    }

    public function actions(): array
    {
        return ['delete' => 'project.delete', 'purge_now' => PurgeNow::CAPABILITY];
    }

    protected function params(): array
    {
        return ['delete' => ['reason', 'selection'], 'purge_now' => ['reason', 'selection']];
    }

    protected function optional(): array
    {
        return ['delete' => ['reason'], 'purge_now' => ['reason']];
    }

    public function validate(string $action, array $params): array
    {
        $params = parent::validate($action, $params);
        $reason = trim((string) ($params['reason'] ?? ''));
        $reason !== '' && (mb_strlen($reason) < 3 || mb_strlen($reason) > self::MAX_REASON) && throw ProblemException::invalid('reason', 'a reason of 3 to 500 characters');
        $selection = $params['selection'];
        is_array($selection) && array_is_list($selection) || throw ProblemException::invalid('selection', 'list of keys');
        $params['reason'] = $reason;
        $params['selection'] = array_values(array_unique(array_map(static fn ($k) => is_string($k) ? $k : throw ProblemException::invalid('selection', 'list of keys'), $selection)));
        sort($params['selection']);
        ksort($params);

        return $params;
    }

    public function resolve(User $user, array $filter): array
    {
        throw ProblemException::invalid('filter', 'not supported: name the items');
    }

    /** @return array{string, string} type and id of a key `<type>:<id>` */
    public static function split(string $key): array
    {
        [$type, $id] = array_pad(explode(':', $key, 2), 2, '');
        isset(self::TYPES[$type]) && $id !== '' || throw ProblemException::invalid('items', 'type (environment, project, subscription, service, customer) and id');

        return [$type, $id];
    }

    /** The name of an item the user may see, else null (a hidden or unknown item is never described). */
    public function nameOf(User $user, string $key): ?string
    {
        [$type, $id] = self::split($key);
        $entity = $this->em->find(self::TYPES[$type], $id);
        if ($entity === null || !$user->grants()->canSee($entity)) {
            return null;
        }

        return $this->label($entity);
    }

    public function inspect(User $user, string $action, string $id, array $params, Request $base): array
    {
        $key = $id;
        [$type, $ref] = self::split($key);
        $capability = $action === 'purge_now' ? PurgeNow::CAPABILITY : self::DELETE_CAPABILITY[$type];
        $entity = $this->access->load(self::TYPES[$type], $ref, $capability); // 404 hidden or unknown (the same answer for both), 403 without the capability

        foreach ($this->parents($entity) as $parentKey) {
            if (in_array($parentKey, $params['selection'], true) && $this->deletable($user, $action, $parentKey, $params, $base)) {
                throw ProblemException::conflict('bulk.covered_by_selection', ['by' => $this->nameOf($user, $parentKey) ?? $parentKey, 'byType' => explode(':', $parentKey, 2)[0]]);
            }
        }
        if ($entity instanceof Environment && $entity->isProduction()) {
            throw ProblemException::conflict('environment.production_protected'); // the production environment only goes with its project
        }
        $this->call->run($base, $capability, $this->body($action, $entity, $params, false, []), fn (Request $r) => $this->single($type, $action, $ref, $r, $user)); // the plan of the single action: refusals as there

        return ['name' => $this->label($entity), 'preview' => $this->preview($type, $entity)];
    }

    public function execute(User $user, string $action, string $id, array $params, Request $base): ?Job
    {
        [$type, $ref] = self::split($id);
        $capability = $action === 'purge_now' ? PurgeNow::CAPABILITY : self::DELETE_CAPABILITY[$type];
        $entity = $this->access->load(self::TYPES[$type], $ref, $capability);
        $approvals = \App\Api\Body::from($base)->all()['approvals'] ?? [];
        $name = $this->label($entity);
        $response = $this->call->run($base, $capability, $this->body($action, $entity, $params, true, is_array($approvals) ? $approvals : []), fn (Request $r) => $this->single($type, $action, $ref, $r, $user));
        $job = $this->jobOf($response);

        // "Endgültig löschen" of an environment, project or subscription is audited by its job as `<kind>.purged`; everything else gets its `<kind>.deleted` here
        if (!($action === 'purge_now' && in_array($type, self::PURGED_BY_JOB, true))) {
            $scope = $entity instanceof Customer ? [$entity->customerId(), null, null] : [$entity->customerId(), $entity->subscriptionId(), $entity instanceof InProject ? $entity->projectId() : null];
            $this->audit->recordIds($user->getEmail(), $type.'.deleted', $ref, ['name' => $name, 'delete_reason' => (string) $params['reason'], 'deleted_kind' => $type, 'immediate' => $action === 'purge_now', 'bulk' => true], ...$scope);
        }

        return $job;
    }

    public function steps(string $action, array $params, int $count): array
    {
        return [['plan.bulk_delete_each_checked', ['mode' => $action]]];
    }

    /** The step log of the parent job: one entry per item (failed ones last, so that the cut of a long log keeps them) */
    public function finished(Job $parent, array $items): void
    {
        $rank = ['succeeded' => 0, 'skipped' => 1, 'canceled' => 1, 'failed' => 2];
        usort($items, static fn (array $a, array $b) => ($rank[$a['status']] ?? 1) <=> ($rank[$b['status']] ?? 1));
        foreach ($items as $item) {
            $step = 'delete:'.$item['id'];
            $detail = (string) $item['name'];
            if ($item['status'] === 'succeeded') {
                $this->log->step($parent, $step, null, $detail, static fn () => null);
            } elseif ($item['status'] === 'failed') {
                $code = (string) ($item['error']['code'] ?? 'internal.error');
                try {
                    $this->log->step($parent, $step, null, $detail, static fn () => throw new JobFailure($code));
                } catch (JobFailure) {
                    // recorded as a failed step
                }
            } else {
                $this->log->skip($parent, $step, $detail.' ('.($item['error']['code'] ?? $item['status']).')');
            }
        }
    }

    /** @param array<string, mixed> $params */
    private function deletable(User $user, string $action, string $key, array $params, Request $base): bool
    {
        $cache = $action."\0".$key;
        if (!isset($this->probed[$cache])) {
            $this->probed[$cache] = ['ok' => false];
            try {
                $this->inspect($user, $action, $key, $params, $base);
                $this->probed[$cache] = ['ok' => true];
            } catch (ProblemException) {
                // the parent would not go: the item stands on its own
            }
        }

        return $this->probed[$cache]['ok'];
    }

    /** @return list<string> keys of the items that take this one along when selected */
    private function parents(object $entity): array
    {
        return match (true) {
            $entity instanceof Environment => ['project:'.$entity->projectId(), 'subscription:'.$entity->subscriptionId()],
            $entity instanceof Project => ['subscription:'.$entity->subscriptionId()],
            $entity instanceof Service => ['environment:'.$entity->getEnvironment()->getId(), 'project:'.$entity->projectId(), 'subscription:'.$entity->subscriptionId()],
            default => [],
        };
    }

    /**
     * @param array<string, mixed> $params
     * @param list<mixed>          $approvals
     *
     * @return array<string, mixed> body of the single action
     */
    private function body(string $action, object $entity, array $params, bool $confirm, array $approvals): array
    {
        if ($action === 'delete') {
            return ['confirm' => $confirm];
        }
        $body = ['confirm' => $confirm, 'confirmName' => $entity->getName()] + ($params['reason'] !== '' ? ['reason' => $params['reason']] : []);

        return $approvals === [] ? $body : $body + ['approvals' => $approvals];
    }

    private function single(string $type, string $action, string $id, Request $r, User $user): \Symfony\Component\HttpFoundation\JsonResponse
    {
        return match ([$type, $action]) {
            ['environment', 'delete'] => $this->environments->delete($id, $r, $user),
            ['environment', 'purge_now'] => $this->environments->purgeNow($id, $r, $user),
            ['project', 'delete'] => $this->projects->delete($id, $r, $user),
            ['project', 'purge_now'] => $this->projects->purgeNow($id, $r, $user),
            ['subscription', 'delete'] => $this->subscriptions->delete($id, $r, $user),
            ['subscription', 'purge_now'] => $this->subscriptions->purgeNow($id, $r, $user),
            ['service', 'delete'], ['service', 'purge_now'] => $this->services->delete($id, $r, $user), // no retention period: nothing to skip
            default => $this->customers->delete($id, $r, $user), // customers: hard delete, only when empty
        };
    }

    private function label(object $entity): string
    {
        return match (true) {
            $entity instanceof Environment => $entity->getProject()->getName().' / '.$entity->getName(),
            $entity instanceof Project, $entity instanceof Subscription, $entity instanceof Service, $entity instanceof Customer => $entity->getName(),
            default => '',
        };
    }

    /**
     * What goes, as counts, and the cells (with their server) that need the second signature.
     *
     * @return array<string, mixed>
     */
    private function preview(string $type, object $entity): array
    {
        $environments = match (true) {
            $entity instanceof Environment => [$entity],
            $entity instanceof Project => $this->purgePlan->cells($entity),
            $entity instanceof Subscription => array_merge([], ...array_map(fn (Project $p) => $this->purgePlan->cells($p), $this->em->getRepository(Project::class)->findBy(['subscription' => $entity], ['createdAt' => 'ASC', 'id' => 'ASC']))),
            default => [],
        };
        $counts = ['services' => 0, 'databases' => 0, 'domains' => 0, 'backups' => 0];
        foreach ($environments as $environment) {
            $counts['services'] += $this->count(Service::class, $environment);
            $counts['databases'] += $this->count(Service::class, $environment, "AND x.kind = 'database'");
            $counts['domains'] += $this->count(Domain::class, $environment);
            $counts['backups'] += $this->count(Backup::class, $environment);
        }
        if ($entity instanceof Service) {
            $counts['services'] = 1;
            $counts['databases'] = $entity->isDatabase() ? 1 : 0;
        }

        return [
            'type' => $type,
            'pending' => match (true) {
                $entity instanceof Environment, $entity instanceof Project => $entity->isPendingDeletion(),
                $entity instanceof Subscription => $entity->getStatus() === 'deleting',
                default => false,
            },
            'cells' => array_map(static fn (Environment $e) => ['id' => $e->getId(), 'name' => $e->cellId(), 'nodeId' => $e->getProject()->getNode()->getId(), 'nodeName' => $e->getProject()->getNode()->getName()], $environments),
        ] + $counts;
    }

    private function count(string $class, Environment $environment, string $more = ''): int
    {
        return (int) $this->em->createQuery('SELECT COUNT(x.id) FROM '.$class.' x WHERE x.environment = :e '.$more)->setParameter('e', $environment)->getSingleScalarResult();
    }
}
