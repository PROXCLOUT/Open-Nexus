<?php

declare(strict_types=1);

namespace App\Tests\SecurityOps;

use App\Entity\Domain;
use App\Entity\Environment;
use App\Entity\Service;
use App\Entity\User;
use App\System\Settings;
use App\Tests\ApiTestCase;
use App\Tests\Support\FakeSecurityOps;

/** An operator, two customers with a routed domain each; the fake nexusd of the local node answers `waf.config.set` and `ips.*` (FakeSecurityOps). */
abstract class SecurityOpsTestCase extends ApiTestCase
{
    protected User $operator;
    protected User $owner;
    protected User $other;
    protected Environment $environment;
    protected Environment $foreign;
    protected Domain $domain;
    protected Domain $foreignDomain;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operator = $this->user('op@example.test', operator: true);
        $this->owner = $this->user('owner@example.test');
        $this->other = $this->user('other@example.test');
        $this->environment = $this->environment($this->customer('Demo', $this->owner), 'demo');
        $this->foreign = $this->environment($this->customer('Fremd', $this->other), 'fremd');
        $this->domain = $this->domain($this->environment, 'www.demo-site.test');
        $this->foreignDomain = $this->domain($this->foreign, 'www.fremd-site.test');
    }

    protected function secOps(): FakeSecurityOps
    {
        return $this->nexusd->hosting->secOps ??= new FakeSecurityOps();
    }

    protected function domain(Environment $environment, string $hostname): Domain
    {
        $service = new Service($this->managed($environment), 'web-'.substr(md5($hostname), 0, 6), 'website', ['runtime' => 'php', 'source' => null, 'documentRoot' => '.']);
        $this->em->persist($service);
        $domain = new Domain($this->managed($environment), $hostname, $service);
        $domain->markVerified();
        $this->em->persist($domain);
        $this->em->flush();

        return $domain;
    }

    protected function settings(): Settings
    {
        return static::getContainer()->get(Settings::class);
    }

    /** A request that carries a fresh proof of the person (for `unmask`, which is a GET) */
    protected function withReauth(string $path, User $as, array $server = []): array
    {
        $token = $this->login($as);

        return $this->apiWithToken('GET', $path, $token, [], $this->reauthHeader($token) + $server);
    }
}
