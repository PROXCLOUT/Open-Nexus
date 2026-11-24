<?php

declare(strict_types=1);

namespace App\Backup;

use App\Api\ProblemException;
use App\Entity\BackupTarget;
use App\Entity\Wire;
use App\Event\Events;
use App\Nexusd\NexusdClientInterface;
use App\Nexusd\NexusdClients;
use App\Nexusd\NexusdException;
use App\Node\Nodes;
use App\Security\Secrets;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Backup targets: validation of the typed connection, sealing of the credentials, the calls to nexusd (credentials per call, only the class the
 * operation needs, never logged) and the rights check (N5: can the daily credential delete?). FTP is an rclone backend under restic; FTPS
 * (explicit TLS) is the default; plaintext FTP does not exist, not even as an opt-in.
 */
final readonly class BackupTargets
{
    /** type => allowed config fields */
    private const CONFIG = [
        's3' => ['provider', 'endpoint', 'region', 'bucket', 'prefix', 'pathStyle', 'storageClass'],
        'b2' => ['bucket', 'prefix'],
        'azure' => ['accountName', 'container', 'prefix'],
        'gcs' => ['bucket', 'prefix'],
        'swift' => ['endpoint', 'region', 'container', 'prefix'],
        'sftp' => ['host', 'port', 'username', 'path', 'hostKeyFingerprint'],
        'ftp' => ['host', 'port', 'username', 'path', 'ftpTls', 'ftpTlsVerify'],
        'rest' => ['endpoint', 'prefix', 'appendOnly'],
        'local' => ['path'],
        'node' => ['nodeId', 'path'],
        'rclone' => ['rcloneBackend', 'path'],
    ];
    /** type => config fields that must be set */
    private const REQUIRED = [
        's3' => ['bucket'], 'b2' => ['bucket'], 'azure' => ['accountName', 'container'], 'gcs' => ['bucket'], 'swift' => ['endpoint', 'container'],
        'sftp' => ['host', 'username', 'hostKeyFingerprint'], 'ftp' => ['host', 'username'], 'rest' => ['endpoint'], 'local' => ['path'], 'node' => ['nodeId'], 'rclone' => ['rcloneBackend'],
    ];
    /** type => credential fields of the `write` class (one of the groups; every field of a group is required) */
    private const CREDENTIALS = [
        's3' => [['accessKeyId', 'secretAccessKey']], 'b2' => [['keyId', 'applicationKey']], 'azure' => [['accountKey'], ['sasToken']], 'gcs' => [['serviceAccountJson']],
        'swift' => [['username', 'password', 'projectId']], 'sftp' => [['privateKey']], 'ftp' => [['password']], 'rest' => [['username', 'password']], 'rclone' => [['remoteConfig']],
        'local' => [], 'node' => [],
    ];
    private const OPTIONAL_CREDENTIALS = ['sftp' => ['passphrase']];

    public function __construct(
        private EntityManagerInterface $em,
        private Secrets $secrets,
        private NexusdClients $clients,
        private Nodes $nodes,
        private Events $events,
    ) {
    }

    /**
     * Validates and normalizes the connection of a target.
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed> normalized config (nulls dropped, FTP defaults applied)
     */
    public function config(string $type, array $config): array
    {
        in_array($type, BackupTarget::TYPES, true) || throw ProblemException::invalid('type', 'one of: '.implode(', ', BackupTarget::TYPES));
        foreach (array_keys($config) as $key) {
            in_array($key, self::CONFIG[$type], true) || throw ProblemException::invalid("config.{$key}", "not valid for type {$type}");
        }
        $config = array_filter($config, static fn ($v) => $v !== null);
        foreach (self::REQUIRED[$type] as $key) {
            (isset($config[$key]) && $config[$key] !== '') || throw ProblemException::invalid("config.{$key}", 'required');
        }
        foreach (['host', 'endpoint', 'path', 'prefix', 'bucket', 'region', 'username', 'accountName', 'container', 'nodeId', 'provider', 'storageClass', 'rcloneBackend', 'hostKeyFingerprint', 'ftpTls'] as $key) {
            isset($config[$key]) && !is_string($config[$key]) && throw ProblemException::invalid("config.{$key}", 'string');
        }
        foreach (['pathStyle', 'appendOnly', 'ftpTlsVerify'] as $key) {
            isset($config[$key]) && !is_bool($config[$key]) && throw ProblemException::invalid("config.{$key}", 'boolean');
        }
        isset($config['port']) && (!is_int($config['port']) || $config['port'] < 1 || $config['port'] > 65535) && throw ProblemException::invalid('config.port', '1-65535');
        foreach (['host'] as $key) {
            isset($config[$key]) && preg_match('/^[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$|^[0-9A-Fa-f:]{2,45}$/', $config[$key]) !== 1 && throw ProblemException::invalid("config.{$key}", 'host name or IP address');
        }
        foreach (['path', 'prefix'] as $key) {
            isset($config[$key]) && (preg_match('~^[A-Za-z0-9._/@+=:-]{0,500}$~', $config[$key]) !== 1 || str_contains($config[$key], '..')) && throw ProblemException::invalid("config.{$key}", 'letters, digits and . _ / @ + = : -, no "..", at most 500 characters');
        }
        isset($config['endpoint']) && preg_match('~^https?://[^\s/]+~', $config['endpoint']) !== 1 && throw ProblemException::invalid('config.endpoint', 'URL');
        isset($config['hostKeyFingerprint']) && preg_match('/^SHA256:[A-Za-z0-9+\/]{43}$/', $config['hostKeyFingerprint']) !== 1 && throw ProblemException::invalid('config.hostKeyFingerprint', 'SHA256:<43 characters>');
        isset($config['provider']) && !in_array($config['provider'], ['aws', 'cloudflare_r2', 'hetzner', 'wasabi', 'backblaze_s3', 'ionos', 'minio', 'garage', 'ceph', 'other'], true) && throw ProblemException::invalid('config.provider', 'unknown provider');
        isset($config['rcloneBackend']) && !in_array($config['rcloneBackend'], ['webdav', 'nextcloud', 'dropbox', 'onedrive', 'gdrive', 'ftp'], true) && throw ProblemException::invalid('config.rcloneBackend', 'webdav, nextcloud, dropbox, onedrive, gdrive, ftp');

        if ($type === 'ftp') {
            $tls = $config['ftpTls'] ?? 'explicit';
            in_array($tls, ['explicit', 'implicit'], true) || throw ProblemException::invalid('config.ftpTls', 'explicit or implicit (plaintext FTP is not supported)');
            $config['ftpTls'] = $tls;
            $config['ftpTlsVerify'] ??= true;
            $config['port'] ??= $tls === 'implicit' ? 990 : 21;
        }
        if ($type === 'sftp') {
            $config['port'] ??= 22;
        }

        return $config;
    }

    /**
     * Validates the credential classes of a target and returns them as given (the `write` class is checked against the type).
     *
     * @param array<string, mixed> $credentials
     *
     * @return array<string, array<string, string>>
     */
    public function credentials(string $type, array $credentials, bool $requireWrite): array
    {
        foreach (array_keys($credentials) as $class) {
            in_array($class, ['write', 'read', 'maintenance'], true) || throw ProblemException::invalid("credentials.{$class}", 'write, read or maintenance');
        }
        $out = [];
        foreach (['write', 'read', 'maintenance'] as $class) {
            if (!isset($credentials[$class])) {
                continue;
            }
            is_array($credentials[$class]) || throw ProblemException::invalid("credentials.{$class}", 'object');
            $allowed = [...array_merge(...(self::CREDENTIALS[$type] ?: [[]])), ...(self::OPTIONAL_CREDENTIALS[$type] ?? [])];
            foreach ($credentials[$class] as $key => $value) {
                in_array($key, $allowed, true) || throw ProblemException::invalid("credentials.{$class}.{$key}", "not valid for type {$type}");
                is_string($value) && $value !== '' && strlen($value) <= 20000 || throw ProblemException::invalid("credentials.{$class}.{$key}", 'non-empty string');
            }
            $out[$class] = $credentials[$class];
        }
        if ($requireWrite && self::CREDENTIALS[$type] !== []) {
            $write = $out['write'] ?? throw ProblemException::invalid('credentials.write', 'required');
            $ok = array_filter(self::CREDENTIALS[$type], static fn (array $group) => array_diff($group, array_keys($write)) === []) !== [];
            $ok || throw ProblemException::invalid('credentials.write', 'required fields: '.implode(' or ', array_map(static fn (array $g) => implode(', ', $g), self::CREDENTIALS[$type])));
        }

        return $out;
    }

    /** @param array<string, array<string, string>> $credentials */
    public function seal(array $credentials): string
    {
        return $this->secrets->encrypt(json_encode($credentials, JSON_THROW_ON_ERROR));
    }

    public function sealPassphrase(string $passphrase): string
    {
        return $this->secrets->encrypt($passphrase);
    }

    public static function newPassphrase(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /** @return array<string, array<string, string>> */
    public function credentialsOf(BackupTarget $target): array
    {
        return json_decode($this->secrets->decrypt($target->getCredentials()), true, 8, JSON_THROW_ON_ERROR);
    }

    public function passphraseOf(BackupTarget $target): string
    {
        return $this->secrets->decrypt($target->getPassphrase());
    }

    /** @return array{type: string, config: array<string, mixed>} the typed connection nexusd needs (no secrets) */
    public function targetArg(BackupTarget $target): array
    {
        return ['type' => $target->getType(), 'config' => (object) $target->getConfig()];
    }

    /**
     * The argument set every restic operation shares: typed connection, credentials of the one class needed (falls back to `write`) and passphrase.
     *
     * @return array{target: array<string, mixed>, credentials: array<string, mixed>, passphrase: string}
     */
    public function access(BackupTarget $target, string $class): array
    {
        $all = $this->credentialsOf($target);
        $creds = $all[$class] ?? ($class === 'maintenance' ? [] : $all['write'] ?? []);

        return ['target' => $this->targetArg($target), 'credentials' => [$class => (object) $creds], 'passphrase' => $this->passphraseOf($target)];
    }

    public function client(): NexusdClientInterface
    {
        return $this->clients->for($this->nodes->local());
    }

    /**
     * One restic operation against the target.
     *
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     *
     * @throws NexusdException
     */
    public function call(BackupTarget $target, string $op, array $args, string $class, ?string $requestId = null, ?NexusdClientInterface $client = null): array
    {
        return ($client ?? $this->client())->call($op, $this->access($target, $class) + $args, $requestId);
    }

    /**
     * Rights check (`backup.target.test`): writes, reads, tries to delete with the daily credentials. Records capabilities, status and warnings.
     *
     * @return array<string, mixed> `BackupTargetTestResult`
     */
    public function test(BackupTarget $target): array
    {
        $creds = $this->credentialsOf($target);
        $args = ['target' => $this->targetArg($target), 'credentials' => array_map(static fn (array $c) => (object) $c, array_intersect_key($creds, ['write' => 1, 'read' => 1])), 'probe' => true];
        try {
            $r = $this->client()->call('backup.target.test', $args);
        } catch (NexusdException $e) {
            $target->markUnreachable();
            $this->em->flush();
            $this->events->publish('backup_target.unreachable', ['target' => $target->getName(), 'code' => $e->errorCode], ['backupTargetId' => $target->getId()], 'backup_target.unreachable:'.$target->getId().':'.date('Y-m-d'));

            throw $e;
        }

        $reachable = (bool) ($r['reachable'] ?? false);
        $write = $reachable && ($r['write'] ?? false);
        $read = $reachable && ($r['read'] ?? false);
        $denied = $r['deleteDenied'] ?? null; // null: could not be tried
        $lock = in_array($r['objectLock'] ?? 'unknown', ['none', 'governance', 'compliance', 'unknown'], true) ? $r['objectLock'] : 'unknown';
        $canDelete = $denied !== true && $lock !== 'compliance' && $lock !== 'governance';
        $warnings = [];
        $type = $target->getType();
        if ($canDelete) {
            $warnings[] = ['key' => 'backup_target.can_delete', 'params' => ['type' => $type]];
        }
        if ($type === 'ftp') {
            $warnings[] = ['key' => 'backup_target.ftp_cannot_enforce_append_only', 'params' => new \stdClass()];
        }
        $type === 'ftp' && ($target->getConfig()['ftpTlsVerify'] ?? true) === false && $warnings[] = ['key' => 'backup_target.tls_verify_off', 'params' => new \stdClass()];
        $type === 'rclone' && $warnings[] = ['key' => 'backup_target.not_recommended', 'params' => new \stdClass()];
        $capabilities = ['write' => $write, 'read' => $read, 'delete' => $canDelete, 'objectLock' => $lock];
        $status = match (true) {
            !$write => 'unreachable',
            !$canDelete => 'ok',
            $target->hasAcknowledgedDeleteRisk() => 'degraded', // the operator accepts that this target cannot enforce append-only (N5)
            default => 'unverified',
        };
        $target->recordTest($status, $capabilities, $warnings);
        $this->em->flush();
        $ids = ['backupTargetId' => $target->getId()];
        if ($status === 'unreachable') {
            $this->events->publish('backup_target.unreachable', ['target' => $target->getName(), 'code' => 'backup.target_unreachable'], $ids, 'backup_target.unreachable:'.$target->getId().':'.date('Y-m-d'));
        } elseif ($canDelete) {
            $this->events->publish('backup_target.can_delete_warning', ['target' => $target->getName(), 'credentialClass' => 'write'], $ids, 'backup_target.can_delete_warning:'.$target->getId().':'.date('Y-m-d'));
        }

        $checks = [
            ['id' => 'reachable', 'ok' => $reachable],
            ['id' => 'write', 'ok' => $write],
            ['id' => 'read', 'ok' => $read],
            ['id' => 'delete_denied', 'ok' => !$canDelete, 'detail' => $canDelete ? ['key' => 'backup_target.can_delete', 'params' => ['type' => $type]] : null],
            ['id' => 'object_lock', 'ok' => $lock !== 'unknown', 'detail' => ['key' => 'backup_target.object_lock.'.$lock, 'params' => new \stdClass()]],
            ['id' => 'latency', 'ok' => isset($r['latencyMs'])],
            ['id' => 'throughput', 'ok' => isset($r['throughputMbPerSecond'])],
        ];
        $type === 'sftp' && $checks[] = ['id' => 'host_key', 'ok' => ($r['hostKeyFingerprint'] ?? $target->getConfig()['hostKeyFingerprint'] ?? null) === ($target->getConfig()['hostKeyFingerprint'] ?? null)];

        return [
            'ok' => $write && $read && $status !== 'unverified',
            'checks' => $checks,
            'capabilities' => $capabilities,
            'latencyMs' => $r['latencyMs'] ?? null,
            'throughputMbPerSecond' => (object) ($r['throughputMbPerSecond'] ?? []),
            'warnings' => $warnings,
        ];
    }

    /** @return array<string, mixed> `BackupTarget` */
    public function view(BackupTarget $target, int $usedByPolicies = 0, ?string $recoveryKey = null): array
    {
        $creds = $this->credentialsOf($target);

        return [
            'id' => $target->getId(),
            'name' => $target->getName(),
            'type' => $target->getType(),
            'config' => (object) $target->getConfig(),
            'credentialsSet' => ['write' => isset($creds['write']), 'read' => isset($creds['read']), 'maintenance' => isset($creds['maintenance'])],
            'objectLock' => $target->getObjectLock(),
            'lockDays' => $target->getLockDays(),
            'retentionExecutor' => $target->getRetentionExecutor(),
            'limits' => (object) $target->getLimits(),
            'customerSelectable' => $target->isCustomerSelectable(),
            'usage' => $target->getUsage(),
            'notRecommendedForSystemBackups' => $target->getType() === 'rclone',
            'status' => $target->getStatus(),
            'capabilities' => $target->getCapabilities(),
            'warnings' => array_map(static fn (array $w) => ['key' => $w['key'], 'params' => Wire::object((array) ($w['params'] ?? []))], $target->getWarnings()),
            'usedBytes' => $target->getUsedBytes(),
            'snapshotCount' => $target->getSnapshotCount(),
            'lastTestAt' => Wire::iso($target->getLastTestAt()),
            'lastSuccessAt' => Wire::iso($target->getLastSuccessAt()),
            'monthlyCostEstimate' => $target->getMonthlyCostEstimate(),
            'usedByPolicies' => $usedByPolicies,
            'acknowledgeDeleteRisk' => $target->hasAcknowledgedDeleteRisk(),
            'recoveryKey' => $recoveryKey,
            'createdAt' => Wire::iso($target->getCreatedAt()),
        ];
    }
}
