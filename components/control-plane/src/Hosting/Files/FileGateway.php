<?php

declare(strict_types=1);

namespace App\Hosting\Files;

use App\Api\ProblemException;
use App\Backup\BackupTaker;
use App\Entity\Backup;
use App\Entity\Environment;
use App\Entity\Service;
use App\Hosting\HostingErrors;
use App\Nexusd\Cells;
use App\System\Settings;
use Doctrine\ORM\EntityManagerInterface;

/** The one way to `files.*`: target (environment or one of its services), path rules, error mapping, snapshot before changes (N3), limits from the settings. */
final readonly class FileGateway
{
    public const MAX_TEXT_BYTES = 5242880;

    public function __construct(private Cells $cells, private EntityManagerInterface $em, private BackupTaker $backups, private Settings $settings)
    {
    }

    /** @throws ProblemException 404 service.not_found, 409 environment.not_ready */
    public function target(Environment $environment, ?string $serviceId): Environment|Service
    {
        $environment->isActive() || $environment->getStatus() === 'suspended' || throw ProblemException::conflict('environment.not_ready');
        if ($serviceId === null || $serviceId === '') {
            return $environment;
        }
        $service = $this->em->find(Service::class, $serviceId);
        $service !== null && $service->getEnvironment()->getId() === $environment->getId() && !$service->isDatabase() || throw ProblemException::notFound('service.not_found');

        // a script-template service (local store item) has no workload at nexusd: its files and shell are the cell root's (nexusd would answer service.not_found)
        return $service->isScriptTemplate() ? $environment : $service;
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    public function call(Environment|Service $target, string $op, array $args): array
    {
        $args = $target instanceof Environment ? ['service' => null] + $args : $args;

        return HostingErrors::guard(fn () => $this->cells->call($target, $op, $args));
    }

    /** @return array{bool, string|null} `ephemeral` and `warningKey`: containers from Git or Compose lose changes at the next deployment */
    public function ephemeral(Environment|Service $target): array
    {
        $ephemeral = $target instanceof Service && ($target->getKind() === 'catalog' || $target->getKind() === 'app' && ($target->getSpec()['runtime'] ?? 'container') !== 'node');

        return [$ephemeral, $ephemeral ? 'files.ephemeral_warning' : null];
    }

    /** Relative to the root, normalized with a leading slash; `..`, NUL and control characters are refused (nexusd checks again). */
    public function path(string $path, string $field = 'path'): string
    {
        if (strlen($path) > 1024 || preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
            throw new ProblemException(422, 'files.path_invalid', ['field' => $field]);
        }
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '..') {
                throw new ProblemException(422, 'files.path_invalid', ['field' => $field]);
            }
            $part === '' || $part === '.' || $parts[] = $part;
        }

        return '/'.implode('/', $parts);
    }

    /** `settings.files.<name>` as integer */
    public function limit(string $name, int $default): int
    {
        return (int) ($this->settings->get('files.'.$name) ?? $default);
    }

    /**
     * Snapshot of the cell before a file is overwritten, moved over, deleted or extracted; an earlier one inside
     * `snapshotMinIntervalSeconds` is reused. @return Backup|null the backup row
     */
    public function snapshot(Environment $environment, string $why): ?Backup
    {
        $since = new \DateTimeImmutable('-'.$this->limit('snapshotMinIntervalSeconds', 60).' seconds');
        $latest = $this->em->createQueryBuilder()->select('b')->from(Backup::class, 'b')
            ->where('b.environment = :e AND b.label LIKE :l AND b.createdAt >= :since AND b.status = :ready')
            ->setParameter('e', $environment)->setParameter('l', 'files:%')->setParameter('since', $since)->setParameter('ready', 'ready')->orderBy('b.createdAt', 'DESC')->setMaxResults(1)->getQuery()->getOneOrNullResult();
        if ($latest !== null) {
            return $latest;
        }
        $snapshot = HostingErrors::guard(fn () => $this->cells->call($environment, 'snapshot.create', ['label' => 'files: '.mb_substr($why, 0, 60), 'quiesce' => false]));

        return $this->backups->adopt($environment, 'files: '.mb_substr($why, 0, 60), 'manual', (string) $snapshot['id']);
    }
}
