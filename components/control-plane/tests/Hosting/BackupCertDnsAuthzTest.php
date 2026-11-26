<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Entity\Domain;
use App\Security\Role;

/** Backup policies (list, delete), certificate change, DNS provider change, server domains of a node, billing: foreign customer 404, missing capability 403, happy path. */
final class BackupCertDnsAuthzTest extends HostingTestCase
{
    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} */
    private function policy(): array
    {
        $t = $this->api('POST', '/system/backup-targets', $this->operator, ['name' => 'S3', 'type' => 's3', 'config' => ['provider' => 'minio', 'endpoint' => 'https://s3.example.net', 'bucket' => 'nexus', 'pathStyle' => true], 'credentials' => ['write' => ['accessKeyId' => 'AK', 'secretAccessKey' => 'SK']], 'customerSelectable' => true]);
        $p = $this->api('POST', '/backup-policies', $this->owner, [
            'name' => 'Nachts', 'scope' => ['type' => 'environment', 'id' => $this->environment->getId()], 'schedule' => ['frequency' => 'daily', 'at' => '03:30', 'timezone' => 'Europe/Berlin'],
            'retention' => ['hourly' => 0, 'daily' => 7, 'weekly' => 1, 'monthly' => 0], 'targetIds' => [$t['id']],
        ]);
        self::assertSame(201, $this->statusCode(), json_encode($p));

        return [$t, $p];
    }

    public function testBackupPolicyListAndDelete(): void
    {
        [, $p] = $this->policy();
        $editor = $this->user('editor@example.test');
        $this->member($editor, $this->subscription, Role::Editor);

        self::assertSame(1, $this->api('GET', '/backup-policies', $this->owner)['total']);
        self::assertSame(0, $this->api('GET', '/backup-policies', $this->other)['total'], 'a foreign customer sees no policy');
        self::assertSame(1, $this->api('GET', '/backup-policies', $editor)['total'], 'an editor may read');

        $this->api('DELETE', '/backup-policies/'.$p['id'], $this->other, ['confirm' => true]);
        self::assertSame(404, $this->statusCode());
        $this->api('DELETE', '/backup-policies/'.$p['id'], $editor, ['confirm' => true]);
        self::assertSame(403, $this->statusCode());
        self::assertSame(1, $this->api('GET', '/backup-policies', $this->owner)['total'], 'the policy survived');

        $plan = $this->api('DELETE', '/backup-policies/'.$p['id'], $this->owner);
        self::assertSame(200, $this->statusCode(), 'without confirm only the plan');
        self::assertNotEmpty($plan['steps']);
        self::assertSame(1, $this->api('GET', '/backup-policies', $this->owner)['total']);
        $this->api('DELETE', '/backup-policies/'.$p['id'], $this->owner, ['confirm' => true]);
        self::assertContains($this->statusCode(), [200, 202]);
        self::assertSame(0, $this->api('GET', '/backup-policies', $this->owner)['total']);
    }

    public function testCertificateChangeNeedsManageAndTenancy(): void
    {
        $domain = new Domain($this->managed($this->environment), 'alpha.example', $this->service($this->environment));
        $domain->markVerified();
        $this->em->persist($domain);
        $this->em->flush();
        $job = $this->api('POST', '/certificates', $this->owner, ['hostname' => 'alpha.example', 'environmentId' => $this->environment->getId()]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        $id = $job['resource']['id'];
        $reader = $this->user('reader@example.test');
        $this->member($reader, $this->subscription, Role::Readonly);

        $this->api('PATCH', '/certificates/'.$id, $this->other, ['autoRenew' => false]);
        self::assertSame(404, $this->statusCode());
        $this->api('PATCH', '/certificates/'.$id, $reader, ['autoRenew' => false]);
        self::assertSame(403, $this->statusCode());
        self::assertTrue($this->api('GET', '/certificates/'.$id, $this->owner)['autoRenew'], 'unchanged');
        $changed = $this->api('PATCH', '/certificates/'.$id, $this->owner, ['autoRenew' => false]);
        self::assertSame(200, $this->statusCode(), json_encode($changed));
        self::assertFalse($changed['autoRenew']);
        $this->api('PATCH', '/certificates/'.$id, $this->owner, ['issuer' => 'evil-ca']);
        self::assertSame(422, $this->statusCode());
    }

    public function testDnsProviderChangeIsOperatorOnly(): void
    {
        $provider = $this->powerDnsProvider();
        foreach ([$this->owner, $this->other] as $customer) {
            $this->api('PATCH', '/dns/providers/'.$provider['id'], $customer, ['name' => 'Hijacked']);
            self::assertSame(403, $this->statusCode());
        }
        $tech = $this->user('tech@example.test', operator: true, operatorRole: 'technician');
        $this->api('PATCH', '/dns/providers/'.$provider['id'], $tech, ['name' => 'Tech']);
        self::assertSame(200, $this->statusCode(), 'dns.provider.manage is part of the Techniker role');
        $reader = $this->user('ro-op@example.test', operator: true, operatorRole: 'readonly');
        $this->api('PATCH', '/dns/providers/'.$provider['id'], $reader, ['name' => 'Reader']);
        self::assertSame(403, $this->statusCode(), 'a read-only operator may not change providers');
        $named = $this->api('PATCH', '/dns/providers/'.$provider['id'], $this->operator, ['name' => 'Eigener DNS']);
        self::assertSame(200, $this->statusCode(), json_encode($named));
        self::assertSame('Eigener DNS', $named['name']);
    }

    public function testServerDomainsOfANodeAreOperatorOnly(): void
    {
        $node = $this->api('GET', '/system/nodes', $this->operator)['items'][0];
        $path = '/system/nodes/'.$node['id'].'/domains';
        $this->api('GET', $path, $this->owner);
        self::assertSame(403, $this->statusCode());
        $this->api('POST', $path, $this->owner, ['hostname' => 'srv.example.com']);
        self::assertSame(403, $this->statusCode());
        $reader = $this->user('ro-op@example.test', operator: true, operatorRole: 'readonly');
        $this->api('GET', $path, $reader);
        self::assertSame(200, $this->statusCode());
        $this->api('POST', $path, $reader, ['hostname' => 'srv.example.com']);
        self::assertSame(403, $this->statusCode(), 'node.manage is not part of a read-only role');
        self::assertSame(0, $this->api('GET', $path, $this->operator)['total']);
        $this->api('POST', $path, $this->operator, ['hostname' => 'not a hostname']);
        self::assertContains($this->statusCode(), [400, 422], 'an administrator gets as far as validation');
    }

    public function testBillingPortalAndInvoicesFollowTheCustomerRoles(): void
    {
        $dev = $this->user('dev@example.test');
        $this->member($dev, $this->subscription, Role::Developer);
        $customer = $this->customerA->getId();
        foreach ([['POST', "/customers/{$customer}/billing/portal"], ['GET', "/customers/{$customer}/invoices"]] as [$method, $path]) {
            $this->api($method, $path, $this->other);
            self::assertSame(404, $this->statusCode(), 'other '.$method);
            $this->api($method, $path, $dev);
            self::assertSame(403, $this->statusCode(), 'developer '.$method);
        }
        $this->api('POST', "/customers/{$customer}/billing/portal", $this->operator);
        self::assertSame(403, $this->statusCode(), 'operators never open the payer portal of a customer (billing.checkout is owner/admin only)');
        $this->api('GET', "/customers/{$customer}/invoices", $this->owner);
        self::assertNotContains($this->statusCode(), [403, 404], 'the owner passes authorisation (billing may be disabled: any other status)');
    }
}
