<?php

declare(strict_types=1);

namespace App\Project;

use App\Api\ProblemException;
use App\Entity\Environment;
use App\Entity\Isolation;
use App\Entity\Job;
use App\Entity\Node;
use App\Entity\Project;
use App\Entity\Subscription;
use App\Entity\User;
use App\Job\JobQueue;
use App\Node\Nodes;
use App\Plan\Limits;
use Doctrine\ORM\EntityManagerInterface;

/** Creating a project: validation, placement on a node, the production environment and the `project.create` job. */
final readonly class Projects
{
    public const SLUG_PATTERN = '/^[a-z][a-z0-9-]{0,39}[a-z0-9]$/';
    private const TRANSLITERATE = ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'à' => 'a', 'ç' => 'c', 'ñ' => 'n'];

    public function __construct(private EntityManagerInterface $em, private Nodes $nodes, private JobQueue $jobs, private \App\Subscription\Usage $usage, private \App\Domain\ServerDomains $serverDomains)
    {
    }

    /**
     * Creates project and production environment (both `provisioning`) and enqueues `project.create`.
     *
     * @param array<string, int|float|null> $limitOverrides
     *
     * @throws ProblemException 409 customer.suspended|subscription.suspended|subscription.not_ready|project.exists|limit.exceeded|limit.exceeds_ceiling|node.*
     */
    public function create(Subscription $subscription, string $name, ?string $slug, ?Node $node, ?Isolation $isolation, array $limitOverrides, User|string $actor): Job
    {
        $subscription->getCustomer()->isSuspended() && throw ProblemException::conflict('customer.suspended');
        $subscription->isSuspended() && throw ProblemException::conflict('subscription.suspended');
        in_array($subscription->getStatus(), ['provisioning', 'active'], true) || throw ProblemException::conflict('subscription.not_ready');

        $max = $subscription->effectiveLimits()['maxProjects'];
        $this->usage->projectCount($subscription) >= $max && throw ProblemException::conflict('limit.exceeded', ['limit' => 'maxProjects', 'max' => $max]);
        Limits::narrow($subscription->effectiveLimits(), $limitOverrides);

        if ($slug !== null) {
            preg_match(self::SLUG_PATTERN, $slug) === 1 || throw ProblemException::invalid('slug', self::SLUG_PATTERN);
            $this->serverDomains->assertSlugAllowed($slug);
            $this->taken($subscription, $slug) && throw ProblemException::conflict('project.exists');
        } else {
            $slug = $this->freeSlug($subscription, self::slugify($name));
        }
        if ($node !== null) {
            $this->nodes->assertPlaceable($node);
        }

        $project = new Project($subscription, $node ?? $this->nodes->place(), $name, $slug, $isolation ?? $subscription->getIsolation(), $limitOverrides);
        $this->em->persist($project);
        $this->em->persist(new Environment($project, 'production', 'production'));
        $this->em->flush();

        return $this->jobs->enqueue('project.create', $actor, $project->getSlug(), ['projectId' => $project->getId()], $project, ['type' => 'project', 'id' => $project->getId()]);
    }

    /** "Bäckerei Müller" → "baeckerei-mueller" (2-41 characters, starts with a letter) */
    public static function slugify(string $text, int $max = 40): string
    {
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtr(mb_strtolower($text), self::TRANSLITERATE)) ?? '', '-');
        $slug = rtrim(substr(ltrim($slug, '0123456789-'), 0, $max), '-');

        return strlen($slug) >= 2 ? $slug : 'project-'.bin2hex(random_bytes(3));
    }

    private function freeSlug(Subscription $subscription, string $slug): string
    {
        for ($i = 1, $candidate = $slug; $this->taken($subscription, $candidate); ++$i) {
            $candidate = substr($slug, 0, 40 - strlen((string) $i)).'-'.($i + 1);
        }

        return $candidate;
    }

    private function taken(Subscription $subscription, string $slug): bool
    {
        return $this->em->getRepository(Project::class)->findOneBy(['subscription' => $subscription, 'slug' => $slug]) !== null
            || $this->serverDomains->slugReserved($slug); // a generated slug skips a name a server domain owns
    }
}
