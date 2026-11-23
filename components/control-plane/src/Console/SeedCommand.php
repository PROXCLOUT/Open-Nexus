<?php

declare(strict_types=1);

namespace App\Console;

use App\Entity\Membership;
use App\Entity\Project;
use App\Entity\Runtime;
use App\Entity\User;
use App\Project\ProjectCreator;
use App\Project\SiteCreator;
use App\Security\Role;
use App\Security\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand('nexus:dev:seed', 'Create demo users and projects (dev only, idempotent)')]
final readonly class SeedCommand
{
    public function __construct(
        private EntityManagerInterface $em,
        private UserFactory $users,
        private ProjectCreator $projects,
        private SiteCreator $sites,
        #[Autowire('%kernel.environment%')]
        private string $environment,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        if ($this->environment === 'prod') {
            $io->error('Demo data with known passwords must not be created in production.');

            return 1;
        }

        $this->user('admin@example.test', 'Admin', 'admin', operator: true);
        $kunde = $this->user('kunde@example.test', 'Karin Kunde', 'kunde');
        $agentur = $this->user('agentur@example.test', 'Alex Agentur', 'agentur');
        $dev = $this->user('dev@example.test', 'Dana Dev', 'dev');

        $baeckerei = $this->project($kunde, 'Bäckerei Müller', 'Webseite', Runtime::Php);
        $shop = $this->project($agentur, 'Agentur Shop', 'Shop', Runtime::Php);
        if ($shop !== null) {
            $this->em->persist(new Membership($dev, $shop, Role::Developer));
            $this->em->flush();
        }

        $io->success('Demo data ready. Projects start as "provisioning" until a worker runs: bin/console messenger:consume async -vv');
        $io->table(['E-Mail', 'Password', 'Role'], [
            ['admin@example.test', 'admin', 'operator'],
            ['kunde@example.test', 'kunde', 'owner of Bäckerei Müller'],
            ['agentur@example.test', 'agentur', 'owner of Agentur Shop'],
            ['dev@example.test', 'dev', 'developer on Agentur Shop'],
        ]);

        return 0;
    }

    private function user(string $email, string $name, string $password, bool $operator = false): User
    {
        return $this->em->getRepository(User::class)->findOneBy(['email' => $email])
            ?? $this->users->create($email, $name, $password, 'de', $operator);
    }

    /** @return Project|null null when it already existed */
    private function project(User $owner, string $name, string $siteName, Runtime $runtime): ?Project
    {
        if ($this->em->getRepository(Project::class)->findOneBy(['name' => $name])) {
            return null;
        }
        $project = $this->projects->create($owner, $name);
        $this->sites->create($project, $owner->getEmail(), $siteName, $runtime, null, 'main');

        return $project;
    }
}
