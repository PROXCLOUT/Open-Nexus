<?php

declare(strict_types=1);

namespace App\Project;

use App\Entity\Isolation;
use App\Entity\Membership;
use App\Entity\Project;
use App\Entity\User;
use App\Job\JobQueue;
use App\Security\Role;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ProjectCreator
{
    public function __construct(private EntityManagerInterface $em, private JobQueue $jobs)
    {
    }

    public function create(User $owner, string $name, Isolation $isolation = Isolation::Standard): Project
    {
        $repository = $this->em->getRepository(Project::class);
        $slug = SlugGenerator::cellName($name);
        while ($repository->findOneBy(['slug' => $slug])) {
            $slug = SlugGenerator::cellName($name, bin2hex(random_bytes(2)));
        }

        $project = new Project($name, $slug, $isolation);
        $this->em->persist($project);
        $this->em->persist(new Membership($owner, $project, Role::Owner));
        $this->em->flush();
        $this->jobs->enqueue('project.provision', $project, $owner->getEmail(), $slug);

        return $project;
    }
}
