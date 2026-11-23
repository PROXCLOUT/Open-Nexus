<?php

declare(strict_types=1);

namespace App\Audit;

use App\Api\Body;
use App\Api\ProblemException;
use App\Entity\AuditCheckpoint;
use App\Entity\Wire;
use App\Event\Events;
use App\Security\Secrets;
use App\System\Settings;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The copy of the audit outside the server: configuration (credentials write-only, encrypted at rest, never returned), the delete-protection test and
 * the push of new events and checkpoints. A chain alone proves nothing when an attacker controls application and storage: the copy with its own credentials does.
 */
final class AuditExport
{
    private const SETTING = 'audit.export';
    private const BATCH = 500;
    /** @var array<string, list<string>> */
    private const TARGET_FIELDS = ['https' => ['url'], 's3' => ['endpoint', 'bucket', 'region', 'prefix'], 'sftp' => ['host', 'port', 'path', 'hostKeyFingerprint']];

    /** @param iterable<ExportTransport> $transports */
    public function __construct(
        private readonly Settings $settings,
        private readonly Secrets $secrets,
        private readonly AuditChain $chain,
        private readonly Connection $db,
        private readonly Events $events,
        #[AutowireIterator('app.audit_export')] private readonly iterable $transports,
    ) {
    }

    /** @return array<string, mixed> `AuditExportConfig`; credentials are never shown */
    public function view(): array
    {
        $c = $this->config();

        return [
            'enabled' => $c['enabled'],
            'type' => $c['type'],
            'target' => Wire::object($c['target']),
            'credentialsSet' => $c['credentials'] !== null,
            'deleteProtection' => ['verified' => $c['verifiedAt'] !== null, 'verifiedAt' => $c['verifiedAt'], 'retentionDays' => $c['retentionDays']],
            'lastExportedSeq' => $c['lastExportedSeq'],
            'lastExportAt' => $c['lastExportAt'],
            'lastError' => $c['lastError'],
        ];
    }

    /** @throws ProblemException 422 audit.export_not_delete_protected|audit.export_transport_unsupported|validation.failed */
    public function set(Body $body): array
    {
        $current = $this->config();
        $type = $body->string('type');
        isset(self::TARGET_FIELDS[$type]) || throw ProblemException::invalid('type', 's3, sftp or https');
        $target = $body->object('target');
        foreach (self::TARGET_FIELDS[$type] as $field) {
            isset($target[$field]) && is_scalar($target[$field]) && $target[$field] !== '' || throw ProblemException::invalid("target.{$field}", 'required');
        }
        $target = array_intersect_key($target, array_flip(self::TARGET_FIELDS[$type]));
        $credentials = $body->has('credentials') ? $body->object('credentials') : null;
        $encrypted = $credentials === null ? $current['credentials'] : $this->secrets->encrypt(json_encode(array_map('strval', $credentials), JSON_THROW_ON_ERROR));
        $next = ['enabled' => $body->optionalBool('enabled') ?? false, 'type' => $type, 'target' => $target, 'credentials' => $encrypted, 'verifiedAt' => null, 'retentionDays' => null] + $current;
        if ($next['enabled']) {
            $checks = $this->run($next);
            $checks['protected'] || throw new ProblemException(422, $checks['supported'] ? 'audit.export_not_delete_protected' : 'audit.export_transport_unsupported');
            $next['verifiedAt'] = Wire::iso(new \DateTimeImmutable());
        }
        $next['lastError'] = null;
        $this->settings->setJson(self::SETTING, $next);

        return $this->view();
    }

    /** @return array{ok: bool, checks: list<array{id: string, ok: bool, detail?: string}>, checkedAt: string} `AuditExportTestResult` (and a test checkpoint is written) */
    public function test(): array
    {
        $config = $this->config();
        $config['credentials'] !== null || throw ProblemException::conflict('audit.export_not_configured');
        $result = $this->run($config);
        if ($result['protected']) {
            $config['verifiedAt'] = Wire::iso(new \DateTimeImmutable());
            $this->settings->setJson(self::SETTING, $config);
        }

        return ['ok' => $result['ok'], 'checks' => $result['checks'], 'checkedAt' => Wire::iso(new \DateTimeImmutable())];
    }

    /** Pushes new events (and the checkpoint) to the copy; failures are remembered and announced once a day. @return int events pushed */
    public function push(?AuditCheckpoint $checkpoint = null): int
    {
        $config = $this->config();
        if (!$config['enabled'] || $config['verifiedAt'] === null) {
            return 0;
        }
        $pushed = 0;
        try {
            $transport = $this->transport($config['type']) ?? throw new \RuntimeException('transport missing');
            $runtime = $this->runtime($config);
            $from = (int) $config['lastExportedSeq'];
            $head = $this->chain->head()['seq'];
            while ($from < $head) {
                $rows = $this->db->fetchAllAssociative('SELECT seq, hash, body FROM audit_events WHERE seq > ? ORDER BY seq LIMIT '.self::BATCH, [$from]);
                if ($rows === []) {
                    break;
                }
                $lines = array_map(static fn (array $r) => json_encode(['hash' => $r['hash']] + json_decode((string) $r['body'], true), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $rows);
                $to = (int) end($rows)['seq'];
                $transport->write($runtime, sprintf('audit-%010d-%010d.ndjson', (int) $rows[0]['seq'], $to), implode("\n", $lines)."\n");
                $pushed += count($rows);
                $from = $to;
                $config['lastExportedSeq'] = $from;
            }
            if ($checkpoint !== null) {
                $transport->write($runtime, sprintf('checkpoint-%010d.json', $checkpoint->getSeq()), json_encode($checkpoint->toArray(), JSON_UNESCAPED_SLASHES));
                $checkpoint->markExported();
            }
            $config['lastExportAt'] = Wire::iso(new \DateTimeImmutable());
            $config['lastError'] = null;
        } catch (\Throwable $e) {
            $config['lastError'] = mb_substr($e->getMessage(), 0, 200);
            $this->events->publish('audit.export_failed', ['reason' => $config['lastError'], 'lagEvents' => $this->chain->head()['seq'] - (int) $config['lastExportedSeq']], [], 'audit.export_failed:'.gmdate('Ymd'));
        }
        $this->settings->setJson(self::SETTING, $config);

        return $pushed;
    }

    /** @return array{enabled: bool, lagEvents: int, lastExportedSeq: int|null, protected: bool, error: string|null} state for the verification and the rule `audit.offsite_copy` */
    public function state(): array
    {
        $c = $this->config();
        $last = $c['lastExportedSeq'];

        return ['enabled' => $c['enabled'], 'lagEvents' => $this->chain->head()['seq'] - (int) $last, 'lastExportedSeq' => $last, 'protected' => $c['verifiedAt'] !== null, 'error' => $c['lastError']];
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array{ok: bool, supported: bool, protected: bool, checks: list<array{id: string, ok: bool, detail?: string}>}
     */
    private function run(array $config): array
    {
        $transport = $this->transport($config['type']);
        if ($transport === null) {
            $checks = [['id' => 'reachable', 'ok' => false, 'detail' => 'transport_not_implemented'], ['id' => 'write', 'ok' => false], ['id' => 'delete_protected', 'ok' => false], ['id' => 'credentials_write_only', 'ok' => false]];

            return ['ok' => false, 'supported' => false, 'protected' => false, 'checks' => $checks];
        }
        $checks = $transport->check($this->runtime($config));
        $by = array_column($checks, 'ok', 'id');

        return ['ok' => !in_array(false, $by, true), 'supported' => true, 'protected' => ($by['delete_protected'] ?? false) && ($by['credentials_write_only'] ?? false), 'checks' => $checks];
    }

    private function transport(string $type): ?ExportTransport
    {
        foreach ($this->transports as $transport) {
            if ($transport->type() === $type) {
                return $transport;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array{target: array<string, mixed>, credentials: array<string, string>}
     */
    private function runtime(array $config): array
    {
        return ['target' => $config['target'], 'credentials' => $config['credentials'] === null ? [] : json_decode($this->secrets->decrypt($config['credentials']), true)];
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        return ($this->settings->getJson(self::SETTING) ?? []) + [
            'enabled' => false, 'type' => 'https', 'target' => [], 'credentials' => null, 'verifiedAt' => null, 'retentionDays' => null,
            'lastExportedSeq' => null, 'lastExportAt' => null, 'lastError' => null,
        ];
    }
}
