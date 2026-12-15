<?php

declare(strict_types=1);

namespace App\Event;

/**
 * The event catalog of contracts/events.md: key => severity, audiences (empty = event only, no notification), UI link.
 * Link placeholders `{subscriptionId}` etc. are filled from the event ids. A new event = a new line here,
 * translations in all four languages and a test (tests/Event/EventCatalogTest).
 */
final class EventCatalog
{
    private const OP = ['operator'];
    private const CUSTOMER = ['customer'];
    private const DEVELOPER = ['developer'];
    private const ALL = ['customer', 'developer', 'operator'];

    /** @var array<string, array{string, list<string>, string|null}> */
    private const EVENTS = [
        'update.available' => ['info', self::OP, '/system/updates'],
        'update.security_available' => ['critical', self::OP, '/system/updates'],
        'update.applied' => ['info', self::OP, '/system/updates'],
        'update.failed' => ['critical', self::OP, '/system/updates'],
        'update.feed_invalid' => ['warning', self::OP, '/system/updates'],
        'update.auto_scheduled' => ['info', self::OP, '/system/updates'],
        'maintenance.scheduled' => ['info', self::CUSTOMER, '/subscriptions/{subscriptionId}'],
        'cell.drift' => ['warning', self::OP, '/system/cells'],
        'node.joined' => ['info', self::OP, '/system/nodes'],
        'node.offline' => ['critical', self::OP, '/system/nodes'],
        'node.recovered' => ['info', self::OP, '/system/nodes'],
        'node.admitted' => ['info', self::OP, '/system/nodes/{nodeId}'],
        'node.revoked' => ['warning', self::OP, '/system/nodes/{nodeId}'],
        'node.pin_mismatch' => ['critical', self::OP, '/system/nodes/{nodeId}'],
        'node.join_proof_failed' => ['warning', self::OP, '/system/nodes/{nodeId}'],
        'node.rekeyed' => ['warning', self::OP, '/system/nodes/{nodeId}'],
        'ai.provider_unreachable' => ['warning', self::OP, '/system/ai'],
        'customer.suspended' => ['warning', self::CUSTOMER, null],
        'customer.resumed' => ['info', self::CUSTOMER, null],
        'subscription.created' => ['info', [], '/subscriptions/{subscriptionId}'],
        'subscription.suspended' => ['warning', self::CUSTOMER, '/subscriptions/{subscriptionId}'],
        'subscription.resumed' => ['info', [], '/subscriptions/{subscriptionId}'],
        'subscription.deleted' => ['info', [], null],
        'subscription.quota_exceeded' => ['warning', self::ALL, '/subscriptions/{subscriptionId}'],
        'subscription.ai_quota_warning' => ['warning', ['customer', 'developer'], '/subscriptions/{subscriptionId}'],
        'subscription.ai_quota_exceeded' => ['critical', self::ALL, '/subscriptions/{subscriptionId}'],
        'service.health_failed' => ['warning', ['customer', 'developer'], '/services/{serviceId}'],
        'service.health_recovered' => ['info', [], '/services/{serviceId}'],
        'service.deployed' => ['info', self::DEVELOPER, '/services/{serviceId}'],
        'service.deploy_failed' => ['warning', self::DEVELOPER, '/services/{serviceId}'],
        'stack.deployed' => ['info', [], '/stacks/{stackId}'], // ADR-0030: operator stacks, nothing of a customer
        'stack.deploy_failed' => ['warning', self::OP, '/stacks/{stackId}'],
        'stack.approval_missing' => ['warning', self::OP, '/stacks/{stackId}'],
        'stack.host_key_mismatch' => ['critical', self::OP, '/stacks/{stackId}'],
        'service.image_updated' => ['info', self::CUSTOMER, '/services/{serviceId}'],
        'image.approval_missing' => ['warning', self::OP, '/system/store-items'],
        'image.pulled' => ['info', self::OP, '/services/{serviceId}'],
        'domain.verified' => ['info', self::CUSTOMER, '/domains/{domainId}'],
        'domain.renamed' => ['info', self::CUSTOMER, '/domains/{domainId}'],
        'domain.verification_failed' => ['warning', self::CUSTOMER, '/domains/{domainId}'],
        'domain.certificate_failed' => ['warning', ['customer', 'developer'], '/domains/{domainId}'],
        'domain.temporary_issued' => ['info', [], '/services/{serviceId}'],
        'domain.temporary_expiring' => ['warning', ['customer', 'developer'], '/services/{serviceId}'],
        'domain.temporary_expired' => ['info', ['customer', 'developer'], '/services/{serviceId}'],
        'server_domain.connected' => ['info', self::OP, '/system/nodes/{nodeId}'],
        'server_domain.disconnected' => ['info', [], '/system/nodes/{nodeId}'],
        'server_domain.unhealthy' => ['warning', self::OP, '/system/nodes/{nodeId}'],
        'backup.created' => ['info', [], '/subscriptions/{subscriptionId}'],
        'backup.failed' => ['critical', self::ALL, '/subscriptions/{subscriptionId}'],
        'backup.restore_test_failed' => ['critical', self::ALL, '/subscriptions/{subscriptionId}'],
        'backup.restore_tested' => ['info', [], '/subscriptions/{subscriptionId}'],
        'help.request_created' => ['info', self::OP, '/help'],
        'help.request_updated' => ['info', self::CUSTOMER, '/help'],
        'automation.run_failed' => ['warning', self::ALL, '/automations/{automationId}/runs/{runId}'],
        'automation.message' => ['info', self::ALL, '/automations/{automationId}/runs/{runId}'],
        'approval.requested' => ['info', self::ALL, '/approvals'],
        'capacity.warning' => ['warning', self::OP, '/system/nodes/{nodeId}'],
        'capacity.critical' => ['critical', self::OP, '/system/nodes/{nodeId}'],
        'support.impersonation_requested' => ['warning', self::CUSTOMER, '/subscriptions/{subscriptionId}/security'],
        'support.impersonation_started' => ['warning', ['customer', 'operator'], '/subscriptions/{subscriptionId}/security'],
        'support.impersonation_ended' => ['info', ['customer', 'operator'], '/subscriptions/{subscriptionId}/security'],
        'integration.delivery_received' => ['info', [], '/system/integrations/{integrationId}/deliveries'],
        'integration.delivery_rejected' => ['warning', self::OP, '/system/integrations/{integrationId}/deliveries'],
        'integration.action_failed' => ['warning', self::OP, '/system/integrations/{integrationId}'],
        'integration.disabled_after_failures' => ['critical', self::OP, '/system/integrations/{integrationId}'],
        'service_account.token_created' => ['info', self::OP, '/system/service-accounts/{serviceAccountId}'],
        'service_account.token_revoked' => ['info', self::OP, '/system/service-accounts/{serviceAccountId}'],
        'service_account.token_expiring' => ['warning', self::OP, '/system/service-accounts/{serviceAccountId}'],
        'metrics.threshold_exceeded' => ['warning', [], null],
        'update.postponed' => ['info', self::OP, '/system/updates'],
        'project.created' => ['info', [], '/projects/{projectId}'],
        'project.pending_deletion' => ['warning', self::CUSTOMER, '/projects/{projectId}'],
        'project.purged' => ['info', [], null],
        'project.moved' => ['info', [], '/projects/{projectId}'],
        'environment.created' => ['info', [], '/projects/{projectId}'],
        'environment.promoted' => ['info', self::DEVELOPER, '/projects/{projectId}'],
        'environment.pending_deletion' => ['warning', ['customer', 'developer'], '/projects/{projectId}'],
        'service.deploy_rolled_back' => ['warning', ['customer', 'developer'], '/services/{serviceId}'],
        'backup.crash_consistent' => ['info', self::DEVELOPER, '/backups'],
        'finding.created' => ['warning', self::OP, '/security/findings/{findingId}'],
        'finding.resolved' => ['info', self::OP, '/security/findings/{findingId}'],
        'finding.overdue' => ['warning', self::OP, '/security/findings/{findingId}'],
        'policy.violation' => ['warning', self::DEVELOPER, '/services/{serviceId}'],
        'policy.exception_created' => ['warning', ['operator', 'customer'], '/system/policy-exceptions'],
        'policy.exception_expired' => ['info', self::OP, '/system/policy-exceptions'],
        'quarantine.started' => ['critical', self::ALL, '/security/quarantines/{quarantineId}'],
        'quarantine.release_requested' => ['warning', self::OP, '/security/quarantines/{quarantineId}'],
        'quarantine.released' => ['info', self::ALL, '/security/quarantines/{quarantineId}'],
        'session.revoked' => ['info', [], '/me/sessions'],
        'login.suspicious' => ['warning', [], '/me/login-history'],
        'mfa.enabled' => ['info', [], '/me/security'],
        'mfa.disabled' => ['warning', [], '/me/security'],
        'passkey.registered' => ['info', [], '/me/security'],
        'support_access.granted' => ['warning', self::CUSTOMER, '/subscriptions/{subscriptionId}/security'],
        'support_access.used' => ['info', self::CUSTOMER, '/subscriptions/{subscriptionId}/security'],
        'operator.content_access' => ['info', self::CUSTOMER, '/subscriptions/{subscriptionId}/security'],
        'support_access.expired' => ['info', self::CUSTOMER, '/subscriptions/{subscriptionId}/security'],
        'support_access.revoked' => ['info', self::CUSTOMER, '/subscriptions/{subscriptionId}/security'],
        'audit.chain_broken' => ['critical', self::OP, '/system/audit'],
        'audit.export_failed' => ['warning', self::OP, '/system/audit'],
        'node.baseline_failed' => ['critical', self::OP, '/system/nodes'],
        'node.quarantined' => ['critical', self::OP, '/system/nodes'],
        'destructive.rate_limited' => ['critical', self::OP, '/system/nodes'],
        'approval.denied' => ['critical', self::OP, '/system/audit'],
        'extension.update_available' => ['info', self::DEVELOPER, '/projects/{projectId}/extensions'],
        'extension.security_advisory' => ['critical', self::DEVELOPER, '/projects/{projectId}/extensions'],
        'extension.revoked' => ['critical', ['developer', 'operator'], '/projects/{projectId}/extensions'],
        'extension.removed' => ['info', self::DEVELOPER, '/projects/{projectId}/extensions'],
        'software.update_available' => ['info', ['customer', 'developer'], '/software'],
        'software.security_update_available' => ['warning', self::ALL, '/software'],
        'software.update_auto_scheduled' => ['info', ['customer', 'developer'], '/services/{serviceId}'],
        'software.update_applied' => ['info', ['customer', 'developer'], '/services/{serviceId}'],
        'software.update_failed' => ['warning', self::ALL, '/services/{serviceId}'],
        'software.eol_approaching' => ['warning', ['customer', 'developer'], '/software'],
        'software.eol_reached' => ['critical', self::ALL, '/software'],
        'php.vulnerable_version' => ['critical', self::ALL, '/services/{serviceId}'],
        'php.upgraded' => ['info', ['customer', 'developer'], '/services/{serviceId}'],
        'php.upgrade_failed' => ['warning', self::ALL, '/services/{serviceId}'],
        'billing.payment_succeeded' => ['info', [], '/customers/{customerId}/billing'],
        'billing.payment_failed' => ['warning', ['customer', 'operator'], '/customers/{customerId}/billing'],
        'billing.past_due' => ['warning', ['customer', 'operator'], '/customers/{customerId}/billing'],
        'billing.grace_ending' => ['critical', ['customer', 'operator'], '/customers/{customerId}/billing'],
        'billing.suspended_for_nonpayment' => ['critical', ['customer', 'operator'], '/subscriptions/{subscriptionId}'],
        'billing.resumed' => ['info', ['customer', 'operator'], '/subscriptions/{subscriptionId}'],
        'billing.subscription_canceled' => ['info', ['customer', 'operator'], '/customers/{customerId}/billing'],
        'billing.reconciliation_mismatch' => ['warning', self::OP, '/customers/{customerId}/billing'],
        'settings.changed' => ['info', [], '/system/settings'],
        'bulk.finished' => ['info', [], '/bulk/operations/{bulkId}'],
        'bulk.partially_failed' => ['warning', [], '/bulk/operations/{bulkId}'],
        'dns.zone_created' => ['info', [], null],
        'dns.zone_deleted' => ['info', [], null],
        'dns.delegation_mismatch' => ['warning', ['customer', 'developer'], null],
        'dns.dnssec_ds_missing' => ['warning', ['customer'], null],
        'dns.sync_lag' => ['warning', ['operator'], null],
        'dns.sync_failed' => ['critical', ['operator'], null],
        'dns.provider_error' => ['warning', ['operator'], null],
        'certificate.issued' => ['info', [], null],
        'certificate.renewed' => ['info', [], null],
        'certificate.issue_failed' => ['warning', ['customer', 'developer'], null],
        'certificate.expiring' => ['warning', ['customer', 'developer'], null],
        'certificate.expired' => ['critical', ['operator', 'customer', 'developer'], null],
        'mail.server_offline' => ['critical', ['operator'], null],
        'mail.rdns_mismatch' => ['warning', ['operator'], null],
        'mail.queue_growing' => ['warning', ['operator'], null],
        'mail.replication_lag' => ['warning', ['operator'], null],
        'mail.replication_failed' => ['critical', ['operator'], null],
        'mail.domain_enabled' => ['info', [], null],
        'mail.deliverability_degraded' => ['warning', ['operator', 'customer', 'developer'], null],
        'mail.blacklisted' => ['critical', ['operator', 'customer'], null],
        'mail.dkim_rotated' => ['info', [], null],
        'mail.mailbox_over_quota' => ['warning', ['customer'], null],
        'mail.mailbox_sending_blocked' => ['critical', ['operator', 'customer'], null],
        'package.install_failed' => ['warning', ['developer'], null],
        'package.vulnerability_found' => ['warning', ['customer', 'developer'], null],
        'store.item.published' => ['info', self::OP, '/system/store/items'],
        'store.item.disabled' => ['info', self::OP, '/system/store/items'],
        'store.item.deleted' => ['info', self::OP, '/system/store/items'],
        'store.script.run_failed' => ['warning', ['operator', 'developer'], '/projects/{projectId}/extensions'],
        'store.source_unreachable' => ['warning', ['operator'], null],
        'ingress.tunnel_down' => ['critical', ['operator'], null],
        'ingress.tunnel_recovered' => ['info', ['operator'], null],
        'platform_cell.updated' => ['info', ['operator'], null],
        'files.saved' => ['info', [], null],
        'terminal.session_started' => ['info', [], null],
        'terminal.session_ended' => ['info', [], null],
        'ssh.key_added' => ['info', ['customer'], null],
        'ssh.key_removed' => ['info', ['customer'], null],
        'cron.job_failed' => ['warning', ['customer', 'developer'], '/environments/{environmentId}/cron'],
        'waf.attack_spike' => ['warning', ['operator', 'customer', 'developer'], null],
        'waf.rules_invalid' => ['warning', ['operator'], null],
        'intrusion.ban_spike' => ['warning', ['operator'], null],
        'intrusion.engine_unhealthy' => ['critical', ['operator'], null],
        'malware.found' => ['critical', ['operator', 'customer', 'developer'], null],
        'malware.scan_failed' => ['warning', ['operator', 'customer', 'developer'], null],
        'malware.signatures_outdated' => ['warning', ['operator'], null],
        'malware.report_exported' => ['info', [], null],
        'wordpress.update_available' => ['info', ['customer', 'developer'], '/environments/{environmentId}/wordpress'],
        'wordpress.vulnerable_plugin' => ['warning', ['customer', 'developer'], '/vulnerabilities/{cveId}'],
        'wordpress.updated' => ['info', ['customer', 'developer'], '/environments/{environmentId}/wordpress'],
        'wordpress.update_failed' => ['warning', ['customer', 'developer'], '/environments/{environmentId}/wordpress'],
        'backup.policy_failed' => ['critical', ['operator', 'customer', 'developer'], null],
        'backup_target.unreachable' => ['critical', ['operator'], null],
        'backup_target.can_delete_warning' => ['warning', ['operator'], null],
        'backup.restore_test_overdue' => ['warning', ['operator', 'developer'], null],
        'monitor.down' => ['critical', ['operator', 'customer', 'developer'], null],
        'monitor.up' => ['info', [], null],
        'monitor.tls_expiring' => ['warning', ['customer', 'developer'], null],
        'monitor.location_silent' => ['warning', ['operator'], null],
        'alert.fired' => ['info', [], null],
        'alert.resolved' => ['info', [], null],
        'vulnerability.new_critical' => ['critical', ['operator', 'customer', 'developer'], null],
        'vulnerability.kev_affected' => ['critical', ['operator', 'customer', 'developer'], null],
        'vulnerability.digest' => ['info', [], null],
        'vulnerability.feed_failed' => ['warning', ['operator'], null],
        'vulnerability.risk_accepted' => ['warning', ['operator', 'customer'], null],
        'security.anomaly_detected' => ['warning', ['operator', 'customer'], null],
        'security.situation_report_ready' => ['info', ['operator'], null],
    ];

    /** `integration.<integrationKey>.<routeKey>`: the events of inbound routes (ADR-0013) are defined by the operator, not listed here (event only, no notification) */
    public static function isIntegrationRoute(string $key): bool
    {
        return !isset(self::EVENTS[$key]) && preg_match('/^integration\.[a-z][a-z0-9_]{1,30}\.[a-z][a-z0-9_]{1,30}$/', $key) === 1;
    }

    public static function has(string $key): bool
    {
        return isset(self::EVENTS[$key]) || self::isIntegrationRoute($key);
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::EVENTS);
    }

    public static function severity(string $key): string
    {
        return self::EVENTS[$key][0] ?? 'info';
    }

    /** @return list<string> */
    public static function audiences(string $key): array
    {
        return self::EVENTS[$key][1] ?? [];
    }

    /** @param array<string, string> $ids */
    public static function link(string $key, array $ids): ?string
    {
        $link = self::EVENTS[$key][2] ?? null;

        return $link === null ? null : strtr($link, array_combine(array_map(static fn (string $k) => '{'.$k.'}', array_keys($ids)), $ids));
    }
}
