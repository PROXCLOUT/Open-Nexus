<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Hosting\Runtime\CommandLine;

final class RuntimeTest extends HostingTestCase
{
    private function create(array $spec, string $kind = 'website', string $name = 'web'): array
    {
        return $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => $name, 'kind' => $kind, $kind => $spec]);
    }

    public function testCatalogListsVersionsWithEndOfLife(): void
    {
        $catalog = $this->api('GET', '/runtimes', $this->owner);
        self::assertSame(200, $this->statusCode());
        $byId = array_column($catalog['runtimes'], null, 'id');
        self::assertSame(['static', 'php', 'php-legacy', 'node'], array_keys($byId));
        $php84 = array_values(array_filter($byId['php']['versions'], static fn (array $v) => $v['version'] === '8.4'))[0];
        self::assertSame([true, 'supported', true], [$php84['default'], $php84['eolStatus'], $php84['selectable']]);
        $node18 = array_values(array_filter($byId['node']['versions'], static fn (array $v) => $v['version'] === '18'))[0];
        self::assertSame(['eol', false], [$node18['eolStatus'], $node18['selectable']]);
        self::assertContains('intl', $byId['php']['extensionsAllowlist']);
        self::assertSame(['npm', 'pnpm', 'yarn'], $byId['node']['packageManagers']);
        $this->api('GET', '/runtimes'); // anonymous, without the session cookie of the login above
        self::assertSame(401, $this->statusCode());
    }

    public function testPhpServiceInstallsTheRuntimeBeforeTheDeployment(): void
    {
        $job = $this->create(['runtime' => 'php', 'php' => ['version' => '8.3', 'memoryLimit' => '512M', 'extensions' => ['intl', 'gd'], 'opcache' => ['validateTimestamps' => false]]]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $service = $this->api('GET', '/services/'.$job['resource']['id'], $this->owner);
        self::assertSame(['php', '8.3', 'supported'], [$service['runtime']['kind'], $service['runtime']['version'], $service['runtime']['eolStatus']]);
        self::assertSame(['512M', false, 'frankenphp'], [$service['website']['php']['memoryLimit'], $service['website']['php']['opcache']['validateTimestamps'], $service['website']['php']['engine']]);

        self::assertSame(['runtime.install', 'workload.deploy'], array_values(array_intersect($this->nexusd->log, ['runtime.install', 'workload.deploy'])));
        $install = $this->nexusd->callsOf('runtime.install')[0];
        self::assertSame(['php', '8.3'], [$install['kind'], $install['version']]);
        self::assertSame(['intl', 'gd'], $install['settings']['extensions']);
        $deploy = $this->nexusd->callsOf('workload.deploy')[0];
        self::assertSame('php', $deploy['runtime']);
        self::assertSame(['8.3', 'frankenphp', ['intl', 'gd']], [$deploy['php']['version'], $deploy['php']['engine'], $deploy['php']['extensions']]);
        self::assertSame('512M', $deploy['php']['settings']['memoryLimit']);
        self::assertArrayNotHasKey('node', $deploy);
    }

    public function testNodeAppGetsArgumentLists(): void
    {
        $job = $this->create(['source' => ['type' => 'git', 'url' => 'https://git.example/app.git'], 'port' => 3000, 'runtime' => 'node', 'node' => ['version' => '22', 'packageManager' => 'pnpm', 'buildCommand' => 'pnpm run build', 'startCommand' => 'node server.js']], 'app', 'api');
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $deploy = $this->nexusd->callsOf('workload.deploy')[0];
        self::assertSame('node', $deploy['runtime']);
        self::assertSame(['pnpm', 'install', '--frozen-lockfile'], $deploy['node']['installCommand']);
        self::assertSame(['pnpm', 'run', 'build'], $deploy['node']['buildCommand']);
        self::assertSame(['node', 'server.js'], $deploy['node']['startCommand']);
        self::assertSame([true, 'production', '.'], [$deploy['node']['requireLockfile'], $deploy['node']['nodeEnv'], $deploy['node']['workingDirectory']]);
        self::assertSame(['git' => 'https://git.example/app.git', 'ref' => 'main'], $deploy['source']);
        self::assertSame('node', $this->nexusd->callsOf('runtime.install')[0]['kind']);
    }

    public function testInvalidRuntimeSpecsAreRefused(): void
    {
        $this->create(['runtime' => 'php', 'php' => ['version' => '8.1']]);
        self::assertSame(['422'], [(string) $this->statusCode()] );
        $r = json_decode($this->client->getResponse()->getContent(), true);
        // 8.1 reached end of life on 2025-12-31
        self::assertSame('runtime.version_eol', $r['code']);
        $this->create(['runtime' => 'php', 'php' => ['extensions' => ['shell_exec']]], name: 'w2');
        $this->assertProblem(422, 'runtime.extension_forbidden');
        $this->create(['runtime' => 'php', 'php' => ['engine' => 'apache-fpm']], name: 'w3');
        self::assertSame(422, $this->statusCode(), 'apache-fpm is for php-legacy only');
        $this->create(['runtime' => 'static', 'php' => []], name: 'w4');
        self::assertSame(422, $this->statusCode(), 'php settings need a php runtime');
        $this->create(['runtime' => 'php', 'php' => ['engine' => 'php-fpm', 'workerMode' => true]], name: 'w5');
        self::assertSame(422, $this->statusCode(), 'worker mode needs frankenphp');
        $app = ['source' => ['type' => 'git', 'url' => 'https://git.example/a.git'], 'port' => 80, 'runtime' => 'node'];
        $this->create($app + ['node' => ['startCommand' => 'node server.js && rm -rf /']], 'app', 'a1');
        $this->assertProblem(422, 'runtime.command_invalid');
        $this->create($app + ['node' => ['startCommand' => 'bash -c "x"']], 'app', 'a2');
        $this->assertProblem(422, 'runtime.command_invalid');
        $this->create($app + ['node' => ['version' => '18', 'startCommand' => 'node a.js']], 'app', 'a3');
        $this->assertProblem(422, 'runtime.version_eol');
        $this->create($app, 'app', 'a4');
        self::assertSame(422, $this->statusCode(), 'node settings are required for runtime node');
        $this->create(['source' => ['type' => 'image', 'image' => 'x/y'], 'port' => 80, 'runtime' => 'node', 'node' => ['startCommand' => 'node a.js']], 'app', 'a5');
        self::assertSame(422, $this->statusCode(), 'node needs a git source');
    }

    public function testCommandGrammar(): void
    {
        self::assertSame(['npm', 'run', 'build'], CommandLine::parse('npm  run build', 'c'));
        foreach (['', 'bash x', 'npm run build; ls', 'node "a b"', 'npm $(x)', 'node a|b', '/usr/bin/node a'] as $bad) {
            try {
                CommandLine::parse($bad, 'c');
                self::fail("accepted: $bad");
            } catch (\App\Api\ProblemException $e) {
                self::assertSame('runtime.command_invalid', $e->errorCode);
            }
        }
    }
}
