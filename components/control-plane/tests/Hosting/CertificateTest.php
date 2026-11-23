<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Entity\Domain;

final class CertificateTest extends HostingTestCase
{
    private function domain(string $hostname = 'alpha.example', bool $route = true, ?\App\Entity\Environment $environment = null): Domain
    {
        $environment ??= $this->environment;
        $domain = new Domain($this->managed($environment), $hostname, $route ? $this->service($environment) : null);
        $domain->markVerified();
        $this->em->persist($domain);
        $this->em->flush();

        return $domain;
    }

    /** @return array{string, string} certificate and key (self-signed) */
    private function selfSigned(string $cn, int $days = 90, ?string $san = null): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $config = sys_get_temp_dir().'/nx-openssl-'.bin2hex(random_bytes(3)).'.cnf';
        file_put_contents($config, "[req]\ndistinguished_name=dn\nx509_extensions=v3\nprompt=no\n[dn]\nCN={$cn}\n[v3]\nsubjectAltName=DNS:".($san ?? $cn)."\n");
        $csr = openssl_csr_new(['commonName' => $cn], $key, ['config' => $config, 'req_extensions' => 'v3']);
        $cert = openssl_csr_sign($csr, null, $key, $days, ['config' => $config, 'x509_extensions' => 'v3']);
        openssl_x509_export($cert, $pem);
        openssl_pkey_export($key, $keyPem, null, ['config' => $config]);
        unlink($config);

        return [$pem, $keyPem];
    }

    public function testCertificateIsIssuedThroughTheEdgeAndRenewed(): void
    {
        $this->domain();
        $job = $this->api('POST', '/certificates', $this->owner, ['hostname' => 'alpha.example', 'environmentId' => $this->environment->getId()]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $cert = $this->api('GET', '/certificates/'.$job['resource']['id'], $this->owner);
        self::assertSame(['issued', 'letsencrypt', false], [$cert['status'], $cert['issuer'], $cert['wildcard']]);
        self::assertNotNull($cert['notAfter']);
        self::assertArrayHasKey('alpha.example', $this->nexusd->hosting->certs);
        self::assertSame('letsencrypt', $this->nexusd->callsOf('edge.route.set')[0]['tls']['issuer']);

        $renew = $this->api('POST', "/certificates/{$cert['id']}/renew", $this->owner);
        self::assertSame(202, $this->statusCode());
        self::assertSame('succeeded', $renew['status']);
        self::assertStringStartsWith('2027-05-01', $this->api('GET', "/certificates/{$cert['id']}", $this->owner)['notAfter']);
        $this->api('POST', '/certificates', $this->owner, ['hostname' => 'alpha.example', 'environmentId' => $this->environment->getId()]);
        $this->assertProblem(409, 'certificate.exists');
    }

    public function testStatusAndErrorsComeFromTheEdge(): void
    {
        $this->domain();
        $job = $this->api('POST', '/certificates', $this->owner, ['hostname' => 'alpha.example', 'environmentId' => $this->environment->getId()]);
        $this->nexusd->hosting->certStatus['alpha.example'] = ['status' => 'failed', 'lastError' => ['code' => 'acme.rate_limited', 'detail' => 'too many']];
        $cert = $this->api('GET', '/certificates/'.$job['resource']['id'], $this->owner);
        self::assertSame('failed', $cert['status']);
        self::assertSame('certificate.rate_limited', $cert['lastError']['state']);
        $this->api('POST', "/certificates/{$cert['id']}/renew", $this->owner);
        $this->assertProblem(429, 'certificate.rate_limited');
    }

    public function testNeedsAVerifiedDomainAndRespectsTheChallengeRules(): void
    {
        $this->api('POST', '/certificates', $this->owner, ['hostname' => 'unknown.example', 'environmentId' => $this->environment->getId()]);
        $this->assertProblem(409, 'certificate.domain_unverified');
        $this->domain();
        $this->api('POST', '/certificates', $this->owner, ['hostname' => 'alpha.example', 'wildcard' => true, 'challenge' => 'http-01', 'environmentId' => $this->environment->getId()]);
        $this->assertProblem(422, 'certificate.wildcard_requires_dns01');
        $this->api('POST', '/certificates', $this->owner, ['hostname' => 'alpha.example', 'wildcard' => true, 'environmentId' => $this->environment->getId()]);
        $this->assertProblem(422, 'certificate.wildcard_requires_dns01', 'no zone yet');
        $this->zone();
        $job = $this->api('POST', '/certificates', $this->owner, ['hostname' => 'alpha.example', 'wildcard' => true, 'environmentId' => $this->environment->getId()]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        $cert = $this->api('GET', '/certificates/'.$job['resource']['id'], $this->owner);
        self::assertSame(['*.alpha.example', 'dns-01'], [$cert['hostname'], $cert['challenge']]);
    }

    public function testCustomCertificateIsValidatedAndTheKeyNeverComesBack(): void
    {
        $this->domain();
        [$pem, $key] = $this->selfSigned('alpha.example');
        $cert = $this->api('POST', '/certificates/custom', $this->owner, ['hostname' => 'alpha.example', 'environmentId' => $this->environment->getId(), 'certificatePem' => $pem, 'privateKeyPem' => $key]);
        self::assertSame(201, $this->statusCode(), json_encode($cert));
        self::assertSame(['issued', 'custom'], [$cert['status'], $cert['issuer']]);
        self::assertStringNotContainsString('PRIVATE KEY', $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('PRIVATE KEY', json_encode($this->api('GET', "/certificates/{$cert['id']}", $this->owner)));
        self::assertSame(trim($key), $this->nexusd->callsOf('edge.cert.custom.set')[0]['keyPem'], 'the key goes to the edge only');

        $audit = $this->em->getConnection()->fetchAllAssociative('SELECT * FROM audit_events');
        self::assertStringNotContainsString('PRIVATE KEY', json_encode($audit));
        self::assertStringContainsString('certificate.upload', json_encode($audit));

        $this->api('POST', "/certificates/{$cert['id']}/renew", $this->owner);
        $this->assertProblem(409, 'certificate.not_renewable');
    }

    public function testCustomCertificateRejections(): void
    {
        $this->domain();
        [$pem, $key] = $this->selfSigned('alpha.example');
        [, $otherKey] = $this->selfSigned('alpha.example');
        $base = ['hostname' => 'alpha.example', 'environmentId' => $this->environment->getId()];
        $reason = fn (array $body) => $this->api('POST', '/certificates/custom', $this->owner, $body + $base)['params']['reason'] ?? null;

        self::assertSame('key_mismatch', $reason(['certificatePem' => $pem, 'privateKeyPem' => $otherKey]));
        [$wrong, $wrongKey] = $this->selfSigned('someone-else.example');
        self::assertSame('hostname_mismatch', $reason(['certificatePem' => $wrong, 'privateKeyPem' => $wrongKey]));
        self::assertSame('format', $reason(['certificatePem' => 'nonsense', 'privateKeyPem' => $key]));
        self::assertSame(422, $this->statusCode());
        self::assertSame(0, $this->nexusd->count('edge.cert.custom.set'));
    }

    public function testDeletePlansAndRemovesTheCertificate(): void
    {
        $this->domain();
        $job = $this->api('POST', '/certificates', $this->owner, ['hostname' => 'alpha.example', 'environmentId' => $this->environment->getId()]);
        $id = $job['resource']['id'];
        $plan = $this->api('DELETE', "/certificates/$id", $this->owner);
        self::assertSame(200, $this->statusCode());
        self::assertContains('plan.certificate_reissue', array_column($plan['steps'], 'key'));
        $this->api('DELETE', "/certificates/$id", $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertArrayNotHasKey('alpha.example', $this->nexusd->hosting->certs);
        $this->api('GET', "/certificates/$id", $this->owner);
        self::assertSame(404, $this->statusCode());
    }

    public function testCustomersNeverSeeForeignCertificates(): void
    {
        $this->domain();
        $job = $this->api('POST', '/certificates', $this->owner, ['hostname' => 'alpha.example', 'environmentId' => $this->environment->getId()]);
        $id = $job['resource']['id'];
        self::assertSame([], $this->api('GET', '/certificates', $this->other)['items']);
        self::assertCount(1, $this->api('GET', '/certificates', $this->owner)['items']);
        foreach ([['GET', "/certificates/$id"], ['POST', "/certificates/$id/renew"], ['DELETE', "/certificates/$id"], ['PATCH', "/certificates/$id"]] as [$method, $path]) {
            $this->api($method, $path, $this->other, $method === 'PATCH' ? ['autoRenew' => false] : []);
            self::assertSame(404, $this->statusCode(), "$method $path");
        }
        $this->api('POST', '/certificates', $this->other, ['hostname' => 'alpha.example', 'environmentId' => $this->environment->getId()]);
        self::assertSame(404, $this->statusCode(), 'foreign environment');
        [$pem, $key] = $this->selfSigned('alpha.example');
        $this->api('POST', '/certificates/custom', $this->other, ['hostname' => 'alpha.example', 'environmentId' => $this->environment->getId(), 'certificatePem' => $pem, 'privateKeyPem' => $key]);
        self::assertSame(404, $this->statusCode());
    }
}
