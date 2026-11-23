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
        'ai.provider_unreachable' => ['warning', self::OP, '/system/ai'],
        'customer.suspended' => ['warning', self::CUSTOMER, null],
        'customer.resumed' => ['info', self::CUSTOMER, null],
        'subscription.created' => ['info', [], '/subscriptions/{subscriptionId}'],
        'subscription.suspended' => ['warning', self::CUSTOMER, '/subscriptions/{subscriptionId}'],
        'subscription.resumed' => ['info', [], '/subscriptions/{subscriptionId}'],
        'subscription.deleted' => ['info', [], null],
        'subscription.moved' => ['info', [], '/subscriptions/{subscriptionId}'],
        'subscription.quota_exceeded' => ['warning', self::ALL, '/subscriptions/{subscriptionId}'],
        'subscription.ai_quota_warning' => ['warning', ['customer', 'developer'], '/subscriptions/{subscriptionId}'],
        'subscription.ai_quota_exceeded' => ['critical', self::ALL, '/subscriptions/{subscriptionId}'],
        'service.health_failed' => ['warning', ['customer', 'developer'], '/services/{serviceId}'],
        'service.health_recovered' => ['info', [], '/services/{serviceId}'],
        'service.deployed' => ['info', self::DEVELOPER, '/services/{serviceId}'],
        'service.deploy_failed' => ['warning', self::DEVELOPER, '/services/{serviceId}'],
        'domain.verified' => ['info', self::CUSTOMER, '/domains/{domainId}'],
        'domain.verification_failed' => ['warning', self::CUSTOMER, '/domains/{domainId}'],
        'domain.certificate_failed' => ['warning', ['customer', 'developer'], '/domains/{domainId}'],
        'backup.created' => ['info', [], '/subscriptions/{subscriptionId}'],
        'backup.failed' => ['critical', self::ALL, '/subscriptions/{subscriptionId}'],
        'backup.restore_test_failed' => ['critical', self::ALL, '/subscriptions/{subscriptionId}'],
        'backup.restore_tested' => ['info', [], '/subscriptions/{subscriptionId}'],
        'help.request_created' => ['info', self::OP, '/help'],
        'help.request_updated' => ['info', self::CUSTOMER, '/help'],
        'automation.run_failed' => ['warning', self::ALL, '/automations/{automationId}/runs/{runId}'],
        'approval.requested' => ['info', self::ALL, '/approvals'],
    ];

    public static function has(string $key): bool
    {
        return isset(self::EVENTS[$key]);
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::EVENTS);
    }

    public static function severity(string $key): string
    {
        return self::EVENTS[$key][0];
    }

    /** @return list<string> */
    public static function audiences(string $key): array
    {
        return self::EVENTS[$key][1];
    }

    /** @param array<string, string> $ids */
    public static function link(string $key, array $ids): ?string
    {
        $link = self::EVENTS[$key][2];

        return $link === null ? null : strtr($link, array_combine(array_map(static fn (string $k) => '{'.$k.'}', array_keys($ids)), $ids));
    }
}
