<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\User;
use App\Metrics\MetricSampler;
use App\Node\NodeMonitor;
use App\Tests\ApiTestCase;

/** Settings hub: all sections, schema, generic read/patch (version, validation, secrets, audit), SMTP test; notification preferences; utilisation breakdown. */
final class SettingsHubTest extends ApiTestCase
{
    private User $operator;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operator = $this->user('op@example.test', operator: true);
        $this->owner = $this->user('owner@example.test');
    }

    private function patch(string $section, array $changes, ?int $version = null): array
    {
        $version ??= $this->api('GET', "/system/settings/{$section}", $this->operator)['version'];

        return $this->api('PATCH', "/system/settings/{$section}", $this->operator, ['version' => $version, 'changes' => $changes]);
    }

    public function testAllSectionsAndTheSchemaAgree(): void
    {
        $all = $this->api('GET', '/system/settings', $this->operator);
        self::assertSame(200, $this->statusCode());
        foreach (['general', 'customerDefaults', 'hostingDefaults', 'dns', 'mail', 'backups', 'security', 'notifications', 'updates', 'store', 'legal', 'capacity', 'monitoring'] as $id) {
            self::assertArrayHasKey($id, $all);
            self::assertSame(0, $all[$id]['version']);
        }
        self::assertSame('OpenNexus', $all['general']['branding']['productName']);
        self::assertFalse($all['mail']['smtp']['passwordSet']);
        self::assertArrayNotHasKey('password', $all['mail']['smtp']);

        $schema = $this->api('GET', '/system/settings/schema', $this->operator)['sections'];
        self::assertSame(array_keys($all), array_column($schema, 'id'));
        foreach ($schema as $section) {
            $paths = array_column($section['fields'], 'path');
            self::assertSame($paths, array_values(array_unique($paths)), 'each field exactly once');
            foreach ($section['fields'] as $field) {
                self::assertStringStartsWith("settings.{$section['id']}.", $field['labelKey']);
                self::assertNotEmpty($field['hintKey'].$field['helpKey'].$field['exampleKey']);
            }
        }
        $mail = array_column(array_column($schema, null, 'id')['mail']['fields'], null, 'path');
        self::assertTrue($mail['smtp.password']['secret']);
        self::assertTrue($mail['smtp.host']['reauth']);

        $this->api('GET', '/system/settings', $this->owner);
        self::assertSame(403, $this->statusCode());
    }

    public function testPatchIsVersionedValidatedAndAudited(): void
    {
        $saved = $this->patch('general', ['branding' => ['productName' => 'Acme Hosting'], 'timezone' => 'Europe/Berlin'], 0);
        self::assertSame(200, $this->statusCode());
        self::assertSame([1, 'Acme Hosting', 'Europe/Berlin'], [$saved['version'], $saved['branding']['productName'], $saved['timezone']]);
        self::assertSame('OpenNexus', $this->patch('general', ['branding' => ['productName' => null]])['branding']['productName'], 'null = default');

        $this->patch('general', ['timezone' => 'Berlin'], 2);
        $this->assertProblem(422, 'settings.invalid');
        self::assertSame('timezone', $this->lastProblem()['params']['field']);
        $this->patch('general', ['timezone' => 'Europe/Paris'], 0);
        $this->assertProblem(409, 'settings.version_conflict');
        $this->patch('general', ['nope' => 1], 2);
        $this->assertProblem(422, 'settings.invalid');
        $this->patch('general', ['branding' => ['accentColor' => '#ffff00']], 2);
        self::assertSame('contrast', $this->lastProblem()['params']['reason']);
        $this->patch('legal', ['auditRetentionMonths' => 3]);
        $this->assertProblem(422, 'settings.invalid');
        $this->patch('mail', ['smtp' => ['port' => 70000]]);
        $this->assertProblem(422, 'settings.invalid');
        $this->patch('vulnerabilities', []);
        self::assertSame(501, $this->statusCode(), 'sections of other areas arrive with their provider');

        $audit = $this->api('GET', '/system/audit?action=settings.section.changed', $this->operator);
        self::assertSame('general', $audit['items'][0]['metadata']['section'] ?? null);
    }

    public function testSecretsAreWriteOnlyAndNeverAudited(): void
    {
        $saved = $this->patch('mail', ['smtp' => ['host' => 'smtp.example.test', 'username' => 'u', 'password' => 'geheim-123']]);
        self::assertSame(200, $this->statusCode());
        self::assertTrue($saved['smtp']['passwordSet']);
        self::assertStringNotContainsString('geheim-123', json_encode($saved));
        self::assertStringNotContainsString('geheim-123', json_encode($this->api('GET', '/system/settings', $this->operator)));
        self::assertStringNotContainsString('geheim-123', json_encode($this->api('GET', '/system/audit?action=settings.section.changed', $this->operator)));
        $stored = static::getContainer()->get(\App\System\Settings::class)->get('settings.mail');
        self::assertStringNotContainsString('geheim-123', (string) $stored, 'encrypted at rest');
        self::assertSame('geheim-123', static::getContainer()->get(\App\System\Settings\SettingsEngine::class)->value('mail', 'smtp.password'));

        self::assertFalse($this->patch('mail', ['smtp' => ['password' => '']])['smtp']['passwordSet'], 'empty string deletes');
    }

    public function testTheOperatorAllowListMustContainTheOwnAddress(): void
    {
        $this->patch('security', ['operatorIpAllowlist' => ['203.0.113.0/24']]);
        $this->assertProblem(422, 'security.ip_lockout');
        $this->patch('security', ['operatorIpAllowlist' => ['127.0.0.1']]);
        self::assertSame(200, $this->statusCode());
    }

    public function testThePanelCanUseTheRelayOfTheMailServer(): void
    {
        self::assertTrue($this->patch('mail', ['smtp' => ['useMailServerRelay' => true]])['smtp']['useMailServerRelay']);
        $this->api('POST', '/system/settings/mail/test', $this->operator, ['to' => 'op@example.test']);
        $this->assertProblem(409, 'mailserver.relay_not_set'); // no mail server (or no smarthost) yet: nothing falls back silently
    }

    /** Operator report: "SMTP relay" and "smarthost" had to work. The panel's own mailer follows settings.mail.smtp; customer mail follows the mail server relay. */
    public function testThePanelMailerFollowsTheSettingsAndTheMailServerSmarthost(): void
    {
        $mailer = self::getContainer()->get(\App\System\SystemMailer::class);
        $smtp = fn () => $this->api('GET', '/system/settings/mail', $this->operator)['smtp'];
        self::assertNull($mailer->dsn($smtp()), 'nothing set: the installation default (MAILER_DSN) stays');

        $this->patch('mail', ['smtp' => ['enabled' => true, 'host' => 'smtp.relay.example', 'port' => 587, 'security' => 'starttls', 'username' => 'api key', 'password' => 'p@ss/word']]);
        self::assertSame('smtp://api%20key:p%40ss%2Fword@smtp.relay.example:587', $mailer->dsn($smtp()));
        $this->patch('mail', ['smtp' => ['security' => 'tls', 'port' => 465]]);
        self::assertStringStartsWith('smtps://', $mailer->dsn($smtp()));
        $this->patch('mail', ['smtp' => ['security' => 'none', 'port' => 25]]);
        self::assertStringEndsWith(':25?auto_tls=false', $mailer->dsn($smtp()));
        $this->patch('mail', ['smtp' => ['enabled' => false]]);
        self::assertNull($mailer->dsn($smtp()));

        // the smarthost of the (default) mail server: same host, port and credentials as for customer mail
        $secrets = self::getContainer()->get(\App\Security\Secrets::class);
        $em = self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class);
        $em->persist(new \App\Entity\MailServer('p-mail', 'local-cell', null, 'mail.host.example', ['mode' => 'smarthost', 'host' => 'in-v3.relay.example', 'port' => 587, 'username' => 'user', 'password' => $secrets->encrypt('sh-secret')], 500, true, true));
        $em->flush();
        $this->patch('mail', ['smtp' => ['useMailServerRelay' => true]]);
        self::assertSame('smtp://user:sh-secret@in-v3.relay.example:587', $mailer->dsn($smtp()));
    }

    public function testTheSmtpTestSendsToAnOperatorOnly(): void
    {
        $this->api('POST', '/system/settings/mail/test', $this->operator, ['to' => 'op@example.test']);
        self::assertSame(200, $this->statusCode());
        $this->api('POST', '/system/settings/mail/test', $this->operator, ['to' => 'owner@example.test']);
        self::assertSame(422, $this->statusCode());
        $this->api('POST', '/system/settings/mail/test', $this->owner, ['to' => 'op@example.test']);
        self::assertSame(403, $this->statusCode());
    }

    public function testCapacityThresholdsDriveTheLiveStatus(): void
    {
        $this->patch('capacity', ['thresholds' => ['memory' => ['warnAtPct' => 60, 'criticalAtPct' => 70]]]);
        self::assertSame(200, $this->statusCode());
        $capacity = $this->api('GET', '/system/settings/capacity', $this->operator);
        self::assertSame([60, 70], [$capacity['thresholds']['memory']['warnAtPct'], $capacity['thresholds']['memory']['criticalAtPct']]);
        self::assertSame([null, null], [$capacity['thresholds']['cpu']['warnAtPct'], $capacity['thresholds']['cpu']['criticalAtPct']]);
    }

    public function testNotificationPreferencesFiltersAndMarkAllRead(): void
    {
        $prefs = $this->api('GET', '/me/notification-settings', $this->operator);
        self::assertTrue($prefs['channels']['security']['email']);
        self::assertSame('off', $prefs['digest']['frequency']);

        $this->api('PUT', '/me/notification-settings', $this->operator, [
            'email' => ['enabled' => true, 'minSeverity' => 'info'], 'quietHours' => null,
            'channels' => ['updates' => ['panel' => false]], 'digest' => ['frequency' => 'weekly', 'at' => '07:30', 'weekday' => 3],
        ]);
        self::assertSame(200, $this->statusCode());
        $saved = $this->api('GET', '/me/notification-settings', $this->operator);
        self::assertSame([false, true], [$saved['channels']['updates']['panel'], $saved['channels']['updates']['email']]);
        self::assertSame(['weekly', '07:30', 3], [$saved['digest']['frequency'], $saved['digest']['at'], $saved['digest']['weekday']]);
        $this->api('PUT', '/me/notification-settings', $this->operator, ['email' => ['enabled' => true, 'minSeverity' => 'info'], 'quietHours' => null, 'channels' => ['bogus' => ['panel' => true]]]);
        self::assertSame(422, $this->statusCode());

        $this->api('PUT', '/me/notification-settings', $this->operator, ['email' => ['enabled' => true, 'minSeverity' => 'info'], 'quietHours' => null]);
        $events = static::getContainer()->get(\App\Event\Events::class);
        $events->publish('update.available', ['version' => '1.2'], []);
        $events->publish('backup.failed', ['subscription' => 'x'], []);
        $list = $this->api('GET', '/notifications', $this->operator);
        self::assertSame(200, $this->statusCode());
        $categories = array_column($list['items'], 'category', 'key');
        self::assertSame('updates', $categories['update.available'] ?? null);
        $only = $this->api('GET', '/notifications?category=updates', $this->operator);
        self::assertSame(['update.available'], array_column($only['items'], 'key'));

        $res = $this->api('POST', '/notifications/read-all?category=updates', $this->operator);
        self::assertSame([200, 1], [$this->statusCode(), $res['marked']]);
        self::assertCount(count($list['items']) - 1, $this->api('GET', '/notifications?unread=true', $this->operator)['items']);
        $res = $this->api('POST', '/notifications/read-all', $this->operator);
        self::assertSame(count($list['items']) - 1, $res['marked']);
        self::assertSame(0, $this->api('POST', '/notifications/read-all', $this->operator)['marked']);
    }

    public function testBreakdownListsTargetsLargestFirst(): void
    {
        static::getContainer()->get(NodeMonitor::class)->poll();
        $sampler = static::getContainer()->get(MetricSampler::class);
        $sampler->run();
        $res = $this->api('GET', '/metrics/breakdown?by=node&metric=memory&range=1h', $this->operator);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['node', 'memory', '1h'], [$res['by'], $res['metric'], $res['range']]);
        self::assertNotEmpty($res['items']);
        self::assertSame($this->local->getName(), $res['items'][0]['label']);

        $this->api('GET', '/metrics/breakdown?by=node', $this->owner);
        self::assertSame(403, $this->statusCode());
        $this->api('GET', '/metrics/breakdown?by=subscription&metric=cpu', $this->owner);
        self::assertSame(200, $this->statusCode());
        $this->api('GET', '/metrics/breakdown?by=planet', $this->operator);
        self::assertSame(422, $this->statusCode());
        $this->api('GET', '/metrics/breakdown?by=subscription&metric=requests', $this->operator);
        self::assertSame(422, $this->statusCode());
    }
}
