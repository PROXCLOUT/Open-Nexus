<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Api\Body;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\AlertRule;
use App\Entity\Monitor;
use App\Entity\Subscription;
use App\Entity\User;
use App\Entity\Webhook;
use App\Event\EventCatalog;
use App\Metrics\MetricQuery;
use App\Metrics\MetricScopes;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Alert rules: validation of the three condition kinds (`metric`, `event`, `monitor`), who owns a rule (a subscription, or the operators),
 * scope authorization (node scope: operators only; everything else: only what the user may see, foreign things answer 404), audit.
 */
final readonly class AlertRules
{
    public const METRICS = ['cpu', 'memory', 'disk', 'net_in', 'net_out', 'requests', 'latency_p95', 'errors'];
    public const SEVERITIES = ['info' => 1, 'warning' => 2, 'critical' => 3];
    private const CHANNELS = ['inbox', 'email', 'webhook', 'automation'];

    public function __construct(
        private EntityManagerInterface $em,
        private Access $access,
        private MetricScopes $scopes,
        private AlertTargets $targets,
        private Audit $audit,
    ) {
    }

    /** @throws ProblemException 404 alert_rule.not_found */
    public function find(string $id, string $capability): AlertRule
    {
        $rule = $this->em->find(AlertRule::class, $id);
        if ($rule === null || !$this->access->grants()->canSee($rule)) {
            throw ProblemException::notFound('alert_rule.not_found');
        }
        $this->access->require($rule, $capability);

        return $rule;
    }

    public function create(Body $body, User $user): AlertRule
    {
        [$condition, $subscription] = $this->condition($body->object('condition'), $body->optionalString('subscriptionId', 1, 26), $body->has('subscriptionId'));
        $rule = new AlertRule(
            $body->string('name', 1, 80),
            $condition,
            $this->severity($body->optionalString('severity')),
            $this->channels($body->optionalList('channels', 1, 10) ?? throw ProblemException::invalid('channels', 'required'), $subscription),
            $this->quietHours($body->optionalObject('quietHours')),
            $body->optionalInt('repeatMinutes', 5, 1440) ?? 60,
            $subscription?->customerId(),
            $subscription?->getId(),
            $body->optionalBool('enabled') ?? true,
        );
        $this->em->persist($rule);
        $this->em->flush();
        $this->audit->recordIds($user->getEmail(), 'alert.rule.created', $rule->getId(), ['name' => $rule->getName(), 'kind' => $condition['kind']], $rule->customerId() ?: null, $rule->subscriptionId());

        return $rule;
    }

    public function update(AlertRule $rule, Body $body, User $user): AlertRule
    {
        $condition = $rule->getCondition();
        if ($body->has('condition')) {
            // the owner cannot change: the new condition must be allowed for the rule's own subscription
            [$condition] = $this->condition($body->object('condition'), $rule->subscriptionId(), true);
        }
        $subscription = $rule->subscriptionId() === null ? null : $this->em->find(Subscription::class, $rule->subscriptionId());
        $rule->change(
            $body->optionalString('name', 1, 80) ?? $rule->getName(),
            $condition,
            $body->has('severity') ? $this->severity($body->optionalString('severity')) : $rule->getSeverity(),
            $body->has('channels') ? $this->channels($body->optionalList('channels', 1, 10) ?? [], $subscription) : $rule->getChannels(),
            $body->has('quietHours') ? $this->quietHours($body->optionalObject('quietHours')) : $rule->getQuietHours(),
            $body->optionalInt('repeatMinutes', 5, 1440) ?? $rule->getRepeatMinutes(),
            $body->optionalBool('enabled') ?? $rule->isEnabled(),
        );
        $this->em->flush();
        $this->audit->recordIds($user->getEmail(), 'alert.rule.updated', $rule->getId(), ['name' => $rule->getName(), 'fields' => implode(',', array_keys($body->all()))], $rule->customerId() ?: null, $rule->subscriptionId());

        return $rule;
    }

    public function delete(AlertRule $rule, User $user): void
    {
        $this->audit->recordIds($user->getEmail(), 'alert.rule.deleted', $rule->getId(), ['name' => $rule->getName()], $rule->customerId() ?: null, $rule->subscriptionId());
        $this->em->remove($rule); // open incidents stay
        $this->em->flush();
    }

    /**
     * @param array<string, mixed> $raw
     *
     * @return array{array<string, mixed>, ?Subscription} the condition in its stored form and the owning subscription (null: operators)
     */
    private function condition(array $raw, ?string $subscriptionId, bool $subscriptionGiven): array
    {
        $c = Body::of($raw);
        $kind = $c->string('kind', 1, 16);
        $owner = $subscriptionId === null ? null : $this->access->load(Subscription::class, $subscriptionId, 'alert.manage');
        $operator = $this->access->grants()->operator;

        $condition = match ($kind) {
            'metric' => $this->metricCondition($c, $owner, $subscriptionGiven, $operator),
            'event' => $this->eventCondition($c),
            'monitor' => $this->monitorCondition($c, $owner),
            default => throw ProblemException::invalid('condition.kind', 'one of: metric, event, monitor'),
        };
        [$condition, $derived] = $condition;
        $owner ??= $derived;
        if ($owner === null && !$operator) {
            throw ProblemException::invalid('subscriptionId', 'required');
        }
        $owner === null && $this->access->require(null, 'system.read'); // a platform rule is for operators

        return [$condition, $owner];
    }

    /** @return array{array<string, mixed>, ?Subscription} */
    private function metricCondition(Body $c, ?Subscription $owner, bool $subscriptionGiven, bool $operator): array
    {
        $scope = Body::of($c->object('scope'));
        $type = $scope->string('type', 1, 16);
        $id = $scope->string('id', 1, 26);
        in_array($type, ['node', 'subscription', 'project', 'environment', 'service'], true) || throw ProblemException::invalid('condition.scope.type', 'one of: node, subscription, project, environment, service');
        $this->scopes->resolve($type, $id); // the user's rights: node = operators (403), foreign = 404
        $metric = $c->string('metric', 1, 16);
        in_array($metric, self::METRICS, true) || throw ProblemException::invalid('condition.metric', 'one of: '.implode(', ', self::METRICS));
        MetricQuery::metrics($metric, $type); // 422 metrics.metric_unsupported
        $operatorName = $c->string('operator', 1, 4);
        in_array($operatorName, ['gt', 'lt'], true) || throw ProblemException::invalid('condition.operator', 'gt or lt');
        $threshold = $c->all()['threshold'] ?? null;
        (is_int($threshold) || is_float($threshold)) || throw ProblemException::invalid('condition.threshold', 'number');

        [$scopeSubscription] = $this->targets->owner($type, $id) ?? [null];
        $derived = $scopeSubscription === null ? null : $this->em->find(Subscription::class, $scopeSubscription);
        if ($owner !== null && $scopeSubscription !== $owner->getId()) {
            throw ProblemException::invalid('condition.scope', 'does not belong to the subscription');
        }

        return [[
            'kind' => 'metric', 'scope' => ['type' => $type, 'id' => $id], 'metric' => $metric, 'operator' => $operatorName,
            'threshold' => $threshold + 0, 'forSeconds' => $c->optionalInt('forSeconds', 60, 86400) ?? 300,
        ], $derived];
    }

    /** @return array{array<string, mixed>, ?Subscription} */
    private function eventCondition(Body $c): array
    {
        $key = $c->string('eventKey', 1, 80);
        preg_match('/^[a-z_.*]{1,80}$/', $key) === 1 || throw ProblemException::invalid('condition.eventKey', 'pattern [a-z_.*]');
        if (!str_contains($key, '*') && !EventCatalog::has($key)) {
            throw ProblemException::invalid('condition.eventKey', 'unknown event');
        }
        $severity = $c->optionalString('minSeverity', 1, 16) ?? 'info';
        isset(self::SEVERITIES[$severity]) || throw ProblemException::invalid('condition.minSeverity', 'one of: info, warning, critical');

        return [['kind' => 'event', 'eventKey' => $key, 'minSeverity' => $severity, 'count' => $c->optionalInt('count', 1, 100000) ?? 1, 'withinSeconds' => $c->int('withinSeconds', 60, 86400)], null];
    }

    /** @return array{array<string, mixed>, ?Subscription} */
    private function monitorCondition(Body $c, ?Subscription $owner): array
    {
        $monitor = $this->access->load(Monitor::class, $c->string('monitorId', 1, 26), 'monitor.read');
        if ($owner !== null && $monitor->subscriptionId() !== $owner->getId()) {
            throw ProblemException::invalid('condition.monitorId', 'does not belong to the subscription');
        }
        $derived = $monitor->subscriptionId() === null ? null : $this->em->find(Subscription::class, $monitor->subscriptionId());

        return [['kind' => 'monitor', 'monitorId' => $monitor->getId()], $derived];
    }

    private function severity(?string $severity): string
    {
        $severity ??= 'warning';

        return isset(self::SEVERITIES[$severity]) ? $severity : throw ProblemException::invalid('severity', 'one of: info, warning, critical');
    }

    /**
     * @param list<mixed> $raw
     *
     * @return list<array{type: string, target: string|null}>
     */
    private function channels(array $raw, ?Subscription $owner): array
    {
        $channels = [];
        foreach ($raw as $i => $item) {
            is_array($item) && !array_is_list($item) || throw ProblemException::invalid("channels[{$i}]", 'object');
            $c = Body::of($item);
            $type = $c->string('type', 1, 16);
            in_array($type, self::CHANNELS, true) || throw ProblemException::invalid("channels[{$i}].type", 'one of: '.implode(', ', self::CHANNELS));
            $target = $c->optionalString('target', 1, 255);
            if ($type === 'webhook') {
                $webhook = $target === null ? null : $this->em->find(Webhook::class, $target);
                $webhook !== null && ($webhook->getSubscriptionId() === null ? $owner === null : $webhook->getSubscriptionId() === $owner?->getId())
                    || throw ProblemException::invalid("channels[{$i}].target", 'an existing webhook of the same owner');
            }
            if ($type === 'email' && $target !== null && filter_var($target, FILTER_VALIDATE_EMAIL) === false) {
                throw ProblemException::invalid("channels[{$i}].target", 'e-mail address');
            }
            $channels[] = ['type' => $type, 'target' => $type === 'inbox' ? null : $target];
        }

        return $channels;
    }

    /**
     * @param array<string, mixed>|null $raw
     *
     * @return array<string, mixed>|null
     */
    private function quietHours(?array $raw): ?array
    {
        if ($raw === null) {
            return null;
        }
        $q = Body::of($raw);
        $time = static fn (string $key): string => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v = $q->string($key, 5, 5)) === 1 ? $v : throw ProblemException::invalid("quietHours.{$key}", 'HH:MM');
        $zone = $q->optionalString('timezone', 1, 64) ?? 'UTC';
        in_array($zone, \DateTimeZone::listIdentifiers(), true) || throw ProblemException::invalid('quietHours.timezone', 'time zone');
        $days = $q->optionalList('days', 0, 7) ?? [];
        foreach ($days as $day) {
            is_int($day) && $day >= 1 && $day <= 7 || throw ProblemException::invalid('quietHours.days', 'integers 1-7');
        }

        return ['enabled' => $q->optionalBool('enabled') ?? true, 'timezone' => $zone, 'from' => $time('from'), 'to' => $time('to'), 'days' => array_values(array_unique($days)), 'allowCritical' => $q->optionalBool('allowCritical') ?? true];
    }
}
