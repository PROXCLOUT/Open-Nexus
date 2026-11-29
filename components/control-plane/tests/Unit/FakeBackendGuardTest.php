<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Console\SeedCommand;
use App\Store\StoreCatalog;
use App\Support\FakeBackendGuard;
use App\Tests\ApiTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** Demo data, simulators and invented Store entries exist only in tests and on the fake nexusd, never next to a real one. */
final class FakeBackendGuardTest extends ApiTestCase
{
    public function testDemoDataOnlyInTestAndOnTheFakeDevStack(): void
    {
        self::assertTrue((new FakeBackendGuard('test', 'http://127.0.0.1:7701'))->allowsDemoData());
        self::assertTrue((new FakeBackendGuard('dev', 'http://127.0.0.1:7701'))->allowsDemoData());
        self::assertTrue((new FakeBackendGuard('dev', 'http://127.0.0.1:7701/'))->allowsDemoData());
        // real nexusd: dev against the host, the unix socket, the real port, the explicit flag, production
        self::assertFalse((new FakeBackendGuard('dev', 'http://127.0.0.1:7710'))->allowsDemoData());
        self::assertFalse((new FakeBackendGuard('dev', 'unix:///run/nexusd/nexusd.sock'))->allowsDemoData());
        self::assertFalse((new FakeBackendGuard('dev', 'http://127.0.0.1:7701', '1'))->allowsDemoData());
        self::assertFalse((new FakeBackendGuard('prod', 'http://127.0.0.1:7701'))->allowsDemoData());
        self::assertTrue((new FakeBackendGuard('dev', 'http://10.0.0.5:7710'))->isReal());
    }

    public function testSeedRefusesAgainstARealNexusdAndCreatesNothing(): void
    {
        $container = static::getContainer();
        $real = new FakeBackendGuard('dev', 'http://127.0.0.1:7710');
        $args = [];
        foreach ((new \ReflectionClass(SeedCommand::class))->getConstructor()->getParameters() as $p) {
            $type = $p->getType()->getName();
            $args[] = $type === FakeBackendGuard::class ? $real : ($type === 'string' ? '' : $container->get($type));
        }
        $tester = new CommandTester(new SeedCommand(...$args));

        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('Refused', $tester->getDisplay());
        self::assertSame([], $this->em->getRepository(\App\Entity\User::class)->findAll());
    }

    public function testStoreHidesInventedExtensionsOnARealHost(): void
    {
        $container = static::getContainer();
        $local = (new \ReflectionClass(StoreCatalog::class))->getProperty('local')->getValue($container->get(StoreCatalog::class));
        $user = $this->em->getRepository(\App\Entity\User::class)->findOneBy([]) ?? $this->makeUser();

        $dev = new StoreCatalog($local, new FakeBackendGuard('test', 'http://127.0.0.1:7701'));
        $real = new StoreCatalog($local, new FakeBackendGuard('dev', 'http://127.0.0.1:7710'));

        self::assertNotNull($dev->find('acme.slack-notify'));
        self::assertNull($real->find('acme.slack-notify'));
        $ids = array_column($real->all($user), 'id');
        self::assertNotContains('community.log-export', $ids);
        self::assertContains('wordpress', $ids);
        self::assertNotContains('demo', array_keys(\App\Store\Store::view(\App\Store\Store::find('acme.slack-notify'))));
    }

    private function makeUser(): \App\Entity\User
    {
        return static::getContainer()->get(\App\Security\UserFactory::class)->create('guard@example.test', 'Guard', 'a-long-test-password-1', 'de', false);
    }
}
