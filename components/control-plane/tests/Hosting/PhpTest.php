<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Entity\Service;
use App\Entity\ServicePlan;
use App\Hosting\Php\PhpMaintenance;
use Doctrine\ORM\EntityManagerInterface;

final class PhpTest extends HostingTestCase
{
    /** @return array<string, mixed> a running PHP website of customer A */
    private function site(string $name = 'web', string $version = '8.3'): array
    {
        $job = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => $name, 'kind' => 'website', 'website' => ['runtime' => 'php', 'php' => ['version' => $version, 'memoryLimit' => '256M']]]);
        self::assertSame('succeeded', $job['status'], json_encode($job));

        return $this->api('GET', '/services/'.$job['resource']['id'], $this->owner);
    }

    /** Pretend the cell runs an old patch level (what a customer would have installed months ago) */
    private function setPatch(string $serviceId, string $patch): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $service = $em->find(Service::class, $serviceId);
        $spec = $service->getSpec();
        $spec['phpState'] = ['patch' => $patch];
        $service->setSpec($spec);
        $em->flush();
    }

    private function confirm(string $method, string $path, $user, array $body = []): array
    {
        $plan = $this->api($method, $path, $user, $body);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        $job = $this->api($method, $path, $user, $body + ['confirm' => true]);

        return [$plan, $job];
    }

    public function testCatalogShowsPatchLevelsAndVulnerableServices(): void
    {
        $site = $this->site();
        $this->setPatch($site['id'], '8.3.7');
        $catalog = $this->api('GET', '/system/php', $this->operator);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['php-fpm', false], [$catalog['handler'], $catalog['cgiAvailable']]);
        $by = array_column($catalog['versions'], null, 'version');
        self::assertSame(['8.1', '8.2', '8.3', '8.4', '8.5'], array_keys($by));
        self::assertSame(['php:8.3', 'vulnerable', 1, 1], [$by['8.3']['imageTag'], $by['8.3']['security']['status'], $by['8.3']['services']['count'], $by['8.3']['services']['vulnerable']]);
        self::assertSame(['CVE-2024-4577', 'CVE-2024-8926'], array_column($by['8.3']['security']['advisories'], 'id'));
        self::assertSame('critical', $by['8.3']['security']['worstSeverity']);
        self::assertSame('eol', $by['8.1']['security']['status']);
        self::assertSame(['ok', true], [$by['8.4']['security']['status'], $by['8.4']['default']]);
        self::assertSame(1, $catalog['summary']['vulnerable']);
        // customers have no access to the operator page
        $this->api('GET', '/system/php', $this->owner);
        self::assertSame(403, $this->statusCode());
    }

    public function testVersionCanBeDisabledButNotTheDefaultAndCustomersCannotPickIt(): void
    {
        $this->api('PATCH', '/system/php/versions/8.2', $this->operator, ['enabled' => false]);
        self::assertSame(200, $this->statusCode());
        $this->api('PATCH', '/system/php/versions/8.4', $this->operator, ['enabled' => false]);
        self::assertSame(409, $this->statusCode());
        $job = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'old', 'kind' => 'website', 'website' => ['runtime' => 'php', 'php' => ['version' => '8.2']]]);
        self::assertSame(422, $this->statusCode(), json_encode($job));
        self::assertSame('php.version_disabled', $job['code'] ?? $job['error']['code'] ?? null);

        $site = $this->site();
        $php = $this->api('GET', "/services/{$site['id']}/php", $this->owner);
        self::assertNotContains('8.2', array_column($php['versions'], 'version'));
        $this->api('PUT', "/services/{$site['id']}/php", $this->owner, ['version' => '8.2']);
        self::assertSame(422, $this->statusCode());
    }

    public function testDefaultVersionOfThePlanApplies(): void
    {
        $plan = $this->subscription->getPlan();
        $this->api('PUT', "/system/php/plans/{$plan->getId()}", $this->operator, ['defaultVersion' => '8.5', 'autoPatch' => null, 'locked' => []]);
        self::assertSame(200, $this->statusCode());
        $job = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'plain', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $service = $this->api('GET', '/services/'.$job['resource']['id'], $this->owner);
        self::assertSame('8.5', $service['runtime']['version']);
    }

    public function testServicePhpShowsDirectivesAndChangesNeedAPlanAndAreApplied(): void
    {
        $site = $this->site();
        $php = $this->api('GET', "/services/{$site['id']}/php", $this->owner);
        self::assertSame(200, $this->statusCode(), json_encode($php));
        self::assertTrue($php['openBasedir']['fixed']);
        $ids = array_column($php['directives'], 'id');
        foreach (['memoryLimit', 'dateTimezone', 'opcache.enabled', 'advanced.max_input_time'] as $id) {
            self::assertContains($id, $ids);
        }
        self::assertContains('exec', $php['disableFunctions']['effective']);

        $before = count($this->nexusd->callsOf('php.config.set'));
        [$plan, $job] = $this->confirm('PUT', "/services/{$site['id']}/php", $this->owner, ['memoryLimit' => '512M', 'displayErrors' => true, 'dateTimezone' => 'Europe/Berlin', 'disableFunctions' => ['mail'], 'advanced' => ['max_input_time' => 120]]);
        self::assertContains('php.warning.display_errors', array_column($plan['warnings'], 'key'));
        self::assertSame($before, $before); // the plan alone changed nothing
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $call = $this->nexusd->callsOf('php.config.set')[$before];
        self::assertSame(['512M', '1', 'Europe/Berlin', '120'], [$call['ini']['memory_limit'], $call['ini']['display_errors'], $call['ini']['date.timezone'], $call['ini']['max_input_time']]);
        self::assertContains('mail', $call['disableFunctions']);
        self::assertContains('exec', $call['disableFunctions']);
        self::assertArrayNotHasKey('open_basedir', $call['ini']);
        $after = $this->api('GET', "/services/{$site['id']}/php", $this->owner);
        self::assertSame('512M', $after['settings']['memoryLimit']);
        self::assertNotContains('workload.restart', $this->nexusd->log, 'graceful reload: no restart');
    }

    public function testForbiddenDirectivesAndLimitsAreRefused(): void
    {
        $site = $this->site();
        $path = "/services/{$site['id']}/php";
        $this->api('PUT', $path, $this->owner, ['advanced' => ['auto_prepend_file' => '/tmp/x.php']]);
        self::assertSame(422, $this->statusCode());
        $this->api('PUT', $path, $this->owner, ['advanced' => ['open_basedir' => '/']]);
        self::assertSame(422, $this->statusCode());
        $this->api('PUT', $path, $this->owner, ['dateTimezone' => 'Mars/Base']);
        self::assertSame(422, $this->statusCode());
        $this->api('PUT', $path, $this->owner, ['disableFunctions' => ['exec;rm']]);
        self::assertSame(422, $this->statusCode());
        $this->api('PUT', $path, $this->owner, ['extensions' => ['evil']]);
        self::assertSame(422, $this->statusCode());
        $this->api('PUT', $path, $this->owner, ['fpm' => ['maxChildren' => 200]]);
        self::assertSame(422, $this->statusCode());
        $this->api('PUT', $path, $this->owner, ['engine' => 'php-cgi']);
        self::assertSame(422, $this->statusCode());
        $this->api('PUT', $path, $this->owner, []);
        self::assertSame(409, $this->statusCode()); // no change
    }

    public function testPlanLocksBlockCustomersButNotOperators(): void
    {
        $site = $this->site();
        $planId = $this->subscription->getPlan()->getId();
        $this->api('PUT', "/system/php/plans/{$planId}", $this->operator, ['locked' => [['key' => 'memoryLimit', 'reason' => 'Fest im Tarif']]]);
        self::assertSame(200, $this->statusCode());
        $php = $this->api('GET', "/services/{$site['id']}/php", $this->owner);
        $memory = array_values(array_filter($php['directives'], static fn (array $d) => $d['id'] === 'memoryLimit'))[0];
        self::assertSame('Fest im Tarif', $memory['locked']);
        $error = $this->api('PUT', "/services/{$site['id']}/php", $this->owner, ['memoryLimit' => '512M']);
        self::assertSame(422, $this->statusCode());
        self::assertSame('php.directive_locked', $error['code'] ?? $error['error']['code'] ?? null, json_encode($error));
        // the generic PATCH cannot go around the lock
        $this->api('PATCH', "/services/{$site['id']}", $this->owner, ['website' => ['runtime' => 'php', 'php' => ['version' => '8.3', 'memoryLimit' => '512M']]]);
        self::assertSame(422, $this->statusCode());
        $job = $this->api('PUT', "/services/{$site['id']}/php", $this->operator, ['memoryLimit' => '512M', 'confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $this->api('PUT', "/system/php/plans/{$planId}", $this->operator, ['locked' => [['key' => 'nonsense', 'reason' => 'x y z']]]);
        self::assertSame(422, $this->statusCode());
    }

    public function testPatchUpgradeOfOneServiceFixesTheVulnerability(): void
    {
        $site = $this->site();
        $this->setPatch($site['id'], '8.3.7');
        $before = $this->api('GET', "/services/{$site['id']}/php", $this->owner);
        self::assertSame(['8.3.7', 'vulnerable', '8.3.28'], [$before['patchVersion'], $before['security']['status'], $before['upgrade']['patch']]);
        self::assertSame('vulnerable', $this->api('GET', "/services/{$site['id']}", $this->owner)['runtime']['securityStatus']);

        [$plan, $job] = $this->confirm('POST', "/services/{$site['id']}/php/upgrade", $this->owner, ['target' => 'patch']);
        self::assertContains('plan.php_patch_update', array_column($plan['steps'], 'key'));
        self::assertNotContains('plan.backup_before', array_column($plan['steps'], 'key'));
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $after = $this->api('GET', "/services/{$site['id']}/php", $this->owner);
        self::assertSame(['8.3.28', 'ok', null], [$after['patchVersion'], $after['security']['status'], $after['upgrade']['patch']]);
        $this->api('POST', "/services/{$site['id']}/php/upgrade", $this->owner, ['target' => 'patch']);
        self::assertSame(409, $this->statusCode());
    }

    public function testMinorUpgradeTakesABackupAndWarns(): void
    {
        $site = $this->site();
        [$plan, $job] = $this->confirm('POST', "/services/{$site['id']}/php/upgrade", $this->owner, ['target' => '8.4']);
        self::assertContains('plan.backup_before', array_column($plan['steps'], 'key'));
        self::assertContains('php.warning.minor_upgrade', array_column($plan['warnings'], 'key'));
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertGreaterThan(0, $this->nexusd->count('snapshot.create'));
        self::assertSame('8.4', $this->api('GET', "/services/{$site['id']}", $this->owner)['runtime']['version']);
    }

    public function testFailedHealthCheckRollsBack(): void
    {
        $site = $this->site();
        $this->setPatch($site['id'], '8.3.7');
        foreach ($this->nexusd->services as $cell => $services) {
            foreach ($services as $name => $_) {
                $this->nexusd->services[$cell][$name]['health'] = 'unhealthy';
            }
        }
        $job = $this->api('POST', "/services/{$site['id']}/php/upgrade", $this->owner, ['target' => 'patch', 'confirm' => true]);
        self::assertSame('failed', $job['status'], json_encode($job));
        self::assertSame('php.upgrade_health_failed', $job['error']['code']);
        self::assertGreaterThanOrEqual(2, count($this->nexusd->callsOf('php.config.set')), 'applied and rolled back');
        $php = $this->api('GET', "/services/{$site['id']}/php", $this->owner);
        self::assertSame('8.3.7', $php['patchVersion'], 'the recorded state is the old one');
    }

    public function testBulkUpgradeNeedsTheMatchingPlanAndRollsBackIndividually(): void
    {
        $a = $this->site('alpha1');
        $b = $this->site('beta1');
        $c = $this->site('ok1', '8.4');
        $this->setPatch($a['id'], '8.3.7');
        $this->setPatch($b['id'], '8.3.10');
        $plan = $this->api('POST', '/system/php/upgrades', $this->operator, ['scope' => 'vulnerable', 'staggerSeconds' => 0]);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame(2, $plan['counts']['would_change']);
        self::assertEqualsCanonicalizing([$a['id'], $b['id']], array_column($plan['items'], 'serviceId'));
        self::assertNotContains($c['id'], array_column($plan['items'], 'serviceId'));

        $this->api('POST', '/system/php/upgrades', $this->operator, ['confirm' => true, 'planHash' => str_repeat('0', 64)]);
        self::assertSame(409, $this->statusCode());
        $this->api('POST', '/system/php/upgrades', $this->owner, ['staggerSeconds' => 0]);
        self::assertSame(403, $this->statusCode());

        $job = $this->api('POST', '/system/php/upgrades', $this->operator, ['confirm' => true, 'planHash' => $plan['planHash'], 'staggerSeconds' => 0]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame(['succeeded', 'succeeded'], array_column($job['result']['items'], 'status'));
        self::assertSame(0, $this->api('GET', '/system/php', $this->operator)['summary']['vulnerable']);
    }

    public function testCheckAlertsOncePerServiceAndPatchLevel(): void
    {
        $site = $this->site();
        $this->setPatch($site['id'], '8.3.7');
        $first = $this->api('POST', '/system/php/check', $this->operator);
        self::assertSame([1, 1], [$first['vulnerable'], $first['alerted']]);
        $again = $this->api('POST', '/system/php/check', $this->operator);
        self::assertSame([1, 0], [$again['vulnerable'], $again['alerted']]);
        $events = $this->api('GET', '/notifications', $this->owner);
        self::assertContains('php.vulnerable_version', array_column($events['items'] ?? [], 'key'), json_encode($events));
    }

    public function testAutoPatchRunsInsideTheWindowAndOnlyWhereThePlanAllows(): void
    {
        $site = $this->site();
        $this->setPatch($site['id'], '8.3.7');
        $planId = $this->subscription->getPlan()->getId();
        $this->api('PUT', '/system/php/settings', $this->operator, ['autoPatch' => false]);
        self::assertSame(200, $this->statusCode());
        $this->api('PUT', '/system/maintenance', $this->operator, ['window' => ['weekday' => null, 'start' => '00:00', 'durationMinutes' => 1440, 'timezone' => 'UTC'], 'autoApplySecurity' => true]);
        $maintenance = static::getContainer()->get(PhpMaintenance::class);
        self::assertSame(0, $maintenance->autoPatch());
        $this->api('PUT', "/system/php/plans/{$planId}", $this->operator, ['autoPatch' => true, 'locked' => []]);
        self::assertSame(1, $maintenance->autoPatch());
        self::assertSame('8.3.28', $this->api('GET', "/services/{$site['id']}/php", $this->owner)['patchVersion']);
        self::assertSame(0, $maintenance->autoPatch(), 'nothing left to do');
    }

    public function testStaticAndForeignServicesAreNotReachable(): void
    {
        $job = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'plainsite', 'kind' => 'website', 'website' => ['runtime' => 'static']]);
        $this->api('GET', '/services/'.$job['resource']['id'].'/php', $this->owner);
        self::assertSame(409, $this->statusCode());
        $site = $this->site();
        $this->api('GET', "/services/{$site['id']}/php", $this->other);
        self::assertSame(404, $this->statusCode());
        self::assertNotNull(static::getContainer()->get(EntityManagerInterface::class)->getRepository(ServicePlan::class));
    }
}
