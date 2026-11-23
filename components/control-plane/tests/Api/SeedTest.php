<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Console\SeedCommand;
use App\Entity\Customer;
use App\Entity\ServicePlan;
use App\Tests\ApiTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class SeedTest extends ApiTestCase
{
    public function testSeedBuildsTheDemoWorldAndIsIdempotent(): void
    {
        $seed = new CommandTester(static::getContainer()->get(SeedCommand::class));
        self::assertSame(0, $seed->execute([]));
        self::assertSame(0, $seed->execute([]));

        self::assertSame(['Business', 'Developer', 'Starter'], array_map(static fn (ServicePlan $p) => $p->getName(), $this->em->getRepository(ServicePlan::class)->findBy([], ['name' => 'ASC'])));
        self::assertCount(2, $this->em->getRepository(Customer::class)->findAll());

        $kunde = $this->login('kunde@example.test', 'kunde');
        $subscriptions = $this->get('/subscriptions', $kunde)['items'];
        self::assertSame(['Bäckerei Müller', 'active', 'Starter'], [$subscriptions[0]['name'], $subscriptions[0]['status'], $subscriptions[0]['planName']]);
        $services = $this->get("/subscriptions/{$subscriptions[0]['id']}/services", $kunde)['items'];
        self::assertSame(['webseite', 'online'], [$services[0]['name'], $services[0]['status']]);
        $domains = $this->get('/domains', $kunde)['items'];
        self::assertCount(2, $domains); // platform address and the customer's own, still unverified
        self::assertContains('pending', array_column(array_column($domains, 'verification'), 'status'));

        $dev = $this->login('dev@example.test', 'dev');
        $agency = $this->get('/subscriptions', $dev)['items'][0];
        self::assertSame(['Agentur Shop', 'Developer'], [$agency['name'], $agency['planName']]);
        self::assertSame(['shop' => 'online', 'shop-db' => 'online'], array_column($this->get("/subscriptions/{$agency['id']}/services", $dev)['items'], 'status', 'name'));
        self::assertSame('operator', $this->get('/me', $this->login('admin@example.test', 'admin'))['memberships'][0]['role']);
    }

    /** @return array<string, string> request headers of a signed-in demo user */
    private function login(string $email, string $password): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer '.$this->api('POST', '/auth/login', null, ['email' => $email, 'password' => $password])['token']];
    }

    /** @return array<string, mixed> */
    private function get(string $path, array $headers): array
    {
        return $this->api('GET', $path, null, [], $headers);
    }
}
