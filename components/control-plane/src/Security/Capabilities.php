<?php

declare(strict_types=1);

namespace App\Security;

/**
 * The ONE capability map: which role holds which capability (docs/architecture/control-plane.md).
 * Every `x-capability` of contracts/openapi.yaml must exist here (tests/Contract checks it).
 *
 * Letters: o operator, O owner, A admin, D developer, E editor, R readonly.
 */
final class Capabilities
{
    /** Not capabilities of a role: any signed-in user, no login (signature or one-time token), AI key */
    public const META = ['authenticated', 'public', 'ai-key', 'agent'];

    private const MATRIX = [
        'customer.create' => 'o',
        'customer.suspend' => 'o',
        'customer.delete' => 'o',
        'customer.notes.manage' => 'o',
        'customer.read' => 'oOA',
        'customer.update' => 'oOA',
        'customer.users.manage' => 'oOA',
        'serviceplan.read' => 'oOA',
        'serviceplan.manage' => 'o',
        'subscription.read' => 'oOADER',
        'subscription.create' => 'oOA',
        'subscription.update' => 'oOA',
        'subscription.members.manage' => 'oOA',
        'subscription.delete' => 'oO',
        'subscription.limits' => 'o',
        'subscription.suspend' => 'o',
        'subscription.security.manage' => 'oOA',
        'subscription.audit.read' => 'oOA',
        'project.read' => 'oOADER',
        'extension.read' => 'oOADER',
        'project.create' => 'oOA',
        'project.manage' => 'oOAD',
        'extension.manage' => 'oOAD',
        'project.delete' => 'oO',
        'project.move' => 'o',
        'service.read' => 'oOADER',
        'domain.read' => 'oOADER',
        'backup.read' => 'oOADER',
        'automation.read' => 'oOADER',
        'help.read' => 'oOADER',
        'help.create' => 'oOADER',
        'service.logs' => 'oOADE',
        'service.control' => 'oOADE',
        'service.deploy' => 'oOADE',
        'service.manage' => 'oOAD',
        'service.env.read' => 'oOAD',
        'service.env.write' => 'oOAD',
        'domain.manage' => 'oOAD',
        'backup.manage' => 'oOAD',
        'automation.manage' => 'oOAD',
        'approval.decide' => 'oOAD',
        'webhook.manage' => 'oOAD',
        'automation.platform' => 'o',
        'help.manage' => 'o',
        'ai.use' => 'oOADE',
        'ai.usage.read' => 'oOADE',
        'ai.keys.manage' => 'oOAD',
        'ai.consent' => 'oOA',
        'ai.manage' => 'o',
        'ai.assign' => 'o',
        'security.read' => 'oOAD',
        'security.manage' => 'oOAD',
        'security.rules.manage' => 'oOA',
        'security.exceptions.manage' => 'o',
        'security.quarantine' => 'o',
        'security.quarantine.release' => 'o',
        'security.evidence.read' => 'o',
        'support.access.manage' => 'oOA',
        'audit.manage' => 'o',
        'settings.read' => 'o',
        'settings.manage' => 'o',
        'software.read' => 'oOADE',
        'software.update' => 'oOAD',
        'software.policy.manage' => 'oOAD',
        'billing.read' => 'oOA',
        'billing.checkout' => 'OA',
        'billing.manage' => 'o',
        'support.impersonate' => 'o',
        'support.impersonate.act' => 'o',
        'integration.read' => 'o',
        'integration.manage' => 'o',
        'serviceaccount.read' => 'o',
        'serviceaccount.manage' => 'o',
        'system.read' => 'o',
        'metrics.system.read' => 'o', // operator monitoring: utilisation of the whole server by customer, subscription, project, environment, service
        'system.update' => 'o',
        'system.purge' => 'o', // "Endgültig löschen" without the grace period (ADR-0021 addendum); not held by Support/Technician/Read-only, see OperatorRoles
        'system.shell' => 'o', // break-glass system terminal (ADR-0027): root shell on the host; Administrator only, never tokens or service accounts, not Support/Technician/Read-only, see OperatorRoles
        'node.manage' => 'o',
        'dns.read' => 'oOADER',
        'certificate.read' => 'oOADER',
        'dns.manage' => 'oOAD',
        'certificate.manage' => 'oOAD',
        'dns.provider.read' => 'o',
        'dns.provider.manage' => 'o',
        'dns.template.manage' => 'o',
        'dns.tunnel.read' => 'oOAD',
        'dns.tunnel.manage' => 'o',
        'mail.read' => 'oOADER',
        'mail.manage' => 'oOAD',
        'mailserver.read' => 'o',
        'mailserver.manage' => 'o',
        'files.read' => 'oOADE',
        'files.write' => 'oOADE',
        'terminal.use' => 'oOAD',
        'database.admin' => 'oOAD',
        'ssh.read' => 'oOAD',
        'ssh.manage' => 'oOAD',
        'cron.read' => 'oOADE',
        'cron.manage' => 'oOAD',
        'package.read' => 'oOADE',
        'package.manage' => 'oOAD',
        'store.read' => 'o',
        'store.manage' => 'o',
        'storesource.read' => 'o',
        'storesource.manage' => 'o',
        'ingress.read' => 'o',
        'ingress.manage' => 'o',
        'waf.read' => 'oOADER',
        'waf.manage' => 'oOAD',
        'waf.system.read' => 'o',
        'waf.system.manage' => 'o',
        'ips.read' => 'o',
        'ips.manage' => 'o',
        'malware.read' => 'oOADE',
        'malware.scan' => 'oOAD',
        'malware.manage' => 'oOAD',
        'malware.quarantine.manage' => 'oOAD',
        'malware.system.read' => 'o',
        'malware.system.manage' => 'o',
        'wordpress.read' => 'oOADE',
        'wordpress.manage' => 'oOAD',
        'backuptarget.read' => 'o',
        'backuptarget.manage' => 'o',
        'monitor.read' => 'oOADER',
        'monitor.manage' => 'oOAD',
        'alert.read' => 'oOAD',
        'alert.manage' => 'oOAD',
        'monitor.system.manage' => 'o',
        'vulnerability.read' => 'oOAD',
        'vulnerability.manage' => 'oOAD',
        'vulnerability.accept' => 'o',
        'vulnerability.feed.read' => 'o',
        'vulnerability.feed.manage' => 'o',
        'security.ip.read' => 'o',
        'ssh.system.read' => 'o',
        'cron.system.read' => 'o',
        'php.system.read' => 'o',
        'php.system.manage' => 'o',
        'php.read' => 'oOADER',
        'php.manage' => 'oOAD',
        // ADR-0021: operator roles. `content.access` = customer content without a support grant (every use is recorded and visible to the customer)
        'content.access' => 'o',
        'operator.team.read' => 'o',
        'operator.team.manage' => 'o',
    ];

    /** A descriptive `x-capability` with several alternatives (`a | b (scope=…)`): checked per scope in code, not by the listener */
    public static function isScoped(string $capability): bool
    {
        return str_contains($capability, '|');
    }

    public static function exists(string $capability): bool
    {
        return isset(self::MATRIX[$capability]) || in_array($capability, self::META, true);
    }

    /** @return list<string> */
    public static function all(): array
    {
        return array_keys(self::MATRIX);
    }

    public static function granted(Role $role, string $capability): bool
    {
        return str_contains(self::MATRIX[$capability] ?? '', $role->letter());
    }

    /** @return list<string> */
    public static function forRole(Role $role): array
    {
        return array_values(array_filter(self::all(), static fn (string $c) => self::granted($role, $c)));
    }
}
