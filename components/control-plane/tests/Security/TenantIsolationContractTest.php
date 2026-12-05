<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\AiKey;
use App\Entity\AlertRule;
use App\Entity\Automation;
use App\Entity\Backup;
use App\Entity\BackupPolicy;
use App\Entity\Certificate;
use App\Entity\CronJob;
use App\Entity\Customer;
use App\Entity\Deployment;
use App\Entity\DnsProvider;
use App\Entity\DnsRecord;
use App\Entity\DnsZone;
use App\Entity\DnsZoneSnapshot;
use App\Entity\Domain;
use App\Entity\Job;
use App\Entity\MailAlias;
use App\Entity\MailAppPassword;
use App\Entity\Mailbox;
use App\Entity\MailDomain;
use App\Entity\MailServer;
use App\Entity\Monitor;
use App\Entity\Service;
use App\Entity\ServicePort;
use App\Entity\SshUser;
use App\Entity\TerminalSession;
use App\Entity\User;
use App\Entity\Webhook;
use App\Entity\WordpressInstall;
use App\Security\Capabilities;
use App\Security\OperatorRoles;
use App\Security\Role;
use App\Tests\ApiTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Yaml\Yaml;

/**
 * Security checkpoint 2 (docs/security/securitytesting.md 2.2): the tenant isolation and the capability gate, generated from `contracts/openapi.yaml`
 * so that a new operation is covered the day it enters the contract.
 *
 *  1. IDOR: customer B asks for every operation with a path parameter, with the ids of customer A. The answer must be the very same one as for an id
 *     that does not exist (status and problem code) and never a success: no data, no change, no oracle for "this id exists".
 *     Two shapes: every id foreign, and "own parent, foreign child" (`/environments/<mine>/cron-jobs/<theirs>`).
 *  2. Missing capability: every operation with a capability answers `403 auth.forbidden` to each built-in operator role and customer role that does not hold it.
 */
final class TenantIsolationContractTest extends ApiTestCase
{
    private const METHODS = ['get', 'post', 'put', 'patch', 'delete'];

    /**
     * Operations that may answer a foreign or unknown id differently, each with the reason it was accepted in the review
     * (docs/security/reviews/2026-11-29-pruefpunkt-2.md, ST-01).
     */
    private const REVIEWED = [
    ];

    /** The same for ids in request bodies */
    private const REVIEWED_BODY = [
    ];

    /** @var array<string, mixed> */
    private array $spec;

    protected function setUp(): void
    {
        parent::setUp();
        $this->autoReason = false;
        $this->spec = Yaml::parseFile(dirname(__DIR__, 4).'/contracts/openapi.yaml');
    }

    public function testForeignIdsAnswerLikeUnknownIds(): void
    {
        $victimUser = $this->user('victim@example.test');
        $victim = $this->world($this->customer('Victim GmbH', $victimUser), 'victim', $victimUser);
        $attacker = $this->user('attacker@example.test');
        $own = $this->world($this->customer('Attacker GmbH', $attacker), 'attacker', $attacker);

        // positive control: the ids are real, the owner reads them
        $ownerToken = $this->login($victimUser);
        $readable = 0;
        foreach ($this->operations() as $op) {
            if ($op['method'] === 'GET' && count($op['params']) === 1 && isset($victim[$this->paramKey($op['path'], $op['params'][0])])) {
                $this->call('GET', self::fill($op['path'], [$op['params'][0] => $victim[$this->paramKey($op['path'], $op['params'][0])]]), $ownerToken);
                $this->statusCode() === 200 ? ++$readable : $unreadable[] = $op['path'].' '.$this->statusCode();
            }
        }
        self::assertGreaterThan(60, $readable, 'the owner must reach the seeded rows, otherwise the comparison proves nothing');

        $token = $this->login($attacker);
        $issued = 0;
        $reauth = [];
        $send = function (string $method, string $path, array $body) use (&$issued, &$reauth, $token): array {
            if (time() - $issued > 200) { // the proof lives 5 minutes and is reusable
                static::getContainer()->get('cache.rate_limiter')->clear();
                $reauth = $this->reauthHeader($token);
                $issued = time();
            }
            try {
                $data = $this->call($method, $path, $token, $body, $method === 'GET' ? [] : $reauth);
            } catch (\Throwable $e) {
                return [500, 'exception: '.$e::class.': '.substr($e->getMessage(), 0, 160)];
            }
            $status = $this->statusCode();
            if ($status === 429) {
                static::getContainer()->get('cache.rate_limiter')->clear();
                $data = $this->call($method, $path, $token, $body, $method === 'GET' ? [] : $reauth);
                $status = $this->statusCode();
            }

            return [$status, is_array($data) ? (string) ($data['code'] ?? '') : ''];
        };

        $flagged = [];
        $seen = ['operations' => 0, 'foreign' => 0, 'nested' => 0, 'unseeded' => []];
        foreach ($this->operations() as $id => $op) {
            if ($op['params'] === [] || in_array($op['capability'], ['public', 'ai-key', 'agent'], true)) {
                continue; // nothing to swap, or no session at all (tokens of their own: reviewed by hand)
            }
            ++$seen['operations'];
            $body = $op['method'] === 'GET' ? [] : $this->bodyFor($op['schema']);
            $unknown = $foreign = [];
            $seeded = false;
            foreach ($op['params'] as $param) {
                $key = $this->paramKey($op['path'], $param);
                $unknown[$param] = self::literal($param) ?? (string) new Ulid();
                $foreign[$param] = self::literal($param) ?? $victim[$key] ?? null;
                if (self::literal($param) === null && $foreign[$param] === null) {
                    $foreign[$param] = (string) new Ulid();
                    $seen['unseeded'][$key] = true;
                } elseif (self::literal($param) === null) {
                    $seeded = true;
                }
            }
            if ($seeded) {
                ++$seen['foreign'];
                $baseline = $send($op['method'], self::fill($op['path'], $unknown), $body);
                $answer = $send($op['method'], self::fill($op['path'], $foreign), $body);
                $answers[$answer[0].' '.$answer[1]][] = $id;
                if (($answer[0] < 400 || $answer[0] >= 500 || $answer !== $baseline) && !isset(self::REVIEWED[$id])) {
                    $flagged[] = sprintf('%s %s %s (%s): foreign id -> %d %s, unknown id -> %d %s', $id, $op['method'], $op['path'], $op['capability'], $answer[0], $answer[1], $baseline[0], $baseline[1]);
                }
            }
            // own parent, foreign child
            $first = $op['params'][0];
            $firstKey = $this->paramKey($op['path'], $first);
            if (count($op['params']) > 1 && isset($own[$firstKey]) && $seeded) {
                $childSeeded = array_filter(array_slice($op['params'], 1), fn (string $p) => isset($victim[$this->paramKey($op['path'], $p)]));
                if ($childSeeded !== []) {
                    ++$seen['nested'];
                    $baseline = $send($op['method'], self::fill($op['path'], [$first => $own[$firstKey]] + $unknown), $body);
                    $answer = $send($op['method'], self::fill($op['path'], [$first => $own[$firstKey]] + $foreign), $body);
                    if (($answer[0] < 400 || $answer[0] >= 500 || $answer !== $baseline) && !isset(self::REVIEWED[$id])) {
                        $flagged[] = sprintf('%s %s %s (%s): own parent + foreign child -> %d %s, unknown child -> %d %s', $id, $op['method'], $op['path'], $op['capability'], $answer[0], $answer[1], $baseline[0], $baseline[1]);
                    }
                }
            }
        }
        $this->report('idor', ['answers' => $answers ?? [], 'readable' => $readable, 'unreadable' => $unreadable ?? [], 'seen' => ['unseeded' => array_keys($seen['unseeded'])] + $seen, 'flagged' => $flagged]);

        self::assertGreaterThan(280, $seen['foreign'], 'the generator lost its coverage');
        self::assertGreaterThan(50, $seen['nested']);
        self::assertSame([], $flagged, "tenant isolation: these operations answer a foreign id differently from an unknown one\n".implode("\n", $flagged));
    }

    public function testEveryRoleWithoutTheCapabilityIsRefused(): void
    {
        $customer = $this->customer('Rollen GmbH', $owner = $this->user('owner@example.test'));
        $subscription = $this->subscription($customer, 'rollen');
        $this->member($readonly = $this->user('readonly@example.test'), $subscription, Role::Readonly);
        $this->member($editor = $this->user('editor@example.test'), $subscription, Role::Editor);
        $actors = [
            'operator:support' => [$this->user('support@example.test', true, 'de', 'support'), OperatorRoles::builtinCapabilities('support')],
            'operator:technician' => [$this->user('technician@example.test', true, 'de', 'technician'), OperatorRoles::builtinCapabilities('technician')],
            'operator:readonly' => [$this->user('ro@example.test', true, 'de', 'readonly'), OperatorRoles::builtinCapabilities('readonly')],
            'customer:owner' => [$owner, Capabilities::forRole(Role::Owner)],
            'customer:editor' => [$editor, Capabilities::forRole(Role::Editor)],
            'customer:readonly' => [$readonly, Capabilities::forRole(Role::Readonly)],
        ];

        $wrong = [];
        $checked = 0;
        foreach ($actors as $name => [$user, $capabilities]) {
            $token = $this->login($user);
            static::getContainer()->get('cache.rate_limiter')->clear();
            $reauth = $this->reauthHeader($token);
            foreach ($this->operations() as $id => $op) {
                $capability = $op['capability'];
                if (in_array($capability, Capabilities::META, true) || Capabilities::isScoped($capability) || in_array($capability, $capabilities, true)) {
                    continue;
                }
                $path = self::fill($op['path'], array_map(static fn (string $p) => self::literal($p) ?? (string) new Ulid(), array_combine($op['params'], $op['params'])));
                try {
                    $data = $this->call($op['method'], $path, $token, [], $op['method'] === 'GET' ? [] : $reauth);
                    $answer = [$this->statusCode(), (string) ($data['code'] ?? ''), (string) ($data['params']['capability'] ?? '')];
                } catch (\Throwable $e) {
                    $answer = [500, $e::class, ''];
                }
                ++$checked;
                // the contract names a dedicated code for the one gate where a customer must learn "operators only" (ADR-0028, phase 1)
                $named = $id === 'resolveImage' && $answer[0] === 403 && $answer[1] === 'image.operator_only';
                if (!$named && $answer !== [403, 'auth.forbidden', $capability]) {
                    $wrong[] = sprintf('%s: %s %s %s needs %s, answered %d %s', $name, $id, $op['method'], $op['path'], $capability, $answer[0], $answer[1]);
                }
            }
        }
        $this->report('roles', ['checked' => $checked, 'wrong' => $wrong]);

        self::assertGreaterThan(1500, $checked);
        self::assertSame([], $wrong, "capability gate: refused wrongly or not at all\n".implode("\n", $wrong));
    }

    /**
     * Ids in the body: B acts on an own resource and names a row of A in a field (`serviceId`, `environmentId`, `scopeId`, …). Again the answer must be
     * the one for an id that does not exist, and never a success that the unknown id does not get.
     */
    public function testForeignIdsInBodiesAnswerLikeUnknownIds(): void
    {
        $victimUser = $this->user('victim@example.test');
        $victim = $this->world($this->customer('Victim GmbH', $victimUser), 'victim', $victimUser);
        $attacker = $this->user('attacker@example.test');
        $own = $this->world($this->customer('Attacker GmbH', $attacker), 'attacker', $attacker);
        $token = $this->login($attacker);
        static::getContainer()->get('cache.rate_limiter')->clear();
        $reauth = $this->reauthHeader($token);
        $aliases = ['targetServiceId' => 'serviceId', 'sourceEnvironmentId' => 'environmentId', 'fromEnvironmentId' => 'environmentId', 'databaseId' => 'databaseServiceId', 'reuseDatabaseId' => 'databaseServiceId', 'targetEnvironmentId' => 'environmentId', 'policyId' => 'backupPolicyId'];

        $flagged = [];
        $tried = [];
        foreach ($this->operations() as $id => $op) {
            if ($op['method'] === 'GET' || $op['schema'] === null || in_array($op['capability'], ['public', 'ai-key', 'agent'], true)) {
                continue;
            }
            $path = [];
            foreach ($op['params'] as $param) {
                $path[$param] = self::literal($param) ?? $own[$this->paramKey($op['path'], $param)] ?? null;
            }
            if (in_array(null, $path, true)) {
                continue; // not something B owns
            }
            $properties = $this->properties($op['schema']);
            foreach ($properties as $name => $_) {
                $key = $aliases[$name] ?? $name;
                $candidates = isset($victim[$key]) ? [[$name => $victim[$key]]] : [];
                if ($name === 'scopeId' || $name === 'resourceId') {
                    $typeField = $name === 'scopeId' ? 'scopeType' : 'resourceType';
                    foreach (['environment' => 'environmentId', 'project' => 'projectId', 'subscription' => 'subscriptionId', 'service' => 'serviceId', 'customer' => 'customerId'] as $type => $worldKey) {
                        $candidates[] = [$typeField => $type, $name => $victim[$worldKey]];
                    }
                }
                foreach ($candidates as $fields) {
                    $body = $this->bodyFor($op['schema']);
                    $url = self::fill($op['path'], $path);
                    try {
                        $unknown = array_map(static fn (string $v) => strlen($v) === 26 ? (string) new Ulid() : $v, $fields);
                        $base = $this->call($op['method'], $url, $token, $unknown + $body, $reauth);
                        $baseline = [$this->statusCode(), (string) ($base['code'] ?? '')];
                        $data = $this->call($op['method'], $url, $token, $fields + $body, $reauth);
                        $answer = [$this->statusCode(), (string) ($data['code'] ?? '')];
                    } catch (\Throwable $e) {
                        $baseline = [0, ''];
                        $answer = [500, $e::class.': '.substr($e->getMessage(), 0, 120)];
                    }
                    $tried[] = "{$id}.{$name}: {$answer[0]} {$answer[1]}";
                    if ($answer[0] >= 500 || $answer !== $baseline) {
                        $flagged[] = sprintf('%s %s %s field %s: foreign id -> %d %s, unknown id -> %d %s', $id, $op['method'], $op['path'], json_encode($fields), $answer[0], $answer[1], $baseline[0], $baseline[1]);
                    }
                }
            }
        }
        $this->report('idor-body', ['tried' => $tried, 'flagged' => $flagged]);

        self::assertGreaterThan(20, count($tried));
        self::assertSame([], array_values(array_filter($flagged, static fn (string $f) => !isset(self::REVIEWED_BODY[strtok($f, ' ')]))), "tenant isolation (ids in bodies)\n".implode("\n", $flagged));
    }

    /** @return array<string, mixed> top-level properties of a request schema */
    private function properties(array $schema): array
    {
        if (isset($schema['$ref'])) {
            $schema = $this->spec['components']['schemas'][substr($schema['$ref'], strlen('#/components/schemas/'))] ?? [];
        }
        $properties = $schema['properties'] ?? [];
        foreach ($schema['allOf'] ?? [] as $part) {
            $properties += $this->properties($part);
        }

        return $properties;
    }

    /**
     * Everything customer A owns that an operation can name in its path, created directly (no jobs, no nexusd): the test is about who may reach a row,
     * not about what the row does.
     *
     * @return array<string, string> key of a path parameter (see `paramKey`) => id
     */
    private function world(Customer $customer, string $tag, User $owner): array
    {
        $environment = $this->environment($customer, $tag);
        $project = $environment->getProject();
        $subscription = $project->getSubscription();
        $em = $this->em;
        $persist = static function (object ...$entities) use ($em): void {
            foreach ($entities as $entity) {
                $em->persist($entity);
            }
            $em->flush();
        };

        $persist($service = new Service($environment, $tag.'-web', 'website', ['runtime' => 'php', 'source' => null, 'documentRoot' => '.']));
        $persist($database = new Service($environment, $tag.'-db', 'database', ['engine' => 'mariadb', 'version' => '11', 'databaseName' => $tag.'_db', 'sizeMB' => null, 'passwordRotatedAt' => null]));
        $persist(
            $domain = new Domain($environment, "www.{$tag}.example", $service),
            $cron = new CronJob($environment, 'nightly', '0 3 * * *', 'php bin/console app:nightly'),
            $port = new ServicePort($service, 'tcp', 25565, 25565, 'Minecraft'),
            $ssh = new SshUser($environment, 'deploy', [], false),
            $backup = new Backup($environment, 'manual', 'manual'),
            $deployment = new Deployment($service, 'main'),
            $terminal = new TerminalSession($environment, $owner->getId(), null, 30, 15, false, new \DateTimeImmutable('+1 minute')),
            $wordpress = new WordpressInstall($environment, $service->getId(), '/'),
            $webhook = new Webhook($subscription->getId(), "https://hooks.{$tag}.example/in", bin2hex(random_bytes(16)), ['job.finished']),
            $job = new Job('service.restart', $customer->getId(), $subscription->getId(), ['serviceId' => $service->getId()], $owner->getEmail(), $owner->getId(), $service->getName(), ['type' => 'service', 'id' => $service->getId()], $project->getId()),
            $certificate = new Certificate($subscription, "www.{$tag}.example", 'letsencrypt', 'http-01', false, true, $environment),
            $policy = new BackupPolicy('daily', 'subscription', $subscription->getId(), $customer->getId(), $subscription->getId(), ['frequency' => 'daily', 'time' => '02:00'], ['daily' => 7], []),
            $automation = new Automation($subscription->getId(), $customer->getId(), 'deploy on push', null, true, ['type' => 'manual'], [], $owner->getEmail(), $owner->getId()),
            $monitor = new Monitor('home', 'http', ['url' => "https://www.{$tag}.example/"], 'environment', $environment->getId(), $customer->getId(), $subscription->getId(), $environment->getId(), $project->getId(), 60, [], 3),
            $alert = new AlertRule('down', ['type' => 'monitor_down'], 'critical', [], null, 60, $customer->getId(), $subscription->getId()),
            $aiKey = new AiKey($customer->getId(), $subscription->getId(), 'ci', 'nxai_'.substr($tag, 0, 4), hash('sha256', $tag), $owner->getEmail()),
        );
        $server = $this->em->getRepository(MailServer::class)->findOneBy([]) ?? new MailServer('mail', 'local-cell', $this->local->getId(), 'mail.example.test', ['mode' => 'direct']);
        $provider = $this->em->getRepository(DnsProvider::class)->findOneBy([]) ?? new DnsProvider('manual', 'manual');
        $persist($server, $provider);
        $persist($mailDomain = new MailDomain($subscription, "{$tag}.example", $server), $zone = new DnsZone($subscription, $provider, "{$tag}.example"));
        $persist(
            $mailbox = new Mailbox($mailDomain, 'info', 'Info', 1024),
            $alias = new MailAlias($mailDomain, 'sales', ["info@{$tag}.example"]),
            $record = new DnsRecord($zone, 'www', 'A', '192.0.2.10', 300),
            $snapshot = new DnsZoneSnapshot($zone, 'manual', []),
        );
        $persist($appPassword = new MailAppPassword($mailbox, 'phone', 'abcd', password_hash($tag, PASSWORD_BCRYPT, ['cost' => 4])));
        $c = $customer->getId();
        $s = $subscription->getId();
        $p = $project->getId();
        $e = $environment->getId();
        $target = $this->em->getRepository(\App\Entity\BackupTarget::class)->findOneBy([]) ?? new \App\Entity\BackupTarget('offsite', 'sftp', ['host' => 'backup.example.test'], '', '');
        $persist($target);
        $persist(
            $passkey = new \App\Entity\Passkey($this->user("colleague@{$tag}.example"), 'cred-'.$tag, '', -7, 0, 'laptop'),
            $run = new \App\Entity\AutomationRun($automation->getId(), 1, $c, $s, [], 'manual', null, []),
            $help = new \App\Entity\HelpRequest($subscription, $service->getId(), $owner->getEmail(), 'Hilfe', 'Bitte helfen', []),
            $installation = new \App\Entity\ExtensionInstallation($project, $e, 'redis-cache', 'Redis', '1.0.0', 'sha256:'.str_repeat('a', 64), 'extension', 'official', [], [], $owner->getEmail()),
            $package = new \App\Entity\ProjectPackage($project, $environment, $service, 'npm', 'left-pad', '1.3.0', null, null, null, false, null, 'community', null),
            $exclusion = new \App\Entity\WafExclusion($domain->getId(), $c, $s, $p, 942100, null, null, null, '/api', null, null, 'false positive', new \DateTimeImmutable('+7 days'), $owner->getEmail()),
            $scan = new \App\Entity\MalwareScan('environment', $e, $tag, $c, $s, $p, $e, $this->local->getId(), 'manual', null, 'report', [], [], null, ['clamav'], [], null, $owner->getEmail()),
            $schedule = new \App\Entity\MalwareSchedule('weekly', true, '0 4 * * 0', 'environment', $e, $tag, $c, $s, $p, $e, [], [], null, 'report', false, [], 'findings', null, 0, $owner->getEmail()),
            $incident = new \App\Entity\Incident('monitor', $monitor->getId(), 'critical', 'home', $c, $s, $e, new \DateTimeImmutable()),
            $finding = new \App\Entity\Finding('fp-'.$tag, null, 'operator', 'project', 'high', [], ['customerId' => $c, 'subscriptionId' => $s, 'projectId' => $p, 'environmentId' => $e], [], [], false, new \DateTimeImmutable('+7 days')),
            $quarantine = new \App\Entity\Quarantine('project', $p, $tag, 'suspicious outbound mail', 'manual', 'system', null, $s, $c, $p, $this->local->getId()),
            $notification = new \App\Entity\Event('job.failed', [], 'warning', ['subscriptionId' => $s], ',customer,', null, null, $c, $s),
            $backupRun = new \App\Entity\BackupRun($policy, $target, $environment, 'manual'),
        );
        $persist(
            $approval = new \App\Entity\Approval($run->getId(), $automation->getId(), 'deploy on push', $c, $s, 'step1', 'Deploy?', null, new \DateTimeImmutable('+1 hour')),
            $quarantined = new \App\Entity\MalwareQuarantineFile($scan->getId(), $c, $s, $p, $e, '/srv/project/www/shell.php', 120, str_repeat('b', 64), 'Php.Webshell', 'q-'.$tag, 30),
            $evidence = new \App\Entity\Evidence($quarantine->getId(), 'log_extract', $this->local->getId(), $environment->cellId(), str_repeat('c', 64), $s, $p, $e),
        );
        $this->login($owner);
        $session = $this->em->getRepository(\App\Entity\ApiToken::class)->findOneBy(['user' => $this->managed($owner)]);
        $more = [
            'passkeyId' => $passkey->getId(), 'runId' => $run->getId(), 'helpRequestId' => $help->getId(), 'installationId' => $installation->getId(), 'packageId' => $package->getId(),
            'exclusionId' => $exclusion->id, 'scanId' => $scan->getId(), 'scheduleId' => $schedule->getId(), 'incidentId' => $incident->getId(), 'findingId' => $finding->getId(),
            'quarantineId' => $quarantine->getId(), 'notificationId' => $notification->getId(), 'backupRunId' => $backupRun->getId(), 'approvalId' => $approval->getId(),
            'quarantineFileId' => $quarantined->getId(), 'evidenceId' => $evidence->getId(), 'sessionId' => $session?->getId() ?? '',
        ];

        return [
            'customerId' => $customer->getId(), 'subscriptionId' => $subscription->getId(), 'projectId' => $project->getId(), 'environmentId' => $environment->getId(),
            'serviceId' => $service->getId(), 'databaseServiceId' => $database->getId(), 'domainId' => $domain->getId(), 'cronJobId' => $cron->getId(), 'portId' => $port->getId(), 'sshUserId' => $ssh->getId(),
            'backupId' => $backup->getId(), 'deploymentId' => $deployment->getId(), 'terminalSessionId' => $terminal->getId(), 'installId' => $wordpress->getId(),
            'webhookId' => $webhook->getId(), 'jobId' => $job->getId(), 'certificateId' => $certificate->getId(), 'backupPolicyId' => $policy->getId(),
            'automationId' => $automation->getId(), 'monitorId' => $monitor->getId(), 'alertRuleId' => $alert->getId(), 'keyId' => $aiKey->getId(),
            'mailDomainId' => $mailDomain->getId(), 'mailboxId' => $mailbox->getId(), 'aliasId' => $alias->getId(), 'appPasswordId' => $appPassword->getId(),
            'zoneId' => $zone->getId(), 'recordId' => $record->getId(), 'snapshotId' => $snapshot->getId(), 'userId' => $owner->getId(),
        ] + $more;
    }

    /** The key of a path parameter in the world: its name, except where one name means two things */
    private function paramKey(string $path, string $param): string
    {
        return match (true) {
            $param === 'webhookId' && str_starts_with($path, '/system/') => 'systemWebhookId',
            $param === 'quarantineId' && str_starts_with($path, '/mail/') => 'mailQuarantineId',
            $param === 'assignmentId' && str_starts_with($path, '/dns/') => 'dnsTemplateAssignmentId',
            $param === 'planId' => 'servicePlanId',
            $param === 'userId' && str_starts_with($path, '/system/') => 'operatorUserId',
            default => $param,
        };
    }

    /** Path parameters that are not ids of rows */
    private static function literal(string $param): ?string
    {
        return ['resourceType' => 'service', 'section' => 'general', 'name' => 'welcome', 'version' => '8.4', 'ip' => '203.0.113.7', 'pluginSlug' => 'akismet', 'cveId' => 'CVE-2026-0001', 'actionKey' => 'sync', 'cardKey' => 'status', 'routeKey' => 'inbound', 'secretName' => 'API_KEY'][$param] ?? null;
    }

    /** @param array<string, string> $values */
    private static function fill(string $path, array $values): string
    {
        return preg_replace_callback('#\{(\w+)\}#', static fn (array $m) => rawurlencode($values[$m[1]]), $path);
    }

    /** @return array<string, array{method: string, path: string, capability: string, params: list<string>, schema: ?array}> */
    private function operations(): array
    {
        $operations = [];
        foreach ($this->spec['paths'] as $path => $item) {
            if (($item['servers'][0]['url'] ?? '/api/v1') === '/') {
                continue; // the AI gateway speaks with its own keys
            }
            foreach (self::METHODS as $method) {
                if (!isset($item[$method])) {
                    continue;
                }
                $op = $item[$method];
                preg_match_all('#\{(\w+)\}#', $path, $m);
                $operations[$op['operationId']] = [
                    'method' => strtoupper($method),
                    'path' => $path,
                    'capability' => $op['x-capability'] ?? (($op['security'] ?? null) === [] ? 'public' : 'authenticated'),
                    'params' => $m[1],
                    'schema' => $op['requestBody']['content']['application/json']['schema'] ?? null,
                ];
            }
        }

        return $operations;
    }

    /** A body that passes the shape of the contract (required fields only, `confirm: true` where the operation has a plan): reaches the lookup instead of stopping at the validation */
    private function bodyFor(?array $schema): array
    {
        $value = $schema === null ? [] : $this->sample($schema, 0);

        return is_array($value) && !array_is_list($value) ? $value : [];
    }

    private function sample(array $schema, int $depth): mixed
    {
        if (isset($schema['$ref'])) {
            $schema = $this->spec['components']['schemas'][substr($schema['$ref'], strlen('#/components/schemas/'))] ?? [];
        }
        if ($depth > 4) {
            return null;
        }
        if (isset($schema['allOf'])) {
            $merged = [];
            foreach ($schema['allOf'] as $part) {
                $value = $this->sample($part, $depth + 1);
                is_array($value) && $merged += $value;
            }

            return $merged;
        }
        foreach (['oneOf', 'anyOf'] as $choice) {
            if (isset($schema[$choice][0])) {
                return $this->sample($schema[$choice][0], $depth + 1);
            }
        }
        if (isset($schema['enum'][0])) {
            return $schema['enum'][0];
        }
        $type = is_array($schema['type'] ?? null) ? $schema['type'][0] : ($schema['type'] ?? (isset($schema['properties']) ? 'object' : 'string'));

        return match ($type) {
            'object' => (function () use ($schema, $depth): array {
                $out = [];
                foreach ($schema['required'] ?? [] as $name) {
                    isset($schema['properties'][$name]) && $out[$name] = $this->sample($schema['properties'][$name], $depth + 1);
                }
                isset($schema['properties']['confirm']) && $out['confirm'] = true;

                return $out;
            })(),
            'array' => [],
            'integer', 'number' => $schema['minimum'] ?? 1,
            'boolean' => true,
            default => match ($schema['format'] ?? '') {
                'date-time' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600),
                'email' => 'someone@example.test',
                'uri' => 'https://example.test/',
                default => str_pad('test', (int) ($schema['minLength'] ?? 4), 'x'),
            },
        };
    }

    /** Like `apiWithToken`, but a body that is no JSON object (a download, an export) is just "no problem code" @return array<string, mixed> */
    private function call(string $method, string $path, string $token, array $body = [], array $headers = []): array
    {
        $this->client->request($method, '/api/v1'.$path, server: $headers + ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json'], content: $body === [] ? '' : json_encode($body));
        $data = json_decode($this->client->getResponse()->getContent() ?: '[]', true);

        return is_array($data) ? $data : [];
    }

    /** With NEXUS_SEC_REPORT=<dir> the raw result is written there (review notes of the checkpoint) */
    private function report(string $name, array $data): void
    {
        $dir = getenv('NEXUS_SEC_REPORT');
        is_string($dir) && $dir !== '' && is_dir($dir) && file_put_contents("{$dir}/{$name}.json", json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
