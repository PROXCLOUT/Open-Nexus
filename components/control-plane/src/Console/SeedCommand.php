<?php

declare(strict_types=1);

namespace App\Console;

use App\Entity\Customer;
use App\Entity\Domain;
use App\Entity\Environment;
use App\Entity\Project;
use App\Entity\Isolation;
use App\Entity\Membership;
use App\Entity\Node;
use App\Entity\Service;
use App\Entity\ServicePlan;
use App\Entity\Subscription;
use App\Entity\User;
use App\Node\Nodes;
use App\Security\Role;
use App\Security\UserFactory;
use App\Support\FakeBackendGuard;
use App\Job\JobQueue;
use App\Project\Projects;
use App\Service\ServiceCreator;
use App\Service\ServiceSpec;
use App\Subscription\Subscriptions;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use App\Capacity\CapacitySettings;
use App\System\Settings\SettingsEngine;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand('nexus:dev:seed', 'Create demo users, plans, customers and subscriptions (dev only, idempotent)')]
final readonly class SeedCommand
{
    public function __construct(
        private EntityManagerInterface $em,
        private UserFactory $users,
        private Nodes $nodes,
        private Subscriptions $subscriptions,
        private Projects $projects,
        private ServiceCreator $services,
        private JobQueue $jobs,
        private CapacitySettings $capacity,
        private \App\SecurityOps\Waf\WafEventSimulator $wafSimulator,
        private \App\SecurityOps\Ips\IpsSimulator $ipsSimulator,
        private SettingsEngine $settingsEngine,
        private FakeBackendGuard $guard,
        private \App\Module\Modules $modules,
        /** Optional second (fake) node for trying out placement and moves */
        #[Autowire('%env(NEXUSD_URL_2)%')]
        private string $secondNodeUrl,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        // demo accounts with trivial passwords and demo cells: only on the fake nexusd (dev stack) or in tests, never next to a real nexusd or in production
        if (!$this->guard->allowsDemoData()) {
            $io->error($this->guard->refusal());

            return 1;
        }

        $this->nodes->local();
        foreach (\App\Module\Modules::ids() as $module) { // the demo shows everything (a real installation starts with the defaults of `Modules::DEFAULTS`)
            $this->modules->set($module, true);
        }
        // a development host has less memory and disk than the demo plans promise: allow the maximum overcommit (an operator setting, see contracts/capacity.md)
        $this->capacity->get()['version'] === 0 && $this->settingsEngine->patch('capacity', 0, ['overcommit' => ['memory' => 4, 'disk' => 4]]);
        if ($this->secondNodeUrl !== '' && $this->em->getRepository(Node::class)->findOneBy(['name' => 'worker-2']) === null) {
            $this->em->persist(new Node('worker-2', ['web', 'db', 'backup'], $this->secondNodeUrl));
            $this->em->flush();
        }

        $this->user('admin@example.test', 'Admin', 'admin', operator: true);
        $kunde = $this->user('kunde@example.test', 'Karin Kunde', 'kunde');
        $agentur = $this->user('agentur@example.test', 'Alex Agentur', 'agentur');
        $dev = $this->user('dev@example.test', 'Dana Dev', 'dev');

        $base = ['maxProjects' => 3, 'maxEnvironmentsPerProject' => 2, 'buildCpu' => 1.0, 'buildMemoryMB' => 1024, 'buildDiskGB' => 5, 'buildTimeoutMinutes' => 10];
        $starter = $this->plan('Starter', ['cpu' => 1.0, 'memoryMB' => 1024, 'diskGB' => 10, 'maxServices' => 3, 'maxDomains' => 3, 'maxDatabases' => 1, 'backupRetentionDays' => 14] + $base, false);
        $this->plan('Business', ['cpu' => 2.0, 'memoryMB' => 4096, 'diskGB' => 50, 'maxServices' => 10, 'maxDomains' => 10, 'maxDatabases' => 5, 'backupRetentionDays' => 30] + $base, true);
        $developer = $this->plan('Developer', ['cpu' => 4.0, 'memoryMB' => 8192, 'diskGB' => 100, 'maxServices' => 20, 'maxDomains' => 20, 'maxDatabases' => 10, 'backupRetentionDays' => 30, 'maxProjects' => 10, 'maxEnvironmentsPerProject' => 4] + $base, true);

        // Bäckerei Müller: subscription -> project "Website" -> production with a website and its own domain
        if (($baeckerei = $this->customer('Bäckerei Müller', 'company', 'kunde@example.test', $kunde)) !== null) {
            $subscription = $this->subscription($baeckerei, $starter, 'Bäckerei Müller');
            $production = $this->project($subscription, 'Website');
            $this->services->create($production, 'webseite', ['kind' => 'website', 'spec' => ['runtime' => 'php', 'source' => null, 'documentRoot' => '.'], 'secrets' => []], 'system');
            $website = $this->em->getRepository(Service::class)->findOneBy(['environment' => $production, 'name' => 'webseite']);
            $this->em->persist(new Domain($production, 'www.baeckerei-mueller.example', $website));
            $this->em->flush();
        }
        // Agentur Nord: project "Shop" -> production (app + PostgreSQL) and staging (clone of production)
        if (($agency = $this->customer('Agentur Nord', 'company', 'agentur@example.test', $agentur)) !== null) {
            $subscription = $this->subscription($agency, $developer, 'Agentur Shop');
            $this->em->persist(new Membership($dev, Role::Developer, null, $subscription));
            $production = $this->project($subscription, 'Shop');
            $this->services->create($production, 'shop', ['kind' => 'app', 'spec' => [
                'source' => ['type' => 'git', 'url' => 'https://example.org/shop.git', 'branch' => 'main'],
                'build' => 'auto', 'dockerfilePath' => 'Dockerfile', 'composeFile' => 'compose.yaml', 'port' => 3000,
                'healthCheck' => ServiceSpec::healthCheck([]), 'exclusiveVolume' => false,
            ], 'secrets' => []], 'system');
            $this->services->create($production, 'shop-db', ['kind' => 'database', 'spec' => ['engine' => 'postgres', 'version' => '16', 'databaseName' => 'shop_db', 'sizeMB' => null, 'passwordRotatedAt' => null], 'secrets' => []], 'system');
            $this->em->persist($staging = new Environment($production->getProject(), 'staging', 'staging', null, $production->getId()));
            $this->em->flush();
            $this->jobs->enqueue('environment.create', 'system', $staging->cellId(), ['environmentId' => $staging->getId(), 'copyData' => true], $staging, ['type' => 'environment', 'id' => $staging->getId()]);
        }

        // demo hits and bans for the WAF and intrusion prevention views (only once)
        $this->em->getRepository(\App\Entity\WafEvent::class)->findOneBy([]) === null && $this->wafSimulator->run(120);
        $this->em->getRepository(\App\Entity\IpsDecision::class)->findOneBy([]) === null && $this->ipsSimulator->run(60);

        $io->success('Demo data ready. Projects start as "provisioning" until a worker runs: bin/console messenger:consume async delivery -vv');
        $io->table(['E-Mail', 'Password', 'Role'], [
            ['admin@example.test', 'admin', 'operator'],
            ['kunde@example.test', 'kunde', 'owner of Bäckerei Müller (Starter): project Website'],
            ['agentur@example.test', 'agentur', 'owner of Agentur Nord (Developer): project Shop with staging'],
            ['dev@example.test', 'dev', 'developer on Agentur Shop'],
        ]);

        return 0;
    }

    private function user(string $email, string $name, string $password, bool $operator = false): User
    {
        return $this->em->getRepository(User::class)->findOneBy(['email' => $email]) ?? $this->users->create($email, $name, $password, 'de', $operator);
    }

    /** @param array<string, int|float> $limits */
    private function plan(string $name, array $limits, bool $selfService): ServicePlan
    {
        $plan = $this->em->getRepository(ServicePlan::class)->findOneBy(['name' => $name]);
        if ($plan === null) {
            $this->em->persist($plan = new ServicePlan($name, $limits, Isolation::Standard, $selfService));
            $this->em->flush();
        }

        return $plan;
    }

    /** @return Customer|null null when it already existed */
    private function customer(string $name, string $kind, string $email, User $owner): ?Customer
    {
        if ($this->em->getRepository(Customer::class)->findOneBy(['name' => $name])) {
            return null;
        }
        $customer = new Customer($name, $kind, $email);
        $this->em->persist($customer);
        $this->em->persist(new Membership($owner, Role::Owner, $customer));
        $this->em->flush();

        return $customer;
    }

    private function subscription(Customer $customer, ServicePlan $plan, string $name): Subscription
    {
        $this->subscriptions->create($customer, $plan, $name, null, null, 'system');

        return $this->em->getRepository(Subscription::class)->findOneBy(['customer' => $customer]);
    }

    /** The project with its production environment (cell and services follow with the jobs) */
    private function project(Subscription $subscription, string $name): Environment
    {
        $this->projects->create($subscription, $name, null, null, null, [], 'system');
        $project = $this->em->getRepository(Project::class)->findOneBy(['subscription' => $subscription]);

        return $this->em->getRepository(Environment::class)->findOneBy(['project' => $project, 'kind' => 'production']);
    }
}
