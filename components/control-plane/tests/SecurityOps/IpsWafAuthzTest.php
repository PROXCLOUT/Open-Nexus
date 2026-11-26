<?php

declare(strict_types=1);

namespace App\Tests\SecurityOps;

use App\Security\Role;

/** Intrusion prevention (operators only, `ips.read`/`ips.manage`) and WAF exclusions (tenancy and capability): every operation checked with literal paths. */
final class IpsWafAuthzTest extends SecurityOpsTestCase
{
    public function testCustomersGet403OnEveryIpsOperation(): void
    {
        $calls = [
            ['GET', '/system/intrusion-prevention'], ['PATCH', '/system/intrusion-prevention'], ['POST', '/system/intrusion-prevention/engine'],
            ['GET', '/system/intrusion-prevention/status'], ['GET', '/system/intrusion-prevention/scenarios'], ['PATCH', '/system/intrusion-prevention/scenarios/ssh-bf'],
            ['GET', '/system/intrusion-prevention/decisions'], ['POST', '/system/intrusion-prevention/decisions'], ['DELETE', '/system/intrusion-prevention/decisions/x'],
            ['POST', '/system/intrusion-prevention/decisions/x/trust'], ['GET', '/system/intrusion-prevention/stats'], ['GET', '/system/intrusion-prevention/allowlist'],
            ['POST', '/system/intrusion-prevention/allowlist'], ['DELETE', '/system/intrusion-prevention/allowlist/x'],
        ];
        foreach ($calls as [$method, $path]) {
            $this->api($method, $path, $this->owner, $method === 'GET' ? [] : ['x' => 1]);
            self::assertSame(403, $this->statusCode(), $method.' '.$path);
        }
    }

    public function testReadOnlyOperatorReadsButCannotChangeIps(): void
    {
        $reader = $this->user('reader-op@example.test', operator: true, operatorRole: 'readonly');
        foreach (['', '/status', '/scenarios', '/decisions', '/stats', '/allowlist'] as $suffix) {
            $this->api('GET', '/system/intrusion-prevention'.$suffix, $reader);
            self::assertSame(200, $this->statusCode(), $suffix);
        }
        $this->api('POST', '/system/intrusion-prevention/decisions', $reader, ['target' => '192.0.2.50', 'durationSeconds' => 3600, 'reason' => 'Test']);
        $this->assertProblem(403, 'auth.forbidden');
        $this->api('POST', '/system/intrusion-prevention/allowlist', $reader, ['cidr' => '192.0.2.8', 'note' => 'x']);
        self::assertSame(403, $this->statusCode());
        $this->api('PATCH', '/system/intrusion-prevention/scenarios/ssh-bf', $reader, ['enabled' => false]);
        self::assertSame(403, $this->statusCode());
        $this->api('POST', '/system/intrusion-prevention/engine', $reader, ['engine' => 'fail2ban', 'confirm' => true]);
        self::assertSame(403, $this->statusCode());
        self::assertSame(0, $this->api('GET', '/system/intrusion-prevention/decisions', $this->operator)['total'], 'nothing was banned');
    }

    public function testAdministratorBansAndLiftsAndManagesAllowlist(): void
    {
        $this->api('GET', '/system/intrusion-prevention/status', $this->operator);
        self::assertSame(200, $this->statusCode());
        $this->api('GET', '/system/intrusion-prevention/stats', $this->operator);
        self::assertSame(200, $this->statusCode());
        $this->api('GET', '/system/intrusion-prevention/scenarios', $this->operator);
        self::assertSame(200, $this->statusCode());
        $settings = $this->api('GET', '/system/intrusion-prevention', $this->operator);
        self::assertSame(200, $this->statusCode());
        $this->api('PATCH', '/system/intrusion-prevention', $this->operator, ['version' => $settings['version'], 'changes' => ['allowlist' => [['cidr' => '198.51.100.0/24', 'note' => 'Büro']]]]);
        self::assertSame(200, $this->statusCode());
        $ban = $this->api('POST', '/system/intrusion-prevention/decisions', $this->operator, ['target' => '192.0.2.50', 'durationSeconds' => 3600, 'reason' => 'Angriff auf die Anmeldung']);
        self::assertContains($this->statusCode(), [200, 201], json_encode($ban));
        self::assertSame(1, $this->api('GET', '/system/intrusion-prevention/decisions', $this->operator)['total']);
        $trusted = $this->api('POST', '/system/intrusion-prevention/decisions/'.$ban['id'].'/trust', $this->operator, ['note' => 'Kunde meldet Fehlalarm']);
        self::assertContains($this->statusCode(), [200, 201], json_encode($trusted));
        self::assertSame(0, $this->api('GET', '/system/intrusion-prevention/decisions', $this->operator)['total'], 'trusting an address lifts its ban');
        $second = $this->api('POST', '/system/intrusion-prevention/decisions', $this->operator, ['target' => '203.0.113.77', 'durationSeconds' => 3600, 'reason' => 'Angriff auf die Anmeldung']);
        self::assertContains($this->statusCode(), [200, 201], json_encode($second));
        $this->api('DELETE', '/system/intrusion-prevention/decisions/'.$second['id'], $this->operator);
        self::assertSame(204, $this->statusCode());
        $entry = $this->api('POST', '/system/intrusion-prevention/allowlist', $this->operator, ['cidr' => '192.0.2.8', 'note' => 'Büro']);
        self::assertSame(201, $this->statusCode(), json_encode($entry));
        $before = $this->api('GET', '/system/intrusion-prevention/allowlist', $this->operator)['total'];
        self::assertGreaterThanOrEqual(1, $before);
        $this->api('DELETE', '/system/intrusion-prevention/allowlist/'.$entry['id'], $this->operator);
        self::assertSame(204, $this->statusCode());
        $scenario = $this->api('PATCH', '/system/intrusion-prevention/scenarios/ssh-bf', $this->operator, ['enabled' => false]);
        self::assertSame(200, $this->statusCode(), json_encode($scenario));
    }

    public function testWafExclusionsAreTenantScopedAndNeedManage(): void
    {
        $path = '/sites/'.$this->domain->getId().'/waf/exclusions';
        $body = ['ruleId' => 920350, 'reason' => 'Der Monitoring-Dienst ruft die Seite per IP auf.', 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 30 * 86400)];
        $created = $this->api('POST', $path, $this->owner, $body);
        self::assertSame(201, $this->statusCode(), json_encode($created));
        self::assertSame(1, $this->api('GET', $path, $this->owner)['total']);

        $this->api('GET', $path, $this->other);
        self::assertSame(404, $this->statusCode());
        $this->api('DELETE', $path.'/'.$created['id'], $this->other);
        self::assertSame(404, $this->statusCode());

        $reader = $this->user('reader@example.test');
        $this->member($reader, $this->domain->getEnvironment()->getSubscription(), Role::Editor);
        $this->api('GET', $path, $reader);
        self::assertSame(200, $this->statusCode());
        $this->api('DELETE', $path.'/'.$created['id'], $reader);
        self::assertSame(403, $this->statusCode());
        self::assertSame(1, $this->api('GET', $path, $this->owner)['total'], 'the exclusion survived');

        $this->api('DELETE', $path.'/'.$created['id'], $this->owner);
        self::assertSame(204, $this->statusCode());
        self::assertSame(0, $this->api('GET', $path, $this->owner)['total']);
    }
}
