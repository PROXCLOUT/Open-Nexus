<?php

declare(strict_types=1);

namespace App\Software;

use App\Entity\Project;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Entity\User;
use App\Hosting\Php\PhpFeed;
use App\Update\UpdateChecker;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The updates that can be applied, as `SoftwareUpdate`: PHP patch levels, newer store versions of installed extensions, catalog templates, and the
 * platform itself (operators only). What a person sees depends on their rights; `applicable` says whether they may apply it and the policy allows it.
 */
final class UpdateCenter
{
    /** @var array<string, array<string, mixed>> */
    private array $policies = [];

    public function __construct(
        private readonly InstalledSoftware $installed,
        private readonly UpdatePolicies $policy,
        private readonly UpdateChecker $updates,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function available(User $user): array
    {
        $items = $this->collect($user);
        if ($user->grants()->operator && ($platform = $this->platform($user)) !== null) {
            $items[] = $platform;
        }

        return $items;
    }

    /** Every update of every customer, as the maintenance planner sees it (no person, platform excluded) @return list<array<string, mixed>> */
    public function everything(): array
    {
        return $this->collect(null);
    }

    /** @return list<array<string, mixed>> */
    private function collect(?User $user): array
    {
        $grants = $user?->grants();
        $items = [];
        $this->policies = []; // per call: policies change between requests
        foreach ($this->installed->all() as $row) {
            if ($row['latest'] === null || $row['targetType'] === 'service' && $row['kind'] !== 'runtime' && $row['kind'] !== 'template') {
                continue;
            }
            $scope = ScopeRef::of($row);
            if ($grants !== null && !$grants->canSee($scope)) {
                continue;
            }
            $items[] = $this->wire($row, $grants === null || $grants->has('software.update', $scope));
        }

        return $items;
    }

    /** @return array<string, mixed>|null */
    public function find(User $user, string $targetId): ?array
    {
        foreach ($this->available($user) as $item) {
            if ($item['targetId'] === $targetId) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Pinned or not, what the effective policy of the target would do on its own.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function wire(array $row, bool $mayUpdate): array
    {
        $level = (string) $row['level'];
        $breaking = $level === 'major';
        $policy = $this->policyOf($row);
        $pinned = UpdatePolicies::pinned($policy['pins'], $row['componentId'], $row['version']);
        $auto = !$pinned && !$breaking && match ($policy['auto']) {
            'security_only' => $row['security'] && $level === 'patch',
            'minor' => $level !== 'major',
            default => false,
        };
        $service = $row['targetType'] === 'service' ? $this->em->find(Service::class, $row['targetId']) : null;
        $runnable = $service === null || $service->getStatus() === 'online';
        $isPhp = $row['componentId'] === 'php' && $row['kind'] === 'runtime';
        $minor = $isPhp ? PhpFeed::minorOf($row['version']) : null;

        return [
            'targetId' => $row['targetId'], 'targetType' => $row['targetType'], 'componentId' => $row['componentId'], 'componentKind' => $row['kind'], 'name' => $row['targetName'],
            'scope' => array_filter(['customerId' => $row['customerId'] ?: null, 'subscriptionId' => $row['subscriptionId'], 'projectId' => $row['projectId'] ?: null, 'environmentId' => $row['environmentId'], 'serviceId' => $row['serviceId']], static fn (mixed $v) => $v !== null),
            'fromVersion' => $row['version'], 'toVersion' => $row['latest'], 'level' => $level, 'security' => $row['security'], 'breaking' => $breaking,
            'summaryKey' => $row['security'] ? 'software.summary.security_fix' : ($breaking ? 'software.summary.breaking' : 'software.summary.new_version'),
            'eolDate' => $row['eolDate'], 'publishedAt' => $minor === null ? null : PhpFeed::release($minor)['latestAt'].'T00:00:00Z',
            'downtime' => $isPhp ? 'short' : 'none', 'backupRequired' => $breaking, 'trialInStagingAvailable' => $row['targetType'] === 'wordpress_install',
            'pinned' => $pinned, 'autoEligible' => $auto, 'applicable' => $mayUpdate && $runnable, 'requiresOperator' => false,
        ];
    }

    /** @return array<string, mixed>|null */
    private function platform(User $user): ?array
    {
        $status = $this->updates->status();
        $available = $status['available'] ?? null;
        if (!is_array($available)) {
            return null;
        }
        $level = InstalledSoftware::level((string) $status['current'], (string) $available['version']);

        return [
            'targetId' => 'platform', 'targetType' => 'platform', 'componentId' => 'platform', 'componentKind' => 'platform', 'name' => 'OpenNexus',
            'fromVersion' => (string) $status['current'], 'toVersion' => (string) $available['version'], 'level' => $level, 'security' => (bool) $available['security'], 'breaking' => false,
            'notes' => $available['notes'] ?? [], 'summaryKey' => $available['security'] ? 'software.summary.security_fix' : 'software.summary.new_version',
            'publishedAt' => $available['publishedAt'] ?? null, 'downtime' => 'restart', 'backupRequired' => false, 'trialInStagingAvailable' => false,
            'pinned' => false, 'autoEligible' => (bool) $available['security'], 'applicable' => $user->grants()->has('system.update'), 'requiresOperator' => true,
        ];
    }

    /** @param array<string, mixed> $row @return array{auto: string, pins: list<array<string, string>>} */
    private function policyOf(array $row): array
    {
        $key = ($row['subscriptionId'] ?? '').'|'.($row['projectId'] ?? '');
        if (!isset($this->policies[$key])) {
            $subscription = $row['subscriptionId'] === null ? null : $this->em->find(Subscription::class, $row['subscriptionId']);
            $project = $row['projectId'] === '' || $row['projectId'] === null ? null : $this->em->find(Project::class, $row['projectId']);
            $this->policies[$key] = $subscription === null ? ['auto' => 'off', 'pins' => []] : $this->policy->effectiveLevel($subscription, $project);
        }

        return $this->policies[$key];
    }
}
