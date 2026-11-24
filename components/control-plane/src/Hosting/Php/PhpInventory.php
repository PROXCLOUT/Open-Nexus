<?php

declare(strict_types=1);

namespace App\Hosting\Php;

use App\Entity\Service;
use App\Hosting\Runtime\RuntimeCatalog;
use App\Hosting\Runtime\RuntimeSpecs;
use Doctrine\ORM\EntityManagerInterface;

/** Which services run PHP, with which patch level, and what the feed says about it. */
final readonly class PhpInventory
{
    public function __construct(private EntityManagerInterface $em, private PhpStore $store)
    {
    }

    public static function isPhp(Service $service): bool
    {
        return $service->getKind() === 'website' && in_array($service->getSpec()['runtime'] ?? null, ['php', 'php-legacy'], true);
    }

    /** @return list<Service> every PHP website that is not being deleted (the platform has few hundred; a scan is fine until it has thousands) */
    public function services(): array
    {
        $found = [];
        foreach ($this->em->getRepository(Service::class)->findBy(['kind' => 'website']) as $service) {
            self::isPhp($service) && $service->getStatus() !== 'deleting' && $found[] = $service;
        }

        return $found;
    }

    /**
     * One service as the PHP pages show it.
     *
     * @return array{serviceId: string, name: string, subscriptionId: string|null, projectId: string, environmentId: string, version: string, patchVersion: string, patchKnown: bool, security: array<string, mixed>, eolStatus: string, upgrade: array{patch: string|null, autoPatch: bool}, status: string}
     */
    public function describe(Service $service, ?\DateTimeImmutable $now = null): array
    {
        $spec = $service->getSpec();
        $minor = RuntimeSpecs::phpFilled($spec['php'] ?? [])['version'];
        $recorded = $spec['phpState']['patch'] ?? null;
        $recorded !== null && PhpFeed::minorOf($recorded) !== $minor && $recorded = null; // the version was changed in the spec, the cell still has to follow (next deployment)
        $patch = $recorded ?? PhpFeed::latest($minor);
        $advisories = PhpFeed::advisoriesFor($patch);
        $latest = PhpFeed::latest($minor);
        $eol = RuntimeCatalog::PHP_VERSIONS[$minor] ?? null;

        return [
            'serviceId' => $service->getId(), 'name' => $service->getName(), 'subscriptionId' => $service->subscriptionId(), 'projectId' => $service->projectId(), 'environmentId' => $service->getEnvironment()->getId(),
            'version' => $minor, 'patchVersion' => $patch, 'patchKnown' => $recorded !== null,
            'security' => ['status' => PhpFeed::status($patch, $now), 'worstSeverity' => PhpFeed::worstSeverity($advisories), 'advisories' => $advisories],
            'eolStatus' => $eol === null ? 'supported' : RuntimeCatalog::eolStatus($eol, $now),
            'upgrade' => ['patch' => version_compare($patch, $latest, '<') ? $latest : null, 'autoPatch' => $this->store->autoPatch($service->getSubscription()->getPlan()->getId())],
            'status' => $service->getStatus(),
        ];
    }

    /**
     * Services with a flaw or on a version without security support (the "affected" ones), most severe first.
     *
     * @return list<array<string, mixed>>
     */
    public function affected(?\DateTimeImmutable $now = null): array
    {
        $rows = array_map(fn (Service $s) => $this->describe($s, $now), $this->services());
        $rows = array_values(array_filter($rows, static fn (array $r) => $r['security']['status'] !== 'ok' || $r['upgrade']['patch'] !== null));
        $rank = ['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];
        usort($rows, static fn (array $a, array $b) => [$rank[$a['security']['worstSeverity'] ?? ''] ?? 9, $a['name']] <=> [$rank[$b['security']['worstSeverity'] ?? ''] ?? 9, $b['name']]);

        return $rows;
    }
}
