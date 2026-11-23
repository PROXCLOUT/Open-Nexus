<?php

declare(strict_types=1);

namespace App\Console;

use App\Entity\Customer;
use App\Entity\Domain;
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
use App\Service\ServiceCreator;
use App\Subscription\Subscriptions;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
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
        private ServiceCreator $services,
        #[Autowire('%kernel.environment%')]
        private string $environment,
        /** Optional second (fake) node for trying out placement and moves */
        #[Autowire('%env(NEXUSD_URL_2)%')]
        private string $secondNodeUrl,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        if ($this->environment === 'prod') {
            $io->error('Demo data with known passwords must not be created in production.');

            return 1;
        }

        $this->nodes->local();
        if ($this->secondNodeUrl !== '' && $this->em->getRepository(Node::class)->findOneBy(['name' => 'worker-2']) === null) {
            $this->em->persist(new Node('worker-2', ['web', 'db', 'backup'], $this->secondNodeUrl));
            $this->em->flush();
        }

        $this->user('admin@example.test', 'Admin', 'admin', operator: true);
        $kunde = $this->user('kunde@example.test', 'Karin Kunde', 'kunde');
        $agentur = $this->user('agentur@example.test', 'Alex Agentur', 'agentur');
        $dev = $this->user('dev@example.test', 'Dana Dev', 'dev');

        $starter = $this->plan('Starter', ['cpu' => 1.0, 'memoryMB' => 1024, 'diskGB' => 10, 'maxServices' => 3, 'maxDomains' => 3, 'maxDatabases' => 1, 'backupRetentionDays' => 14], false);
        $this->plan('Business', ['cpu' => 2.0, 'memoryMB' => 4096, 'diskGB' => 50, 'maxServices' => 10, 'maxDomains' => 10, 'maxDatabases' => 5, 'backupRetentionDays' => 30], true);
        $developer = $this->plan('Developer', ['cpu' => 4.0, 'memoryMB' => 8192, 'diskGB' => 100, 'maxServices' => 20, 'maxDomains' => 20, 'maxDatabases' => 10, 'backupRetentionDays' => 30], true);

        if (($baeckerei = $this->customer('Bäckerei Müller', 'company', 'kunde@example.test', $kunde)) !== null) {
            $this->subscriptions->create($baeckerei, $starter, 'Bäckerei Müller', null, null, null, 'system');
            $subscription = $this->em->getRepository(Subscription::class)->findOneBy(['customer' => $baeckerei]);
            $this->services->create($subscription, 'webseite', ['kind' => 'website', 'spec' => ['runtime' => 'php', 'source' => null, 'documentRoot' => '.'], 'secrets' => []], 'system');
            $website = $this->em->getRepository(Service::class)->findOneBy(['subscription' => $subscription, 'name' => 'webseite']);
            $this->em->persist(new Domain($subscription, 'www.baeckerei-mueller.example', $website));
            $this->em->flush();
        }
        if (($agency = $this->customer('Agentur Nord', 'company', 'agentur@example.test', $agentur)) !== null) {
            $this->subscriptions->create($agency, $developer, 'Agentur Shop', null, null, null, 'system');
            $subscription = $this->em->getRepository(Subscription::class)->findOneBy(['customer' => $agency]);
            $this->em->persist(new Membership($dev, Role::Developer, null, $subscription));
            $this->em->flush();
            $this->services->create($subscription, 'shop', ['kind' => 'app', 'spec' => [
                'source' => ['type' => 'git', 'url' => 'https://github.com/example/shop.git', 'branch' => 'main'],
                'build' => 'auto', 'dockerfilePath' => 'Dockerfile', 'composeFile' => 'compose.yaml', 'port' => 3000, 'healthCheckPath' => '/',
            ], 'secrets' => []], 'system');
            $this->services->create($subscription, 'shop-db', ['kind' => 'database', 'spec' => ['engine' => 'postgres', 'version' => '16', 'databaseName' => 'shop_db', 'sizeMB' => null, 'passwordRotatedAt' => null], 'secrets' => []], 'system');
        }

        $io->success('Demo data ready. Subscriptions start as "provisioning" until a worker runs: bin/console messenger:consume async delivery -vv');
        $io->table(['E-Mail', 'Password', 'Role'], [
            ['admin@example.test', 'admin', 'operator'],
            ['kunde@example.test', 'kunde', 'owner of Bäckerei Müller (Starter)'],
            ['agentur@example.test', 'agentur', 'owner of Agentur Nord (Developer)'],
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
}
