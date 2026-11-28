<?php

declare(strict_types=1);

namespace App\Store;

use App\Entity\Service;
use App\Entity\StoreItem;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Updates of installed store templates (ADR-0018, addendum "Updates"): is a newer PUBLISHED version of the entry there, what does the update
 * bring (release notes), and can it be done in place. An update runs the `update` script of the new version in the cell of the service
 * (`service.store_update`, {@see StoreUpdateJobs}); it cannot when the stack changed between the versions (database and website have to be
 * created, which only an install does) or when the new version has no `update` script: then the service is installed again next to the old one
 * ("Neu installieren", the guided migration) and the old one is deleted once the new one runs.
 */
final readonly class StoreUpdates
{
    public const STACK_CHANGED = 'stack_changed';
    public const NO_UPDATE_SCRIPT = 'no_update_script';

    public function __construct(private EntityManagerInterface $em, private LocalStore $local, private TemplateRuns $runs)
    {
    }

    /**
     * The update state of a service (`Service.storeUpdate`); null for everything that is not a service of a local template.
     *
     * @return array<string, mixed>|null
     */
    public function info(Service $service, bool $detail = false): ?array
    {
        if (!$service->isScriptTemplate()) {
            return null;
        }
        $spec = $service->getSpec();
        $itemId = (string) $spec['catalogId'];
        $installed = (string) ($spec['version'] ?? '');
        $item = $this->local->entity($itemId);
        // a disabled entry offers no update (it is withdrawn), an unpublished working copy never does
        $latest = $item !== null && $item->getStatus() === 'published' ? $item->getPublishedVersion() : null;
        $available = $latest !== null && $installed !== '' && version_compare($latest, $installed, '>');
        $info = [
            'itemId' => $itemId, 'itemName' => $item?->getName() ?? $itemId, 'installedVersion' => $installed, 'latestVersion' => $latest, 'updateAvailable' => $available,
            'blocked' => null, 'lastFailure' => $spec['updateFailure'] ?? null, 'replacedBy' => $this->replacedBy($service),
        ];
        if (!$available || $item === null) {
            return $info;
        }
        $info['blocked'] = $this->blocked($item, $installed, (string) $latest);
        if ($detail) {
            $content = $this->local->version($item, (string) $latest)->getContent();
            $info['releaseNotes'] = $this->releaseNotes($item, $installed, (string) $latest);
            $info['askFor'] = $this->runs->askFor($service, $content['inputs']);
        }

        return $info;
    }

    /** Why the update cannot run in place (`stack_changed`, `no_update_script`), null when it can. */
    public function blocked(StoreItem $item, string $from, string $to): ?string
    {
        $old = $this->local->version($item, $from)->getContent();
        $new = $this->local->version($item, $to)->getContent();
        if (($old['stack'] ?? null) != ($new['stack'] ?? null)) {
            return self::STACK_CHANGED;
        }

        return ($new['scripts']['update'] ?? null) === null ? self::NO_UPDATE_SCRIPT : null;
    }

    /** @return list<array{version: string, changelog: string}> notes of the published versions after `$from` up to `$to`, oldest first */
    public function releaseNotes(StoreItem $item, string $from, string $to): array
    {
        $notes = [];
        foreach ($this->local->versions($item) as $row) {
            $v = $row->getVersion();
            if ($row->isSealed() && version_compare($v, $from, '>') && version_compare($v, $to, '<=') && ($row->getChangelog() ?? '') !== '') {
                $notes[] = ['version' => $v, 'changelog' => (string) $row->getChangelog()];
            }
        }
        usort($notes, static fn (array $a, array $b) => version_compare($a['version'], $b['version']));

        return $notes;
    }

    /** @return list<array<string, mixed>> every service of a template with a newer published version (`StoreUpdateItem`), for the operator overview */
    public function all(): array
    {
        $rows = [];
        foreach ($this->em->getRepository(Service::class)->findBy(['kind' => 'catalog']) as $service) {
            $info = $this->info($service);
            if ($info === null || $info['updateAvailable'] !== true) {
                continue;
            }
            $environment = $service->getEnvironment();
            $rows[] = [
                'serviceId' => $service->getId(), 'name' => $service->getName(), 'status' => $service->getStatus(),
                'environmentId' => $environment->getId(), 'projectId' => $service->projectId(), 'projectName' => $environment->getProject()->getName(),
                'subscriptionId' => $service->subscriptionId(), 'subscriptionName' => $environment->getSubscription()->getName(),
            ] + array_intersect_key($info, array_flip(['itemId', 'itemName', 'installedVersion', 'latestVersion', 'blocked', 'lastFailure', 'replacedBy']));
        }
        usort($rows, static fn (array $a, array $b) => [$a['itemName'], $a['name']] <=> [$b['itemName'], $b['name']]);

        return $rows;
    }

    /** @return array{id: string, name: string}|null the service that was installed as the replacement of this one (guided migration) */
    private function replacedBy(Service $service): ?array
    {
        foreach ($this->em->getRepository(Service::class)->findBy(['environment' => $service->getEnvironment(), 'kind' => 'catalog']) as $other) {
            if (($other->getSpec()['replaces']['serviceId'] ?? null) === $service->getId()) {
                return ['id' => $other->getId(), 'name' => $other->getName()];
            }
        }

        return null;
    }
}
