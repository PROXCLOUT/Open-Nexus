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

        $kunde = $this->signIn('kunde@example.test', 'kunde');
        $subscriptions = $this->get('/subscriptions', $kunde)['items'];
        self::assertSame(['Bäckerei Müller', 'active', 'Starter', 1], [$subscriptions[0]['name'], $subscriptions[0]['status'], $subscriptions[0]['planName'], $subscriptions[0]['projectCount']]);
        $projects = $this->get('/projects', $kunde)['items'];
        self::assertSame(['Website', 'active'], [$projects[0]['name'], $projects[0]['status']]);
        $environments = $this->get("/projects/{$projects[0]['id']}/environments", $kunde)['items'];
        self::assertSame([['production', 'active']], array_map(static fn (array $e) => [$e['kind'], $e['status']], $environments));
        $services = $this->get('/services', $kunde)['items'];
        self::assertSame(['webseite', 'online', $environments[0]['id']], [$services[0]['name'], $services[0]['status'], $services[0]['environmentId']]);
        $domains = $this->get('/domains', $kunde)['items'];
        self::assertCount(2, $domains); // platform address and the customer's own, still unverified
        self::assertContains('pending', array_column(array_column($domains, 'verification'), 'status'));

        $dev = $this->signIn('dev@example.test', 'dev');
        $agency = $this->get('/subscriptions', $dev)['items'][0];
        self::assertSame(['Agentur Shop', 'Developer'], [$agency['name'], $agency['planName']]);
        $shop = $this->get("/subscriptions/{$agency['id']}/projects", $dev)['items'][0];
        $environments = $this->get("/projects/{$shop['id']}/environments?sort=kind", $dev)['items'];
        self::assertSame([['production', 'active'], ['staging', 'active']], array_map(static fn (array $e) => [$e['kind'], $e['status']], $environments));
        $production = $environments[0]['id'];
        $staging = $environments[1]['id'];
        self::assertSame(['shop' => 'online', 'shop-db' => 'online'], array_column($this->get("/services?environmentId={$production}", $dev)['items'], 'status', 'name'));
        $clone = array_column($this->get("/services?environmentId={$staging}", $dev)['items'], 'status', 'name');
        self::assertSame(['shop', 'shop-db'], array_keys($clone));
        self::assertSame('operator', $this->get('/me', $this->signIn('admin@example.test', 'admin'))['memberships'][0]['role']);
    }

    /** @return array<string, string> request headers of a signed-in demo user */
    private function signIn(string $email, string $password): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer '.$this->api('POST', '/auth/login', null, ['email' => $email, 'password' => $password])['token']];
    }

    /** @return array<string, mixed> */
    private function get(string $path, array $headers): array
    {
        return $this->api('GET', $path, null, [], $headers);
    }
}
