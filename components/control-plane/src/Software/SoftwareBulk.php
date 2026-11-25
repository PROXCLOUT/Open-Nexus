<?php

declare(strict_types=1);

namespace App\Software;

use App\Api\ProblemException;
use App\Bulk\AbstractBulkHandler;
use App\Bulk\BulkCall;
use App\Bulk\BulkObserver;
use App\Entity\ExtensionInstallation;
use App\Entity\Job;
use App\Entity\Service;
use App\Entity\User;
use App\Event\Events;
use App\Hosting\Php\PhpController;
use App\Job\JobQueue;
use App\Store\ExtensionController;
use App\Update\MaintenanceSettings;
use App\Update\MaintenanceWindow;
use App\Entity\WordpressInstall;
use App\Wordpress\WordpressStaging;
use App\Wordpress\WordpressUpdates;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * `POST /software/updates/apply`: a software update is one bulk item per target. PHP patch levels run the PHP upgrade (snapshot, health check, rollback), extensions
 * their update (more rights are never granted silently), the platform the system update. The operation runs in the maintenance window unless `when` is `now`.
 */
final class SoftwareBulk extends AbstractBulkHandler implements BulkObserver
{
    public function __construct(
        EntityManagerInterface $em,
        BulkCall $call,
        private readonly UpdateCenter $center,
        private readonly PhpController $php,
        private readonly ExtensionController $extensions,
        private readonly JobQueue $jobs,
        private readonly MaintenanceSettings $maintenance,
        private readonly Events $events,
        private readonly ClockInterface $clock,
        private readonly WordpressUpdates $wordpress,
        private readonly WordpressStaging $staging,
    ) {
        parent::__construct($em, $call);
    }

    public function resource(): string
    {
        return 'software';
    }

    public function actions(): array
    {
        return ['apply' => 'software.update'];
    }

    protected function params(): array
    {
        return ['apply' => ['acknowledge', 'overridePins', 'toVersions', 'trialInStaging', 'when']];
    }

    protected function optional(): array
    {
        return ['apply' => ['acknowledge', 'overridePins', 'toVersions', 'trialInStaging', 'when']];
    }

    public function validate(string $action, array $params): array
    {
        $params = parent::validate($action, $params) + ['acknowledge' => [], 'overridePins' => false, 'toVersions' => [], 'trialInStaging' => false, 'when' => 'maintenance_window'];
        ksort($params);

        return $params;
    }

    public function resolve(User $user, array $filter): array
    {
        return array_values(array_map(static fn (array $u) => $u['targetId'], array_filter($this->center->available($user), static fn (array $u) => $u['applicable'] && $u['targetType'] !== 'platform')));
    }

    public function startDelay(array $params): int
    {
        if (($params['when'] ?? 'maintenance_window') === 'now') {
            return 0;
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $slot = MaintenanceWindow::nextOrCurrent($this->maintenance->get()['window'], $now);

        return $slot['inside'] ? 0 : max(0, $slot['start']->getTimestamp() - $now->getTimestamp());
    }

    public function inspect(User $user, string $action, string $id, array $params, Request $base): array
    {
        $update = $this->center->find($user, $id) ?? throw ProblemException::notFound('software.target_not_found');
        $cap = $update['targetType'] === 'platform' ? 'system.update' : 'software.update';
        $allowed = $update['targetType'] === 'platform' ? $user->grants()->has($cap) : $user->grants()->has($cap, new ScopeRef((string) ($update['scope']['customerId'] ?? ''), $update['scope']['subscriptionId'] ?? null, (string) ($update['scope']['projectId'] ?? '')));
        $allowed || throw new ProblemException(403, 'auth.forbidden', ['capability' => $cap]);

        $to = (string) ($params['toVersions'][$id] ?? $update['toVersion']);
        version_compare($to, $update['fromVersion'], '>') || throw new ProblemException(422, 'software.downgrade_forbidden');
        $to === $update['toVersion'] || throw ProblemException::conflict('update.version_changed', ['available' => $update['toVersion']]);
        $update['breaking'] && !in_array($id, $params['acknowledge'], true) && throw ProblemException::conflict('software.breaking_not_acknowledged');
        $update['pinned'] && $params['overridePins'] !== true && throw ProblemException::conflict('software.pinned');
        // trial run: only WordPress sites have a staging clone mechanism (`wordpress.clone_staging`); other targets stay `software.trial_unavailable`
        $params['trialInStaging'] === true && $update['targetType'] !== 'wordpress_install' && throw ProblemException::conflict('software.trial_unavailable');
        $update['applicable'] || throw ProblemException::conflict('service.not_running');

        $warnings = [];
        if ($update['targetType'] === 'service') {
            $update['componentId'] === 'php' || throw ProblemException::conflict('software.template_unsupported');
            $warnings = $this->planned($this->php($user, $base, (string) $update['scope']['serviceId'], false))['warnings'];
        } elseif ($update['targetType'] === 'wordpress_install') {
            $install = $this->em->find(WordpressInstall::class, $id) ?? throw ProblemException::notFound('software.target_not_found');
            $this->wordpress->resolve($install, ['core' => true]); // 422 when the core is current
            if ($params['trialInStaging'] === true) { // 409 wordpress.staging_unavailable without room in the limit; an existing staging clone is replaced
                $replace = $this->staging->check($install, true);
                $warnings[] = ['key' => 'plan.wordpress_trial_only_staging', 'params' => []];
                $replace !== null && $warnings[] = ['key' => 'plan.wordpress_overwrite_staging', 'params' => ['name' => $replace->getName()]];
            } else {
                $warnings[] = ['key' => 'plan.downtime_short', 'params' => []];
            }
        } elseif ($update['targetType'] === 'extension_installation') {
            $this->extension($user, $base, $update, false); // 409 extension.permission_change_requires_consent and the like
        } else {
            $warnings[] = ['key' => 'plan.reboot_required', 'params' => []];
        }
        $update['breaking'] && $warnings[] = ['key' => 'plan.backup_before', 'params' => []];

        return ['name' => $update['name'], 'preview' => ['component' => $update['componentId'], 'from' => $update['fromVersion'], 'to' => $to, 'level' => $update['level'], 'security' => $update['security'], 'downtime' => $update['downtime']], 'warnings' => $warnings];
    }

    public function execute(User $user, string $action, string $id, array $params, Request $base): ?Job
    {
        $update = $this->center->find($user, $id) ?? throw ProblemException::notFound('software.target_not_found');
        if ($update['targetType'] === 'platform') {
            return $this->jobs->enqueue('system.update', $user, 'host', ['version' => $update['toVersion']], null, ['type' => 'system', 'id' => 'host']);
        }

        if ($update['targetType'] === 'wordpress_install') { // the same job as on the WordPress page: snapshot, update, health check, rollback
            $install = $this->em->find(WordpressInstall::class, $id) ?? throw ProblemException::notFound('software.target_not_found');

            $payload = $this->wordpress->resolve($install, ['core' => true])['payload'];
            if (($params['trialInStaging'] ?? false) === true) { // the update runs on a fresh staging clone only; production stays as it is
                return $this->staging->start($install, $user, $this->staging->check($install, true), ['thenUpdate' => $payload]);
            }

            return $this->wordpress->enqueue($install, $user, $payload);
        }

        return $this->jobOf($update['targetType'] === 'service' ? $this->php($user, $base, (string) $update['scope']['serviceId'], true) : $this->extension($user, $base, $update, true));
    }

    public function steps(string $action, array $params, int $count): array
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $start = $now->modify('+'.$this->startDelay($params).' seconds')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');

        return [['plan.software_apply', ['count' => $count]], 'plan.php_health_check_rollback', ($params['when'] ?? '') === 'now' ? 'plan.software_when_now' : ['plan.software_window', ['start' => $start]]];
    }

    public function finished(Job $parent, array $items): void
    {
        $byId = [];
        foreach ($parent->getPayload()['items'] as $planned) {
            $byId[$planned['id']] = $planned;
        }
        foreach ($items as $item) {
            $preview = (array) ($byId[$item['id']]['preview'] ?? []);
            if (!in_array($item['status'], ['succeeded', 'failed'], true) || $item['jobId'] === null) {
                continue;
            }
            $ids = $this->idsOf($item['id']);
            $component = (string) ($preview['component'] ?? 'software');
            if ($item['status'] === 'succeeded') {
                $this->events->publish('software.update_applied', ['component' => $component, 'from' => (string) ($preview['from'] ?? ''), 'to' => (string) ($preview['to'] ?? ''), 'service' => (string) $item['name'], 'subscription' => $this->subscriptionName($ids)], $ids, 'software.update_applied:'.$item['jobId']);
            } else {
                $this->events->publish('software.update_failed', ['component' => $component, 'version' => (string) ($preview['to'] ?? ''), 'service' => (string) $item['name'], 'subscription' => $this->subscriptionName($ids), 'code' => (string) ($item['error']['code'] ?? 'internal.error'), 'rolledBack' => 'yes'], $ids, 'software.update_failed:'.$item['jobId']);
            }
        }
    }

    /** @param array<string, mixed> $update */
    private function extension(User $user, Request $base, array $update, bool $confirm): \Symfony\Component\HttpFoundation\JsonResponse
    {
        return $this->call->run($base, 'software.update', ['toVersion' => $update['toVersion'], 'confirm' => $confirm], fn (Request $r) => $this->extensions->update((string) $update['scope']['projectId'], (string) $update['targetId'], $r, $user));
    }

    private function php(User $user, Request $base, string $serviceId, bool $confirm): \Symfony\Component\HttpFoundation\JsonResponse
    {
        return $this->call->run($base, 'software.update', ['target' => 'patch', 'confirm' => $confirm], fn (Request $r) => $this->php->upgrade($serviceId, $r, $user));
    }

    /** @return array<string, string> */
    private function idsOf(string $targetId): array
    {
        $service = $this->em->find(Service::class, $targetId);
        $extension = $service === null ? $this->em->find(ExtensionInstallation::class, $targetId) : null;
        $entity = $service ?? $extension ?? $this->em->find(WordpressInstall::class, $targetId);

        return $entity === null ? [] : array_filter(['customerId' => $entity->customerId(), 'subscriptionId' => $entity->subscriptionId(), 'serviceId' => $service?->getId()]);
    }

    /** @param array<string, string> $ids */
    private function subscriptionName(array $ids): string
    {
        return isset($ids['subscriptionId']) ? ($this->em->find(\App\Entity\Subscription::class, $ids['subscriptionId'])?->getName() ?? '') : '';
    }
}
