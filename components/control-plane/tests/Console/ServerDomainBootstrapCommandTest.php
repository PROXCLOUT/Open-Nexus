<?php

declare(strict_types=1);

namespace App\Tests\Console;

use App\Console\ServerDomainBootstrapCommand;
use App\Entity\DnsProvider;
use App\Entity\Job;
use App\Entity\ServerDomain;
use App\Tests\Hosting\HostingTestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

/** The installer hook that connects the default server domain (ADR-0019) from a Cloudflare token. */
final class ServerDomainBootstrapCommandTest extends HostingTestCase
{
    private const TOKEN = 'cf-installer-token-abcdef';

    /** @return array{int, string} exit code and output */
    private function bootstrap(string $hostname, string $token = self::TOKEN): array
    {
        $output = new BufferedOutput();
        $code = static::getContainer()->get(ServerDomainBootstrapCommand::class)->run(new SymfonyStyle(new ArrayInput([]), $output), $hostname, $token);

        return [$code, $output->fetch()];
    }

    public function testItCreatesTheEncryptedProviderTheDefaultDomainAndTheConnectJobAndIsIdempotent(): void
    {
        [$code, $out] = $this->bootstrap('apps.nexus.localhost');
        self::assertSame(0, $code, $out);
        $this->em->clear();

        $provider = $this->em->getRepository(DnsProvider::class)->findOneBy([]);
        self::assertSame('cloudflare', $provider->getType());
        self::assertNotSame(self::TOKEN, $provider->getApiToken(), 'stored encrypted');
        self::assertStringNotContainsString(self::TOKEN, $out);
        $domain = $this->em->getRepository(ServerDomain::class)->findOneBy(['hostname' => 'apps.nexus.localhost']);
        self::assertTrue($domain->isDefault());
        self::assertSame($provider->getId(), $domain->getDnsProviderId());
        self::assertSame('ready', $domain->getStatus(), 'the connect job ran (synchronous queue in tests)');
        $jobs = $this->em->getRepository(Job::class)->findBy(['type' => 'serverdomain.connect']);
        self::assertCount(1, $jobs);
        self::assertStringNotContainsString(self::TOKEN, json_encode($jobs[0]->getPayload()));
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM audit_events WHERE action = 'server_domain.connect_requested'"));

        [$again, $out] = $this->bootstrap('apps.nexus.localhost');
        self::assertSame(0, $again);
        self::assertStringContainsString('schon verbunden', $out);
        self::assertCount(1, $this->em->getRepository(ServerDomain::class)->findAll());
        self::assertCount(1, $this->em->getRepository(DnsProvider::class)->findAll());
    }

    public function testItWorksWithTheDnsModuleOff(): void
    {
        $this->api('PUT', '/system/modules/dns', $this->operator, ['enabled' => false]);
        self::assertSame(200, $this->statusCode());
        [$code, $out] = $this->bootstrap('apps.nexus.localhost');
        self::assertSame(0, $code, $out);
        $this->em->clear();
        self::assertSame('ready', $this->em->getRepository(ServerDomain::class)->findOneBy([])->getStatus());
    }

    public function testRefusedNamesAndRejectedTokensCreateNothing(): void
    {
        [$code, $out] = $this->bootstrap('a.b.nexus.localhost');
        self::assertSame(1, $code);
        self::assertStringContainsString('domain.reserved', $out);
        [$code, $out] = $this->bootstrap('alpha.nexus.localhost'); // the slug of a project
        self::assertSame(1, $code);
        self::assertStringContainsString('serverdomain.slug_in_use', $out);
        [$code] = $this->bootstrap('apps.nexus.localhost', '');
        self::assertSame(1, $code);

        $this->lookup->rejectedTokens[self::TOKEN] = 'dns.provider_auth_failed';
        [$code, $out] = $this->bootstrap('apps.nexus.localhost');
        self::assertSame(1, $code);
        self::assertStringContainsString('dns.provider_auth_failed', $out);
        self::assertStringNotContainsString(self::TOKEN, $out);
        self::assertCount(0, $this->em->getRepository(ServerDomain::class)->findAll());
        self::assertCount(0, $this->em->getRepository(DnsProvider::class)->findAll());
    }

    public function testAnExistingDomainInErrorGetsANewConnectJob(): void
    {
        $this->nexusd->failures['edge.acme.dns01.set'] = new \App\Nexusd\NexusdException('args.invalid', 400);
        [$code, $out] = $this->bootstrap('apps.nexus.localhost');
        self::assertSame(0, $code, $out);
        $this->em->clear();
        self::assertSame('error', $this->em->getRepository(ServerDomain::class)->findOneBy([])->getStatus());

        unset($this->nexusd->failures['edge.acme.dns01.set']);
        [$code, $out] = $this->bootstrap('apps.nexus.localhost');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('läuft erneut', $out);
        $this->em->clear();
        self::assertSame('ready', $this->em->getRepository(ServerDomain::class)->findOneBy([])->getStatus());
        self::assertCount(2, $this->em->getRepository(Job::class)->findBy(['type' => 'serverdomain.connect']));
        self::assertCount(1, $this->em->getRepository(DnsProvider::class)->findAll());
    }
}
