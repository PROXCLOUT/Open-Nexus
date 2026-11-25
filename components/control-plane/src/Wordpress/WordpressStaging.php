<?php

declare(strict_types=1);

namespace App\Wordpress;

use App\Api\ProblemException;
use App\Entity\Environment;
use App\Entity\Job;
use App\Entity\User;
use App\Entity\WordpressInstall;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Clone of a WordPress site to the staging environment of its project (and the trial run of an update on that clone). The clone itself is the
 * ordinary environment clone (`cell.clone` from a fresh backup of the source with data, services copied, secrets NOT copied); this class decides
 * whether a staging environment may be made (limit `maxEnvironmentsPerProject`), which existing one is replaced and starts the job
 * `wordpress.clone_staging`, which then replaces the site address in the clone (`wp.search_replace`).
 *
 * Replacing = the existing staging environment is marked for deletion (cell stopped, purge after the grace period, like `deleteEnvironment`) and a
 * new one is cloned: the name stays, the cell is new.
 */
final readonly class WordpressStaging
{
    public function __construct(private EntityManagerInterface $em, private WordpressUpdates $updates)
    {
    }

    /**
     * @return Environment|null the staging environment this clone would replace
     *
     * @throws ProblemException 409 wordpress.staging_unavailable|environment.not_ready, 422 validation.failed (replace without `overwrite`)
     */
    public function check(WordpressInstall $install, bool $overwrite): ?Environment
    {
        $source = $install->getEnvironment();
        $source->isActive() || throw ProblemException::conflict('environment.not_ready');
        $source->getKind() === 'staging' && throw ProblemException::conflict('wordpress.staging_unavailable', ['reason' => 'source_is_staging']);
        $project = $source->getProject();
        $existing = null;
        foreach ($this->em->getRepository(Environment::class)->findBy(['project' => $project, 'kind' => 'staging'], ['createdAt' => 'DESC']) as $candidate) {
            if (in_array($candidate->getStatus(), ['active', 'stopped', 'error'], true)) {
                $existing = $candidate;
                break;
            }
        }
        $max = (int) $project->effectiveLimits()['maxEnvironmentsPerProject'];
        $others = (int) $this->em->createQuery('SELECT COUNT(e.id) FROM '.Environment::class." e WHERE e.project = :p AND e.kind <> 'production' AND e.status <> 'deleting'")->setParameter('p', $project)->getSingleScalarResult();
        $others - ($existing === null ? 0 : 1) >= $max && throw ProblemException::conflict('wordpress.staging_unavailable', ['limit' => 'maxEnvironmentsPerProject', 'max' => $max]);
        $existing !== null && !$overwrite && throw ProblemException::invalid('overwrite', 'true: the existing staging environment "'.$existing->getName().'" is replaced');

        return $existing;
    }

    /**
     * Creates the record of the new staging environment and starts the job.
     *
     * @param array<string, mixed> $options discourageIndexing, disableMail, thenUpdate (payload of `wordpress.update`)
     */
    public function start(WordpressInstall $install, User $actor, ?Environment $replace, array $options = []): Job
    {
        $source = $install->getEnvironment();
        $staging = new Environment($source->getProject(), 'staging', $replace?->getName() ?? 'staging', null, $source->getId());
        $this->em->persist($staging);
        $this->em->flush();

        return $this->updates->enqueueType('wordpress.clone_staging', $install, $actor, [
            'environmentId' => $staging->getId(), 'replaceId' => $replace?->getId(),
            'discourageIndexing' => (bool) ($options['discourageIndexing'] ?? true), 'disableMail' => (bool) ($options['disableMail'] ?? true),
            'thenUpdate' => $options['thenUpdate'] ?? null,
        ]);
    }
}
