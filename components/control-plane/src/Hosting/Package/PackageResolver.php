<?php

declare(strict_types=1);

namespace App\Hosting\Package;

use App\Api\ProblemException;
use App\Entity\Service;
use App\Entity\StoreSource;
use App\Hosting\HostingErrors;
use App\Nexusd\Cells;
use App\System\Settings;
use Doctrine\ORM\EntityManagerInterface;

/** `package.resolve` (read only) plus the source rules and the scan: what the plan and the lookup show. */
final readonly class PackageResolver
{
    private const KIND = ['npm' => 'npm-registry', 'apt' => 'apt-snapshot'];

    public function __construct(private Cells $cells, private EntityManagerInterface $em, private PackageScan $scan, private Settings $settings)
    {
    }

    /**
     * The source a package may come from: an enabled one of the kind (community only with `settings.store.allowCommunity`);
     * without any configured source the node mirror applies (trust `official`).
     *
     * @return array{trust: string, sourceId: string|null}
     *
     * @throws ProblemException 422 package.source_not_allowed
     */
    public function source(string $source): array
    {
        $configured = $this->em->getRepository(StoreSource::class)->findBy(['type' => self::KIND[$source]]);
        if ($configured === []) {
            return ['trust' => 'official', 'sourceId' => null];
        }
        $community = $this->settings->get('store.allowCommunity', '0') === '1';
        foreach ($configured as $s) {
            if ($s->isEnabled() && ($s->getTrust() !== 'community' || $community)) {
                return ['trust' => $s->getTrust(), 'sourceId' => $s->getId()];
            }
        }

        throw new ProblemException(422, 'package.source_not_allowed', ['source' => $source]);
    }

    /**
     * @return array{resolved: array<string, mixed>, tree: list<array<string, mixed>>, scan: array<string, mixed>, blockReasons: list<string>, trust: string, sourceId: string|null, totalBytes: int}
     *
     * @throws ProblemException
     */
    public function resolve(Service $service, string $source, string $name, ?string $version, ?string $snapshot): array
    {
        $origin = $this->source($source);
        $args = ['source' => $source, 'name' => $name, 'version' => $version] + ($snapshot === null ? [] : ['snapshot' => $snapshot]);
        $result = HostingErrors::guard(fn () => $this->cells->call($service, 'package.resolve', $args));
        $scanned = $this->scan->scan($result, $source);

        return ['resolved' => $result['resolved'] ?? [], 'tree' => $result['tree'] ?? [], 'totalBytes' => (int) ($result['totalBytes'] ?? 0)] + $scanned + $origin;
    }
}
