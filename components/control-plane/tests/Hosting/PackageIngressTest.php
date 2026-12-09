<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Entity\Domain;

final class PackageIngressTest extends HostingTestCase
{
    private function pkgPath(): string
    {
        return '/projects/'.$this->environment->getProject()->getId().'/packages';
    }

    /** @return array<string, mixed> */
    private function installBody(object $service, array $extra = []): array
    {
        return $extra + ['source' => 'npm', 'name' => 'left-pad', 'environmentId' => $this->environment->getId(), 'serviceId' => $service->getId()];
    }

    public function testInstallIsPlannedWithScanThenConfirmedAndRemovedOnlyWhenDisabled(): void
    {
        $service = $this->service($this->environment);
        $plan = $this->api('POST', $this->pkgPath(), $this->owner, $this->installBody($service));
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame('1.2.3', $plan['resolved']['version']);
        self::assertFalse($plan['blocked']);
        self::assertSame(1, $plan['scan']['transitiveCount']);
        self::assertSame('unavailable', $plan['scan']['osv']['status']);
        self::assertSame(0, $this->nexusd->count('package.install'), 'planning installs nothing');
        self::assertContains('plan.package_scripts_blocked', array_column($plan['steps'], 'key'));

        $this->api('POST', $this->pkgPath(), $this->owner, $this->installBody($service, ['confirm' => true]));
        self::assertSame(422, $this->statusCode(), 'version and integrity are mandatory with confirm');
        $this->api('POST', $this->pkgPath(), $this->owner, $this->installBody($service, ['confirm' => true, 'version' => '1.2.3', 'integrity' => 'sha512-wrong']));
        $this->assertProblem(409, 'package.plan_changed');
        $job = $this->api('POST', $this->pkgPath(), $this->owner, $this->installBody($service, ['confirm' => true, 'version' => '1.2.3', 'integrity' => $plan['resolved']['integrity']]));
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status']);
        $install = $this->nexusd->callsOf('package.install')[0];
        self::assertSame([false, 'left-pad'], [$install['allowScripts'], $install['name']]);

        $package = $this->api('GET', $this->pkgPath().'/'.$job['resource']['id'], $this->owner);
        self::assertSame(['active', 'official'], [$package['status'], $package['trust']]);
        $this->api('POST', $this->pkgPath(), $this->owner, $this->installBody($service));
        $this->assertProblem(409, 'package.exists');

        $this->api('DELETE', $this->pkgPath().'/'.$package['id'], $this->owner, ['confirm' => true]);
        $this->assertProblem(409, 'package.not_deactivated');
        $this->api('PATCH', $this->pkgPath().'/'.$package['id'], $this->owner, ['enabled' => false]);
        self::assertSame(202, $this->statusCode());
        self::assertSame('disabled', $this->api('GET', $this->pkgPath().'/'.$package['id'], $this->owner)['status']);
        $plan = $this->api('DELETE', $this->pkgPath().'/'.$package['id'], $this->owner);
        self::assertTrue($plan['destructive']);
        $this->api('DELETE', $this->pkgPath().'/'.$package['id'], $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame(0, count($this->nexusd->hosting->packages[$this->environment->cellId().'/'.$service->getWorkload()]));
        $this->api('GET', $this->pkgPath().'/'.$package['id'], $this->owner);
        self::assertSame(404, $this->statusCode());
    }

    public function testRulesOfScriptsLicencesAndApt(): void
    {
        $service = $this->service($this->environment);
        $this->api('POST', $this->pkgPath(), $this->owner, $this->installBody($service, ['allowScripts' => true]));
        self::assertSame(422, $this->statusCode(), 'allowScripts needs a reason');
        $this->api('POST', $this->pkgPath(), $this->owner, ['source' => 'apt', 'name' => 'imagemagick', 'environmentId' => $this->environment->getId(), 'serviceId' => $service->getId()]);
        self::assertSame(422, $this->statusCode(), 'apt needs a snapshot');
        $apt = $this->api('POST', $this->pkgPath(), $this->owner, ['source' => 'apt', 'name' => 'imagemagick', 'snapshot' => '20261101T000000Z', 'environmentId' => $this->environment->getId(), 'serviceId' => $service->getId()]);
        self::assertSame(200, $this->statusCode(), json_encode($apt));
        self::assertNotNull($apt['resolved']['sha256']);

        $this->nexusd->hosting->resolve = ['resolved' => ['license' => 'SSPL-1.0']];
        $blocked = $this->api('POST', $this->pkgPath(), $this->owner, $this->installBody($service));
        self::assertTrue($blocked['blocked']);
        self::assertSame(['license_forbidden'], $blocked['blockReasons']);
        $this->api('POST', $this->pkgPath(), $this->owner, $this->installBody($service, ['confirm' => true, 'version' => '1.2.3', 'integrity' => $blocked['resolved']['integrity']]));
        $this->assertProblem(422, 'package.license_forbidden');

        $this->api('POST', $this->pkgPath(), $this->owner, $this->installBody($service, ['name' => 'Bad Name!']));
        self::assertSame(422, $this->statusCode());
        $this->api('POST', $this->pkgPath(), $this->owner, $this->installBody($service, ['name' => 'missing-pkg']));
        $this->assertProblem(404, 'package.not_found');
    }

    public function testLookupAndSources(): void
    {
        $this->service($this->environment);
        $found = $this->api('GET', '/store/packages/lookup?source=npm&name=left-pad&version=1.0.0', $this->owner);
        self::assertSame(200, $this->statusCode(), json_encode($found));
        self::assertSame(['left-pad', '1.0.0', 'official'], [$found['name'], $found['version'], $found['trust']]);

        $source = $this->api('POST', '/system/store/sources', $this->operator, ['name' => 'Community npm', 'type' => 'npm-registry', 'url' => 'https://1.1.1.1/npm', 'trust' => 'community', 'credential' => 'secret-cred']);
        self::assertSame(201, $this->statusCode(), json_encode($source));
        self::assertTrue($source['credentialSet']);
        self::assertStringNotContainsString('secret-cred', $this->client->getResponse()->getContent());
        $this->api('GET', '/store/packages/lookup?source=npm&name=left-pad', $this->owner);
        $this->assertProblem(422, 'package.source_not_allowed');
        $this->api('PATCH', '/system/store/sources/'.$source['id'], $this->operator, ['trust' => 'verified']);
        self::assertSame(200, $this->statusCode());
        $this->api('GET', '/store/packages/lookup?source=npm&name=left-pad', $this->owner);
        self::assertSame(200, $this->statusCode());

        $this->api('POST', '/system/store/sources', $this->operator, ['name' => 'Local', 'type' => 'npm-registry', 'url' => 'https://127.0.0.1/', 'trust' => 'official']);
        $this->assertProblem(422, 'storesource.url_forbidden');
        $this->api('POST', '/system/store/sources', $this->operator, ['name' => 'Apt', 'type' => 'apt-snapshot', 'url' => 'https://1.1.1.1/apt', 'trust' => 'official']);
        self::assertSame(422, $this->statusCode(), 'apt needs the key ring fingerprint');
        $this->api('POST', '/system/store/sources/'.$source['id'].'/sync', $this->operator);
        self::assertSame(202, $this->statusCode());
        self::assertNotNull($this->api('GET', '/system/store/sources/'.$source['id'], $this->operator)['mirror']['lastSyncAt']);
        $this->api('GET', '/system/store/sources', $this->owner);
        self::assertSame(403, $this->statusCode());
        $plan = $this->api('DELETE', '/system/store/sources/'.$source['id'], $this->operator);
        self::assertTrue($plan['destructive']);
        $this->api('DELETE', '/system/store/sources/'.$source['id'], $this->operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
    }

    public function testCustomersNeverSeeForeignPackages(): void
    {
        $service = $this->service($this->environment);
        $job = $this->api('POST', $this->pkgPath(), $this->owner, $this->installBody($service, ['confirm' => true, 'version' => '1.2.3', 'integrity' => $this->api('POST', $this->pkgPath(), $this->owner, $this->installBody($service))['resolved']['integrity']]));
        $id = $job['resource']['id'];
        self::assertSame(1, $this->api('GET', $this->pkgPath(), $this->owner)['total']);
        foreach ([['GET', $this->pkgPath()], ['GET', $this->pkgPath().'/'.$id], ['PATCH', $this->pkgPath().'/'.$id], ['DELETE', $this->pkgPath().'/'.$id], ['POST', $this->pkgPath()]] as [$method, $path]) {
            $this->api($method, $path, $this->other, ["enabled" => false]);
            self::assertSame(404, $this->statusCode(), "$method $path");
        }
        // own project, foreign package id
        $this->api('GET', '/projects/'.$this->foreign->getProject()->getId().'/packages/'.$id, $this->other);
        self::assertSame(404, $this->statusCode());
        self::assertSame(0, $this->api('GET', '/projects/'.$this->foreign->getProject()->getId().'/packages', $this->other)['total']);
    }

    public function testIngressTunnelTokenIsWriteOnlyAndSwitchingAsksForConfirmation(): void
    {
        $this->api('GET', '/system/ingress', $this->owner);
        self::assertSame(403, $this->statusCode());
        $initial = $this->api('GET', '/system/ingress', $this->operator);
        self::assertSame(['direct', 'unconfigured'], [$initial['mode'], $initial['status']]);

        $this->api('PUT', '/system/ingress', $this->operator, ['mode' => 'tunnel', 'tunnelToken' => 'tok-abcdefghijklmnopqrstuvwxyz', 'accountId' => 'acc', 'tunnelId' => 'tid']);
        self::assertSame(422, $this->statusCode(), 'API token is required to publish hostnames');
        $ingress = $this->api('PUT', '/system/ingress', $this->operator, ['mode' => 'tunnel', 'tunnelToken' => 'tok-abcdefghijklmnopqrstuvwxyz', 'accountId' => 'acc', 'tunnelId' => 'tid', 'apiToken' => 'api-secret']);
        self::assertSame(200, $this->statusCode(), json_encode($ingress));
        self::assertSame(['tunnel', 'connected', true, true], [$ingress['mode'], $ingress['status'], $ingress['tokenSet'], $ingress['apiTokenSet']]);
        self::assertStringNotContainsString('tok-abcdef', $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('tok-abcdef', json_encode($this->api('GET', '/system/ingress', $this->operator)));
        self::assertStringNotContainsString('tok-abcdef', json_encode($this->em->getConnection()->fetchAllAssociative('SELECT * FROM system_settings')), 'stored encrypted');
        self::assertStringNotContainsString('tok-abcdef', json_encode($this->em->getConnection()->fetchAllAssociative('SELECT * FROM audit_events')));
        $set = $this->nexusd->callsOf('ingress.tunnel.set')[0];
        self::assertSame(['tok-abcdefghijklmnopqrstuvwxyz', 'http://127.0.0.1:18080', true], [$set['tunnelToken'], $set['originUrl'], $set['enabled']]);
        self::assertSame([], $this->nexusd->hosting->ports, 'no public ports in tunnel mode');

        $plan = $this->api('PUT', '/system/ingress', $this->operator, ['mode' => 'direct', 'publicIPv4' => '198.51.100.7']);
        self::assertSame('plan.ingress_switch', $plan['steps'][0]['key']);
        $this->api('PUT', '/system/ingress', $this->operator, ['mode' => 'direct', 'publicIPv4' => '198.51.100.7', 'confirm' => false]);
        $this->assertProblem(409, 'ingress.switch_needs_confirm');
        $direct = $this->api('PUT', '/system/ingress', $this->operator, ['mode' => 'direct', 'publicIPv4' => '198.51.100.7', 'confirm' => true]);
        self::assertSame(['direct', '198.51.100.7'], [$direct['mode'], $direct['publicIPv4']]);
        // tcp 80 and tcp 443 only: no udp 443, HTTP/3 is off at the edge (HP-01, operator decision 2026-12-06)
        self::assertSame([['tcp', 80], ['tcp', 443]], array_map(static fn (array $f) => [$f['proto'], $f['hostPort']], $this->nexusd->hosting->ports));
    }

    public function testIngressTest(): void
    {
        $this->api('POST', '/system/ingress/test', $this->operator);
        $this->assertProblem(409, 'ingress.not_configured');
        $domain = new Domain($this->managed($this->environment), 'alpha.example', $this->service($this->environment));
        $domain->markVerified();
        $this->em->persist($domain);
        $this->em->flush();
        $this->api('PUT', '/system/ingress', $this->operator, ['mode' => 'direct', 'publicIPv4' => '198.51.100.7']);
        $this->lookup->records['alpha.example|A'] = ['198.51.100.7'];
        $result = $this->api('POST', '/system/ingress/test', $this->operator);
        self::assertSame(200, $this->statusCode(), json_encode($result));
        $byId = array_column($result['checks'], 'ok', 'id');
        self::assertTrue($byId['hostname_dns']);
        self::assertFalse($byId['hostname_tls'], 'no certificate yet');
        self::assertFalse($result['ok']);
    }
}
