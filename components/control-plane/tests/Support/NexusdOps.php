<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * The ONE table of nexusd operations and their arguments (contracts/nexusd-ops.md): as strict as the real nexusd, which rejects
 * unknown operations, unknown or missing fields and malformed values with `op.invalid` (N4). `tests/Support/NexusdOpsTableTest`
 * compares the table with the contract, so a change of the contract breaks it.
 *
 * Field specs: `cell`, `svc`, `build`, `label`, `snap`, `str`, `int`, `num`, `bool`, `list`, `map`, `enum:a|b`; a trailing `|null` allows
 * null; a trailing `?` on the KEY makes the field optional; an array is a nested object with the same rules.
 */
final class NexusdOps
{
    private const LIMITS = ['cpu' => 'num', 'memoryMB' => 'int', 'diskGB' => 'int'];
    private const ISOLATION = 'enum:standard|hardened|dedicated';

    /** @return array<string, array<string, string|array<string, mixed>>> */
    public static function table(): array
    {
        $cell = ['name' => 'cell'];
        $service = ['cell' => 'cell', 'service' => 'svc'];

        return [
            'host.info' => [], 'host.health' => [], 'node.baseline' => [], 'node.info' => [], 'cell.list' => [], 'route.list' => [], 'node.release' => [], 'node.decommission' => [], 'node.activate' => [], 'node.admitted.list' => [],
            'node.admit' => ['nodeId' => 'str', 'address' => 'str', 'fingerprint' => 'str', 'keys' => 'list'], 'node.revoke' => ['nodeId' => 'str'], 'node.join.expect' => ['nodeId' => 'str', 'address' => 'str', 'ttlSeconds' => 'int'],
            'cell.create' => $cell + ['label?' => 'label', 'isolation' => self::ISOLATION, 'limits' => self::LIMITS],
            'cell.clone' => $cell + ['label?' => 'label', 'from' => ['cell' => 'cell', 'snapshotId' => 'snap'], 'limits?' => self::LIMITS, 'copyData' => 'bool'],
            'cell.update_limits' => $cell + ['limits' => self::LIMITS],
            'cell.delete' => $cell, 'cell.undelete' => $cell, 'cell.purge' => $cell, 'cell.purge_now' => $cell, 'cell.start' => $cell, 'cell.stop' => $cell,
            'cell.egress.set' => $cell + ['mode' => 'enum:default|strict', 'allow' => 'list'],
            'cell.quarantine' => $cell + ['evidence' => ['memory' => 'bool']],
            'cell.compare' => $cell + ['other' => 'cell'],
            'cell.release' => $cell + ['replacement?' => 'cell'],
            'route.set' => ['host' => 'str', 'cell' => 'cell', 'service' => 'svc', 'port' => 'int', 'page?' => 'enum:maintenance|suspended|service-stopped|empty-site', 'redirect?' => ['to' => 'str', 'status' => 'int', 'until' => 'str'], 'options?' => ['redirect?' => ['www?' => 'str', 'https?' => 'bool'], 'errorPages?' => 'map', 'basicAuth?' => ['realm?' => 'str', 'users' => 'list'], 'ipAllow?' => 'list', 'ipDeny?' => 'list', 'headers?' => 'map', 'staticCacheSeconds?' => 'int', 'maxBodyMB?' => 'int']],
            'route.delete' => ['host' => 'str'],
            'snapshot.create' => ['cell' => 'cell', 'label' => 'str', 'quiesce' => 'bool'],
            'snapshot.list' => ['cell' => 'cell'],
            'snapshot.diff' => ['cell' => 'cell', 'id' => 'snap'],
            'snapshot.restore' => ['cell' => 'cell', 'id' => 'snap'],
            'snapshot.delete' => ['cell' => 'cell', 'id' => 'snap'],
            'cell.export' => $cell + ['snapshotId' => 'snap'],
            'cell.import' => $cell + ['label?' => 'label', 'isolation' => self::ISOLATION, 'limits' => self::LIMITS, 'from' => ['address?' => 'str', 'exportId?' => 'str', 'transferToken?' => 'str', 'importId?' => 'str', 'sha256' => 'str']],
            'cell.import.prepare' => ['sha256' => 'str', 'sizeBytes' => 'int'],
            'build.run' => ['buildId' => 'build', 'cell' => 'cell', 'source' => ['git' => 'str', 'ref' => 'str', 'private?' => 'bool'], 'dockerfile?' => 'str', 'limits' => ['cpu' => 'num', 'memoryMB' => 'int', 'diskGB' => 'int', 'timeoutSeconds' => 'int']],
            'compose.check' => ['spec' => 'str', 'exceptions' => 'list', 'profile?' => 'enum:catalog|stack'],
            'workload.deploy' => $service + [
                'label?' => 'label', 'kind' => 'enum:website|app|catalog', 'runtime' => 'str',
                // `upload`: an archive staged by workload.upload.prepare (runtime node, then git and ref are absent)
                'source' => ['git?' => 'str', 'ref?' => 'str', 'private?' => 'bool', 'upload?' => ['name' => 'str', 'sha256?' => 'str', 'limits?' => 'any'], 'stack?' => 'bool', '|null' => true],
                'image' => ['name' => 'str', 'tag' => 'str', 'digest?' => 'str', '|null' => true],
                'catalog' => ['id' => 'str', 'inputs' => 'map', '|null' => true],
                'port' => 'int|null', 'env' => 'map',
                // runtime image: `{tcp: port}` instead of the HTTP check (nexusd-ops.md, "Container-Dienste")
                'healthCheck' => ['path?' => 'str', 'expectedStatus?' => 'int', 'timeoutSeconds?' => 'int', 'observeSeconds?' => 'int', 'tcp?' => 'int', '|null' => true],
                'exclusiveVolume' => 'bool', 'policyExceptions' => 'list',
                // additive extension of the runtimes (nexusd-ops.md, "Laufzeiten und Pakete"): only for php websites and node apps
                'node?' => 'any|null', 'php?' => 'any|null',
                // runtime binary (nexusd-ops.md, "Laufzeit binary"): a prebuilt release program, only for apps
                'binary?' => ['url' => 'str', 'sha256' => 'str', 'archive' => 'enum:none|tar.gz|zip', 'entrypoint' => 'str', 'args' => 'list', 'tls' => 'bool', '|null' => true],
                'documentRoot?' => 'str',
                // runtime image (nexusd-ops.md, "Container-Dienste", ADR-0028): typed ports, volumes with a size, hard limits, exact egress hosts
                'ports?' => 'list', 'volumes?' => 'list', 'limits?' => self::LIMITS, 'egress?' => 'list', 'upstream?' => ['scheme' => 'enum:http|https'],
                'tlsInsecureInternal?' => 'bool', 'runAsNonRoot?' => 'bool',
                // runtime compose with a stack (nexusd-ops.md, "Eigene Compose-Stacks", ADR-0030): the object is checked by nexusd, not by this table
                'stack?' => 'any|null',
            ],
            'workload.upload.prepare' => $service + ['name' => 'str', 'maxBytes' => 'int'],
            'workload.upload.inspect' => $service + ['name' => 'str', 'limits?' => 'any'],
            'image.resolve' => ['name' => 'str', 'tag?' => 'str', 'digest?' => 'str'],
            'image.approvals.list' => [],
            'stack.key.create' => ['stackId' => 'str'], 'stack.key.rotate' => ['stackId' => 'str'], 'stack.key.delete' => ['stackId' => 'str'],
            'stack.inspect' => ['cell' => 'cell', 'stackId' => 'str', 'repo' => 'str', 'ref' => 'str'], 'stack.approvals.list' => [],
            'git.key.create' => $service, 'git.key.rotate' => $service, 'git.key.delete' => $service, 'git.check' => $service + ['git' => 'str', 'ref' => 'str'],
            'workload.logs' => $service + ['composeService?' => 'str', 'lines' => 'int', 'since?' => 'str'],
            'workload.start' => $service + ['composeService?' => 'str'], 'workload.stop' => $service + ['composeService?' => 'str'], 'workload.status' => $service + ['composeService?' => 'str'],
            'workload.restart' => $service + ['composeService?' => 'str', 'env?' => 'map', 'documentRoot?' => 'str'],
            'workload.delete' => $service + ['composeService?' => 'str', 'purgeData' => 'bool'],
            'database.create' => $service + ['label?' => 'label', 'engine' => 'enum:mariadb|postgres', 'version' => 'str', 'database' => 'str'],
            'database.delete' => $service, 'database.rotate_password' => $service,
            'database.access.set' => $service + ['external' => 'bool'],
            'metrics.sample' => ['cells?' => 'list'],
            'node.isolate' => ['evidence' => ['memory' => 'bool']],
            'host.keys.rotate' => ['kind?' => 'any', 'add' => 'list', 'remove' => 'list'],
            'system.update.apply' => ['version' => 'str'],
            // hosting operations (ADR-0014/0015): top-level fields are checked, values are not (no test needs more yet)
            'waf.config.set' => ['sites' => 'any', 'crsVersion' => 'any', 'anomalyThreshold' => 'any', 'bodyLimits' => 'any', 'customRules' => 'any', 'validateOnly' => 'any', 'dryRun' => 'any|null'],
            'ips.config.set' => ['engine' => 'any', 'scenarios' => 'any', 'banDurationSeconds' => 'any', 'allowlist' => 'any', 'communityBlocklist' => 'any', 'shareSignals' => 'any', 'console' => 'any|null', 'protectedServices' => 'any'],
            'ips.decisions.list' => ['active' => 'any', 'origin?' => 'any', 'limit' => 'any', 'cursor?' => 'any'],
            'ips.ban' => ['target' => 'any', 'durationSeconds' => 'any', 'reason' => 'any'],
            'ips.unban' => ['decisionId' => 'any'],
            'malware.scan.start' => ['scanId' => 'any', 'cell' => 'any', 'paths' => 'any', 'exclude' => 'any', 'maxFileSizeMb' => 'any', 'maxScanSizeMb' => 'any', 'maxFiles' => 'any', 'timeoutSeconds' => 'any', 'engines' => 'any', 'onlyChangedSince?' => 'any', 'concurrency' => 'any'],
            'malware.scan.status' => ['scanId' => 'any'],
            'malware.scan.report' => ['scanId' => 'any', 'cursor?' => 'any', 'limit' => 'any'],
            'malware.scan.cancel' => ['scanId' => 'any'],
            'malware.signatures.update' => ['mirrorUrl?' => 'any'],
            'malware.quarantine.move' => ['cell' => 'any', 'path' => 'any', 'sha256' => 'any', 'scanId' => 'any'],
            'malware.quarantine.restore' => ['cell' => 'any', 'quarantineId' => 'any', 'keepNonExecutable' => 'any'],
            'malware.quarantine.delete' => ['cell' => 'any', 'quarantineId' => 'any'],
            'wp.inventory' => ['cell' => 'any', 'service' => 'any', 'paths?' => 'any'],
            'wp.update' => ['cell' => 'any', 'service' => 'any', 'path' => 'any', 'mode' => 'any', 'core' => 'any|null', 'plugins' => 'any', 'themes' => 'any', 'state' => 'any|null', 'dryRun' => 'any|null'],
            'wp.clone' => ['cell' => 'any', 'service' => 'any', 'path' => 'any', 'fromSnapshot' => 'any', 'targetUrl' => 'any', 'discourageIndexing' => 'any', 'disableMail' => 'any'],
            'wp.maintenance' => ['cell' => 'any', 'service' => 'any', 'path' => 'any', 'enabled' => 'any'],
            'wp.hardening' => ['cell' => 'any', 'service' => 'any', 'path' => 'any', 'checks' => 'any', 'mode' => 'any'],
            'wp.admin.reset_password' => ['cell' => 'any', 'service' => 'any', 'path' => 'any', 'userLogin?' => 'any'],
            'wp.search_replace' => ['cell' => 'any', 'service' => 'any', 'path' => 'any', 'search' => 'any', 'replace' => 'any', 'tables' => 'any', 'dryRun' => 'any|null'],
            'backup.restic.init' => ['target' => 'any', 'credentials' => 'any', 'passphrase' => 'any'],
            'backup.restic.backup' => ['target' => 'any', 'credentials' => 'any', 'passphrase' => 'any', 'cell' => 'any', 'snapshotId' => 'any|null', 'tags' => 'any', 'excludes' => 'any', 'limits' => 'any', 'hooks' => 'any', 'databases?' => 'any', 'mail?' => 'any'],
            'backup.restic.check' => ['target' => 'any', 'credentials' => 'any', 'passphrase' => 'any', 'readData' => 'any', 'subsetPercent' => 'any'],
            'backup.restic.restore' => ['target' => 'any', 'credentials' => 'any', 'passphrase' => 'any', 'resticSnapshotId' => 'any', 'to' => 'any'],
            'backup.restic.forget' => ['target' => 'any', 'credentials' => 'any', 'passphrase' => 'any', 'policy' => 'any', 'prune' => 'any', 'dryRun' => 'any|null'],
            'backup.restic.status' => ['target' => 'any', 'credentials' => 'any', 'passphrase' => 'any'],
            'backup.restic.snapshots' => ['target' => 'any', 'credentials' => 'any', 'passphrase' => 'any', 'cell?' => 'any'],
            'backup.restic.ls' => ['target' => 'any', 'credentials' => 'any', 'passphrase' => 'any', 'resticSnapshotId' => 'any', 'path' => 'any', 'limit' => 'any'],
            'backup.restic.verify' => ['target' => 'any', 'credentials' => 'any', 'passphrase' => 'any', 'resticSnapshotId' => 'any', 'cell' => 'any'],
            'backup.target.test' => ['target' => 'any', 'credentials' => 'any', 'probe' => 'any'],
            'inventory.collect' => ['scope' => 'any', 'cell?' => 'any', 'role?' => 'any', 'include' => 'any'],
            // hosting operations (ADR-0014/0015): top-level fields are checked, values are not (no test needs more yet)
            'platform.cell.ensure' => ['role' => 'any', 'version' => 'any', 'image' => 'any', 'limits?' => 'any'],
            'platform.cell.status' => ['role?' => 'any'],
            'node.ports.set' => ['forwards' => 'any'],
            'edge.route.set' => ['host' => 'any', 'cell' => 'any', 'service' => 'any', 'port' => 'any', 'tls' => 'any'],
            'edge.cert.status' => ['host?' => 'any'],
            'edge.cert.renew' => ['host' => 'any'],
            'edge.cert.custom.set' => ['host' => 'any', 'certPem' => 'any', 'keyPem' => 'any', 'issuer' => 'any'],
            'edge.cert.delete' => ['host' => 'any'],
            'edge.acme.set' => ['email' => 'any', 'staging' => 'any', 'accountKeyPem?' => 'any', 'dns01?' => 'any', 'renewBeforeDays' => 'any'],
            'edge.acme.dns01.set' => ['provider' => 'any', 'apiToken?' => 'any'],
            'dns.zone.set' => ['zone' => 'any', 'kind' => 'any', 'nameservers' => 'any', 'soaContact' => 'any', 'defaultTtl' => 'any', 'dnssec' => 'any', 'masters?' => 'any', 'notify?' => 'any', 'tsigKey?' => 'any'],
            'dns.zone.delete' => ['zone' => 'any'],
            'dns.zone.status' => ['zone?' => 'any'],
            'dns.record.set' => ['zone' => 'any', 'rrsets' => 'any'],
            'dns.record.delete' => ['zone' => 'any', 'rrsets' => 'any'],
            'dns.secondary.set' => ['tsigKeyName' => 'any', 'tsigSecret' => 'any', 'algorithm' => 'any', 'allowAxfrFrom' => 'any', 'notifyTo' => 'any'],
            'mail.domain.set' => ['domain' => 'any', 'dkim' => 'any', 'catchAll' => 'any|null', 'maxMessageMB' => 'any', 'relay' => 'any', 'spam' => 'any', 'sendLimitPerHour' => 'any|null', 'dmarcReports' => 'any', 'greylisting' => 'any', 'antivirus' => 'any', 'quarantineRetentionDays' => 'any'],
            'mail.domain.delete' => ['domain' => 'any'],
            'mail.mailbox.set' => ['domain' => 'any', 'localPart' => 'any', 'passwordHash?' => 'any', 'quotaMB' => 'any', 'enabled' => 'any', 'sendLimitPerHour' => 'any|null', 'displayName?' => 'any', 'forward?' => 'any', 'forwardKeepCopy?' => 'any', 'autoresponder?' => 'any'],
            'mail.mailbox.delete' => ['domain' => 'any', 'localPart' => 'any'],
            'mail.purge' => ['domain' => 'any', 'localPart?' => 'any'],
            'mail.purge_now' => ['domain' => 'any', 'localPart?' => 'any'],
            'mail.alias.set' => ['domain' => 'any', 'source' => 'any', 'destinations' => 'any', 'keepCopy' => 'any'],
            'mail.alias.delete' => ['domain' => 'any', 'source' => 'any'],
            'mail.dkim.rotate' => ['domain' => 'any', 'selector' => 'any'],
            'mail.queue.status' => [],
            'mail.queue.list' => ['status' => 'any', 'limit' => 'any', 'offset' => 'any'],
            'mail.queue.action' => ['action' => 'any', 'ids' => 'any'],
            'mail.quarantine.list' => ['domain' => 'any', 'reason' => 'any', 'limit' => 'any', 'offset' => 'any'],
            'mail.quarantine.release' => ['domain' => 'any', 'id' => 'any'],
            'mail.quarantine.delete' => ['domain' => 'any', 'id' => 'any'],
            'mail.spam.stats' => ['domain' => 'any|null', 'days' => 'any'],
            'mail.webmail.set' => ['enabled' => 'any', 'hostname' => 'any|null', 'hostnames?' => 'list', 'calendar' => 'any', 'contacts' => 'any', 'productName' => 'any', 'logoUrl' => 'any|null'],
            'mail.webmail.login.set' => ['tokenHash' => 'any', 'address' => 'any', 'expiresInSeconds' => 'any'],
            'mail.selftest' => ['hostname' => 'any'],
            'mail.cert.sync' => ['hostname' => 'any'],
            'mail.replication.set' => ['role' => 'any', 'peer' => 'any|null', 'domains' => 'any'],
            // local AI in the platform cell p-ai (ADR-0026)
            'ai.runtime.set' => ['enabled' => 'bool', 'version?' => 'str', 'limits' => ['memoryMB' => 'int', 'diskGB' => 'int', 'cpus' => 'int', 'keepAliveMinutes' => 'int'], 'allowCells?' => 'list'],
            'ai.runtime.status' => [], 'ai.model.list' => [],
            'ai.model.pull' => ['name' => 'str'], 'ai.model.delete' => ['name' => 'str'],
            'ingress.tunnel.set' => ['enabled' => 'any', 'tunnelToken?' => 'any', 'originUrl' => 'any'],
            'ingress.tunnel.status' => [],
            'runtime.install' => ['cell' => 'cell', 'service' => 'svc', 'kind' => 'any', 'version' => 'any', 'settings' => 'any'],
            'php.config.set' => ['cell' => 'cell', 'service' => 'svc', 'version' => 'any', 'ini' => 'any', 'fpm' => 'any', 'extensions' => 'any', 'disableFunctions' => 'any'],
            'package.resolve' => ['cell' => 'cell', 'service' => 'svc', 'source' => 'any', 'name' => 'any', 'version' => 'any|null', 'snapshot?' => 'any'],
            'package.install' => ['cell' => 'cell', 'service' => 'svc', 'source' => 'any', 'name' => 'any', 'version' => 'any', 'integrity' => 'any', 'snapshot?' => 'any', 'allowScripts' => 'any', 'dev?' => 'any'],
            'package.remove' => ['cell' => 'cell', 'service' => 'svc', 'source' => 'any', 'name' => 'any'],
            'package.list' => ['cell' => 'cell', 'service' => 'svc', 'source?' => 'any'],
            'files.list' => ['cell' => 'cell', 'service' => 'svc|null', 'path' => 'any', 'limit' => 'any'],
            'files.stat' => ['cell' => 'cell', 'service' => 'svc|null', 'path' => 'any'],
            'files.read' => ['cell' => 'cell', 'service' => 'svc|null', 'path' => 'any', 'maxBytes' => 'any'],
            'files.write' => ['cell' => 'cell', 'service' => 'svc|null', 'path' => 'any', 'content' => 'any', 'expectedMtime' => 'any|null', 'mode?' => 'any', 'overwrite' => 'any'],
            'files.move' => ['cell' => 'cell', 'service' => 'svc|null', 'from' => 'any', 'to' => 'any', 'overwrite' => 'any'],
            'files.copy' => ['cell' => 'cell', 'service' => 'svc|null', 'from' => 'any', 'to' => 'any', 'overwrite' => 'any', 'recursive' => 'any'],
            'files.delete' => ['cell' => 'cell', 'service' => 'svc|null', 'paths' => 'any', 'recursive' => 'any'],
            'files.mkdir' => ['cell' => 'cell', 'service' => 'svc|null', 'path' => 'any', 'parents' => 'any'],
            'files.chmod' => ['cell' => 'cell', 'service' => 'svc|null', 'paths' => 'any', 'mode' => 'any', 'recursive' => 'any'],
            'files.extract' => ['cell' => 'cell', 'service' => 'svc|null', 'archive' => 'any', 'target' => 'any', 'format' => 'any', 'limits' => 'any'],
            'files.compress' => ['cell' => 'cell', 'service' => 'svc|null', 'paths' => 'any', 'target' => 'any', 'format' => 'any'],
            'files.download.prepare' => ['cell' => 'cell', 'service' => 'svc|null', 'path' => 'any', 'maxBytes' => 'any'],
            'files.upload.prepare' => ['cell' => 'cell', 'service' => 'svc|null', 'dir' => 'any', 'name' => 'any', 'maxBytes' => 'any', 'overwrite' => 'any'],
            'terminal.open' => ['cell' => 'cell', 'service' => 'svc|null', 'cols' => 'any', 'rows' => 'any', 'maxMinutes' => 'any', 'idleMinutes' => 'any', 'record' => 'any', 'asRoot?' => 'bool'],
            'dbadmin.start' => $service + ['tool' => 'enum:phpmyadmin|adminer', 'sessionToken' => 'str', 'ttlSeconds' => 'int', 'idleSeconds' => 'int', 'readOnly' => 'bool', 'credentialRef' => 'str'],
            'dbadmin.stop' => $service,
            'edge.pages.set' => ['pages' => 'map', 'branding' => ['productName' => 'str', 'accent' => 'str|null', 'logoSvg' => 'str|null'], 'panelUrl' => 'str|null'],
            'ssh.user.set' => ['cell' => 'cell', 'service' => 'svc|null', 'login' => 'any', 'username' => 'any', 'publicKeys' => 'any', 'passwordHash' => 'str|null', 'shell' => 'any', 'enabled' => 'any'],
            'store.script.run' => ['cell' => 'cell', 'service' => 'svc|null', 'itemId' => 'any', 'version' => 'any', 'phase' => 'any', 'script' => 'any', 'scriptSha256' => 'any', 'env' => 'map', 'secretKeys' => 'list', 'timeoutSeconds' => 'any', 'prepare?' => 'any'],
            'store.script.start' => ['cell' => 'cell', 'service' => 'svc|null', 'itemId' => 'any', 'version' => 'any', 'phase' => 'any', 'script' => 'any', 'scriptSha256' => 'any', 'env' => 'map', 'secretKeys' => 'list', 'timeoutSeconds' => 'any', 'runId' => 'any', 'prepare?' => 'any'],
            'store.script.status' => ['cell' => 'cell', 'runId' => 'any', 'env' => 'map', 'secretKeys' => 'list'],
            'store.script.cancel' => ['cell' => 'cell', 'runId' => 'any'],
            'ssh.user.delete' => ['cell' => 'cell', 'login' => 'any'],
            'cron.set' => ['cell' => 'cell', 'jobs' => 'list'],
            'port.set' => $service + ['proto' => 'enum:tcp|udp', 'publicPort' => 'int', 'targetPort' => 'int', 'from?' => 'list'],
            'port.delete' => $service + ['proto' => 'enum:tcp|udp', 'publicPort' => 'int'],
            'port.list' => ['service?' => 'svc'],
            'cron.run' => ['cell' => 'cell', 'jobId' => 'str'],
            'ssh.gateway.set' => ['enabled' => 'any', 'port' => 'any', 'allowedKeyTypes' => 'any', 'rsaMinBits' => 'any', 'ftps' => 'any'],
        ];
    }

    /** Operations that need the second signature (`approval`) */
    public const APPROVAL = ['cell.purge', 'snapshot.delete', 'node.decommission', 'node.admit', 'host.keys.rotate', 'mail.purge', 'cell.purge_now', 'mail.purge_now'];

    /**
     * @param array<string, mixed> $args
     *
     * @return string|null why the arguments are invalid (`op.invalid`), null when they are fine
     */
    public static function violation(string $op, array $args): ?string
    {
        $table = self::table();

        return isset($table[$op]) ? self::object($table[$op], $args, $op) : "unknown op {$op}";
    }

    /** @param array<string, mixed> $schema @param array<mixed> $value */
    private static function object(array $schema, array $value, string $path): ?string
    {
        $keys = [];
        foreach ($schema as $key => $spec) {
            if ($key === '|null') {
                continue;
            }
            $optional = str_ends_with((string) $key, '?');
            $name = rtrim((string) $key, '?');
            $keys[] = $name;
            if (!array_key_exists($name, $value)) {
                if (!$optional) {
                    return "{$path}: missing field '{$name}'";
                }
                continue;
            }
            if (($why = self::value($spec, $value[$name], "{$path}.{$name}")) !== null) {
                return $why;
            }
        }
        $unknown = array_diff(array_keys($value), $keys);

        return $unknown === [] ? null : "{$path}: unknown field '".implode("', '", $unknown)."'";
    }

    private static function value(string|array $spec, mixed $value, string $path): ?string
    {
        $nullable = is_array($spec) ? ($spec['|null'] ?? false) : str_ends_with($spec, '|null');
        if ($value === null) {
            return $nullable ? null : "{$path}: must not be null";
        }
        if (is_array($spec)) {
            return is_array($value) && !array_is_list($value) || $value === [] ? self::object($spec, $value, $path) : "{$path}: must be an object";
        }
        $spec = preg_replace('/\|null$/', '', $spec);
        $ok = match (true) {
            $spec === 'cell' => is_string($value) && preg_match('/^c-[0-9a-hjkmnp-tv-z]{26}$/', $value) === 1,
            $spec === 'svc' => is_string($value) && preg_match('/^s-[0-9a-hjkmnp-tv-z]{26}$/', $value) === 1,
            $spec === 'build' => is_string($value) && preg_match('/^b-[0-9a-hjkmnp-tv-z]{26}$/', $value) === 1,
            $spec === 'label' => is_string($value) && preg_match('/^[A-Za-z0-9 ._-]{0,64}$/', $value) === 1,
            $spec === 'snap' => is_string($value) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/', $value) === 1,
            $spec === 'str' => is_string($value) && $value !== '',
            $spec === 'int' => is_int($value),
            $spec === 'num' => is_int($value) || is_float($value),
            $spec === 'any' => true,
            $spec === 'any' => true,
            $spec === 'bool' => is_bool($value),
            $spec === 'list' => is_array($value) && array_is_list($value),
            $spec === 'map' => $value instanceof \stdClass || is_array($value) && ($value === [] || !array_is_list($value)),
            str_starts_with($spec, 'enum:') => in_array($value, explode('|', substr($spec, 5)), true),
            default => false,
        };

        return $ok ? null : "{$path}: invalid value";
    }
}
