<?php

declare(strict_types=1);

namespace App\Tests\Deploy;

use PHPUnit\Framework\TestCase;

/**
 * ADR-0022: what runs in production (systemd units in deploy/) must stay what runs in development (scripts/dev.sh),
 * and the files that ship with the release must be consistent with each other.
 */
final class DeployFilesTest extends TestCase
{
    private string $deploy;
    private string $root;

    protected function setUp(): void
    {
        $this->deploy = dirname(__DIR__, 2).'/deploy';
        $this->root = dirname(__DIR__, 4);
    }

    /** @return list<string> console commands of all unit files of a kind */
    private function unitCommands(): array
    {
        $found = [];
        foreach (glob($this->deploy.'/systemd/*.service') ?: [] as $file) {
            preg_match_all('/^ExecStart=-?\S*php (?:-d \S+ )?bin\/console (\S+)/m', (string) file_get_contents($file), $m);
            array_push($found, ...$m[1]);
        }
        sort($found);

        return $found;
    }

    public function testEveryDevTimerCommandRunsAsAUnitAndNothingElse(): void
    {
        $dev = (string) file_get_contents($this->root.'/scripts/dev.sh');
        preg_match_all('/php bin\/console (nexus:[a-z:]+)/', $dev, $m);
        // the dev stack also seeds and signs a demo feed: not part of production
        $devCommands = array_values(array_unique(array_filter($m[1], static fn (string $c): bool => !str_starts_with($c, 'nexus:dev:'))));
        sort($devCommands);

        $unit = array_values(array_filter($this->unitCommands(), static fn (string $c): bool => str_starts_with($c, 'nexus:')));
        self::assertSame($devCommands, $unit, 'scripts/dev.sh and deploy/systemd run different timer commands');
    }

    public function testTimerIntervalsMatchTheDevLoop(): void
    {
        $interval = fn (string $name): string => (string) preg_replace('/^.*OnUnitInactiveSec=(\S+).*$/s', '$1', (string) file_get_contents($this->deploy.'/systemd/'.$name.'.timer'));
        // dev.sh: tick every 30 s; update/maintenance/vulnerabilities/geoip/billing every 10 ticks; backups every 2; digests every 30
        self::assertSame('30s', $interval('opennexus-tick-fast'));
        self::assertSame('5min', $interval('opennexus-tick-slow'));
        self::assertSame('1min', $interval('opennexus-backup'));
        self::assertSame('15min', $interval('opennexus-digest'));
        $dev = (string) file_get_contents($this->root.'/scripts/dev.sh');
        self::assertStringContainsString('n % 10', $dev);
        self::assertStringContainsString('n % 2', $dev);
        self::assertStringContainsString('n % 30', $dev);
        self::assertStringContainsString('sleep 30', $dev);
    }

    public function testTheWorkerConsumesBothTransports(): void
    {
        $worker = (string) file_get_contents($this->deploy.'/systemd/opennexus-worker.service');
        self::assertMatchesRegularExpression('/messenger:consume async delivery .*--time-limit=\d+/', $worker);
        self::assertStringContainsString('Restart=always', $worker);
    }

    public function testEveryUnitCommandExistsInTheApplication(): void
    {
        $console = dirname(__DIR__, 2).'/bin/console';
        $commands = array_unique(array_map(static fn (string $c): string => $c, $this->unitCommands()));
        $out = shell_exec(sprintf('APP_ENV=test %s %s list --raw 2>/dev/null', escapeshellarg(PHP_BINARY), escapeshellarg($console))) ?: '';
        foreach ($commands as $command) {
            self::assertMatchesRegularExpression('/^'.preg_quote($command, '/').'\s/m', $out, "bin/console has no command {$command}");
        }
    }

    public function testUnitsRunUnprivilegedWithTheRealEnvironment(): void
    {
        foreach (glob($this->deploy.'/systemd/*.service') ?: [] as $file) {
            $unit = (string) file_get_contents($file);
            self::assertMatchesRegularExpression('/^User=nexus-cp$/m', $unit, basename($file).' must not run as root');
            self::assertStringContainsString('NoNewPrivileges=true', $unit, basename($file));
            self::assertStringContainsString('EnvironmentFile=/etc/opennexus-panel/panel.env', $unit, basename($file));
        }
        foreach (glob($this->deploy.'/systemd/*.timer') ?: [] as $file) {
            $name = basename($file, '.timer');
            self::assertFileExists($this->deploy.'/systemd/'.$name.'.service', "{$name}.timer has no service");
        }
    }

    public function testNothingInDeployCarriesASecret(): void
    {
        foreach ((new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->deploy, \FilesystemIterator::SKIP_DOTS))) as $file) {
            $text = (string) file_get_contents((string) $file);
            self::assertDoesNotMatchRegularExpression('/APP_SECRET\s*=\s*["\']?[A-Za-z0-9+\/]{16}/', $text, (string) $file);
            self::assertStringNotContainsString('PRIVATE KEY', $text, (string) $file);
        }
    }

    public function testTheCaddyfileKeepsTheSecurityRules(): void
    {
        $caddy = (string) file_get_contents($this->deploy.'/Caddyfile');
        self::assertStringContainsString('{$PANEL_EDGE_IP}', $caddy, 'only the edge may talk to the panel');
        self::assertStringContainsString('respond "Forbidden" 403', $caddy);
        self::assertStringContainsString('php_fastcgi unix//run/php/opennexus.sock', $caddy);
        self::assertStringContainsString('flush_interval -1', $caddy, 'server-sent events must not be buffered');
        self::assertStringContainsString('/ws/* /stream/*', $caddy, 'the stream relay of the host');
        $pool = (string) file_get_contents($this->deploy.'/php-fpm-pool.conf');
        self::assertStringContainsString('listen = /run/php/opennexus.sock', $pool);
        self::assertStringContainsString('user = nexus-cp', $pool);
        self::assertStringContainsString('shell_exec', $pool, 'PHP starts no processes (AGENTS.md)');
    }

    public function testShellScriptsParse(): void
    {
        $files = array_merge(glob($this->deploy.'/*.sh') ?: [], [$this->deploy.'/nexus-console'], glob($this->root.'/scripts/*-panel*.sh') ?: [], [$this->root.'/scripts/lib/nexusd-call.sh']);
        self::assertGreaterThanOrEqual(7, count($files));
        foreach ($files as $file) {
            exec('bash -n '.escapeshellarg($file).' 2>&1', $out, $code);
            self::assertSame(0, $code, $file.': '.implode("\n", $out));
        }
    }

    public function testPinsMatchTheLockFiles(): void
    {
        $pins = json_decode((string) file_get_contents($this->deploy.'/pins.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($pins['sources'] as $file => $hash) {
            self::assertSame($hash, hash_file('sha256', $this->root.'/'.$file), "{$file} changed: run scripts/build-panel-release.sh refresh-pins");
        }
    }
}
