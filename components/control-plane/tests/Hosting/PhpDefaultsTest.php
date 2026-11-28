<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

/**
 * System-wide PHP defaults (Einstellungen › PHP): precedence service override > system default > PHP built-in, "Standard verwenden" per
 * directive, the effective php.ini, authorization and the plan + job that applies changed defaults to every service that follows them.
 */
final class PhpDefaultsTest extends HostingTestCase
{
    /** @param array<string, mixed> $php */
    private function site(string $name, array $php = []): string
    {
        $job = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => $name, 'kind' => 'website', 'website' => ['runtime' => 'php', 'php' => ['version' => '8.3'] + $php]]);
        self::assertSame('succeeded', $job['status'], json_encode($job));

        return $job['resource']['id'];
    }

    /** @return array<string, mixed> one directive of `GET /services/{id}/php` */
    private function directive(string $serviceId, string $id): array
    {
        $php = $this->api('GET', "/services/{$serviceId}/php", $this->owner);
        self::assertSame(200, $this->statusCode(), json_encode($php));

        return array_values(array_filter($php['directives'], static fn (array $d) => $d['id'] === $id))[0];
    }

    public function testPrecedenceIsServiceThenSystemDefaultThenBuiltin(): void
    {
        $own = $this->site('own', ['memoryLimit' => '128M']);
        $follows = $this->site('follows');
        $this->api('PUT', '/system/php/settings', $this->operator, ['directiveDefaults' => ['memoryLimit' => '512M', 'advanced.log_errors' => false, 'maxExecutionTime' => 90]]);
        self::assertSame(200, $this->statusCode());

        $memory = $this->directive($follows, 'memoryLimit');
        self::assertSame(['512M', '512M', '256M', true], [$memory['value'], $memory['default'], $memory['builtin'], $memory['inherited']], 'system default wins over the built-in value');
        $ownMemory = $this->directive($own, 'memoryLimit');
        self::assertSame(['128M', '512M', false], [$ownMemory['value'], $ownMemory['default'], $ownMemory['inherited']], 'the own value of the service wins over the system default');
        $untouched = $this->directive($follows, 'maxInputVars');
        self::assertSame([1000, 1000], [$untouched['value'], $untouched['default']], 'no default set: PHP built-in');
        self::assertSame(90, $this->directive($follows, 'maxExecutionTime')['value']);
        self::assertFalse($this->directive($follows, 'advanced.log_errors')['value']);

        $php = $this->api('GET', "/services/{$follows}/php", $this->owner);
        self::assertStringContainsString("memory_limit = 512M\n", $php['iniSnippet']);
        self::assertStringContainsString('log_errors = 0', $php['iniSnippet']);
        self::assertStringContainsString('disable_functions = ', $php['iniSnippet']);
        self::assertTrue($php['pendingDefaults'], 'the cell still runs the old values');

        $catalog = $this->api('GET', '/system/php', $this->operator);
        self::assertSame(['512M', 90, '0'], [$catalog['settings']['directiveDefaults']['memoryLimit'], $catalog['settings']['directiveDefaults']['maxExecutionTime'], $catalog['settings']['directiveDefaults']['advanced.log_errors']]);
    }

    public function testDefaultsAreValidatedAndOnlyForOperators(): void
    {
        foreach ([
            ['directiveDefaults' => ['open_basedir' => '/']],
            ['directiveDefaults' => ['advanced.auto_prepend_file' => '/tmp/x.php']],
            ['directiveDefaults' => ['memoryLimit' => '99999999M']],
            ['directiveDefaults' => ['maxExecutionTime' => 100000]],
            ['directiveDefaults' => ['dateTimezone' => 'Mars/Base']],
            ['directiveDefaults' => ['errorReporting' => 'everything']],
            ['defaultExtensions' => ['evil']],
        ] as $body) {
            $this->api('PUT', '/system/php/settings', $this->operator, $body);
            self::assertSame(422, $this->statusCode(), json_encode($body));
        }
        $this->api('PUT', '/system/php/settings', $this->owner, ['directiveDefaults' => ['memoryLimit' => '512M']]);
        self::assertSame(403, $this->statusCode());
        $this->api('POST', '/system/php/defaults/apply', $this->owner, []);
        self::assertSame(403, $this->statusCode());

        // a value equal to the built-in one is not stored, an empty object resets everything
        $saved = $this->api('PUT', '/system/php/settings', $this->operator, ['directiveDefaults' => ['memoryLimit' => '256M', 'maxInputVars' => 5000], 'defaultExtensions' => ['intl', 'imagick']]);
        self::assertSame(['maxInputVars' => 5000], (array) $saved['directiveDefaults']);
        self::assertSame(['imagick', 'intl'], $saved['defaultExtensions']);
        $reset = $this->api('PUT', '/system/php/settings', $this->operator, ['directiveDefaults' => new \stdClass(), 'defaultExtensions' => []]);
        self::assertSame([], (array) $reset['directiveDefaults']);
    }

    public function testServiceCanSwitchToTheDefaultAndSettingAValueOverridesIt(): void
    {
        $this->api('PUT', '/system/php/settings', $this->operator, ['directiveDefaults' => ['memoryLimit' => '512M']]);
        $site = $this->site('switch', ['memoryLimit' => '128M']);
        self::assertFalse($this->directive($site, 'memoryLimit')['inherited']);

        // "Standard verwenden" on: plan first, then the job pushes the resolved value
        $path = "/services/{$site}/php";
        $inherit = $this->api('GET', $path, $this->owner)['settings']['inherit'];
        self::assertNotContains('memoryLimit', $inherit);
        $plan = $this->api('PUT', $path, $this->owner, ['inherit' => [...$inherit, 'memoryLimit']]);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertContains('memoryLimit', $plan['changed']);
        $before = count($this->nexusd->callsOf('php.config.set'));
        $job = $this->api('PUT', $path, $this->owner, ['inherit' => [...$inherit, 'memoryLimit'], 'confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame('512M', $this->nexusd->callsOf('php.config.set')[$before]['ini']['memory_limit']);
        self::assertTrue($this->directive($site, 'memoryLimit')['inherited']);
        self::assertFalse($this->api('GET', $path, $this->owner)['pendingDefaults']);

        // an own value takes that directive out of the default again; the others keep following it
        $before = count($this->nexusd->callsOf('php.config.set'));
        $job = $this->api('PUT', $path, $this->owner, ['displayErrors' => true, 'confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $call = $this->nexusd->callsOf('php.config.set')[$before];
        self::assertSame(['1', '512M'], [$call['ini']['display_errors'], $call['ini']['memory_limit']]);
        self::assertSame([false, true], [$this->directive($site, 'displayErrors')['inherited'], $this->directive($site, 'memoryLimit')['inherited']]);

        $this->api('PUT', $path, $this->owner, ['inherit' => ['open_basedir']]);
        self::assertSame(422, $this->statusCode());
    }

    public function testApplyingTheDefaultsIsAPlanThenAJobPerAffectedService(): void
    {
        $a = $this->site('alpha1');
        $b = $this->site('beta1');
        $c = $this->site('gamma1', ['memoryLimit' => '128M']);
        $this->api('PUT', '/system/php/settings', $this->operator, ['directiveDefaults' => ['memoryLimit' => '512M'], 'defaultExtensions' => ['imagick']]);

        $plan = $this->api('POST', '/system/php/defaults/apply', $this->operator, ['staggerSeconds' => 0]);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertEqualsCanonicalizing([$a, $b, $c], array_column($plan['items'], 'serviceId'));
        self::assertSame(3, $plan['counts']['would_change'], 'every site follows the extension list at least');

        $this->api('POST', '/system/php/defaults/apply', $this->operator, ['confirm' => true, 'planHash' => str_repeat('0', 64)]);
        self::assertSame(409, $this->statusCode());

        $before = count($this->nexusd->callsOf('php.config.set'));
        $job = $this->api('POST', '/system/php/defaults/apply', $this->operator, ['confirm' => true, 'planHash' => $plan['planHash'], 'staggerSeconds' => 0]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame(['succeeded', 'succeeded', 'succeeded'], array_column($job['result']['items'], 'status'));
        $calls = array_slice($this->nexusd->callsOf('php.config.set'), $before);
        self::assertCount(3, $calls);
        $memory = array_map(static fn (array $call) => $call['ini']['memory_limit'], $calls);
        sort($memory);
        self::assertSame(['128M', '512M', '512M'], $memory, 'the own value of one service survives');
        foreach ($calls as $call) {
            self::assertSame(['imagick'], $call['extensions']);
        }

        // nothing left: the plan shows every service as up to date and cannot be confirmed
        $again = $this->api('POST', '/system/php/defaults/apply', $this->operator, ['staggerSeconds' => 0]);
        self::assertSame(0, $again['counts']['would_change']);
        self::assertSame(['php.defaults_up_to_date'], array_values(array_unique(array_column($again['items'], 'reason'))));
        $this->api('POST', '/system/php/defaults/apply', $this->operator, ['confirm' => true, 'planHash' => $again['planHash']]);
        self::assertSame(409, $this->statusCode());
    }
}
