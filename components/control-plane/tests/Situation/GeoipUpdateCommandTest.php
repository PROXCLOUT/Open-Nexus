<?php

declare(strict_types=1);

namespace App\Tests\Situation;

use App\Situation\GeoIp;
use App\Tests\ApiTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** `nexus:geoip:update` imports the monthly DB-IP Lite files; tests use the fixture, never the network. */
final class GeoipUpdateCommandTest extends ApiTestCase
{
    public function testImportsOfflineFilesAndKeepsTheOldDataWhenAFileIsBroken(): void
    {
        $dir = dirname(__DIR__).'/fixtures/geoip';
        $command = (new Application($this->client->getKernel()))->find('nexus:geoip:update');
        $tester = new CommandTester($command);
        self::assertSame(0, $tester->execute(['--country-file' => $dir.'/country.csv', '--asn-file' => $dir.'/asn.csv', '--month' => '2026-11']));
        self::assertStringContainsString('geoip=updated version=2026-11 country=4 asn=3', $tester->getDisplay());
        $geo = static::getContainer()->get(GeoIp::class);
        self::assertSame('DE', $geo->lookup('198.51.100.7')['country']);

        $broken = sys_get_temp_dir().'/nexus-geoip-broken-'.bin2hex(random_bytes(3)).'.csv';
        file_put_contents($broken, "nonsense\n");
        self::assertSame(1, $tester->execute(['--country-file' => $broken, '--asn-file' => $dir.'/asn.csv']));
        unlink($broken);
        self::assertSame('DE', $geo->lookup('198.51.100.7')['country'], 'the old data stays until the new data is complete');
        self::assertSame('2026-11', $geo->state()['version']);

        self::assertSame(2, $tester->execute(['--country-file' => $dir.'/country.csv']), 'both files go together');
        self::assertSame(2, $tester->execute(['--month' => '2026-13']));
    }

    public function testSwitchedOffDoesNothing(): void
    {
        static::getContainer()->get(\App\System\Settings\SettingsEngine::class)->patch('security', 0, ['geoip' => ['enabled' => false]]);
        $tester = new CommandTester((new Application($this->client->getKernel()))->find('nexus:geoip:update'));
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('geoip=disabled', $tester->getDisplay());
    }
}
