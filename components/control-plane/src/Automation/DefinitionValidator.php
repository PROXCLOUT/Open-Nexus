<?php

declare(strict_types=1);

namespace App\Automation;

use App\Api\ProblemException;
use App\Entity\Integration;
use App\Entity\IntegrationAction;
use App\Entity\IntegrationRoute;
use App\Event\EventCatalog;
use App\Integration\ExternalRefs;
use App\Hosting\Cron\CronSchedule;
use App\Notification\Delivery\UnsafeWebhookUrl;
use App\Notification\Delivery\UrlGuard;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Checks and normalizes an `AutomationDefinition` (contracts/openapi.yaml). Unknown fields are dropped, so a definition holds exactly what the engine reads.
 * Errors are `422 automation.invalid` with `params.stepId` (empty for the automation itself or its trigger) and `params.reason`.
 */
final readonly class DefinitionValidator
{
    private const SEVERITIES = ['info', 'warning', 'critical'];

    public function __construct(private UrlGuard $guard, private EntityManagerInterface $em)
    {
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{name: string, description: ?string, enabled: bool, trigger: array<string, mixed>, steps: list<array<string, mixed>>}
     *
     * @throws ProblemException
     */
    public function validate(array $body, bool $platform): array
    {
        $name = $body['name'] ?? null;
        is_string($name) && mb_strlen(trim($name)) >= 2 && mb_strlen($name) <= 120 || self::bad('', 'name_invalid');
        $description = $body['description'] ?? null;
        $description === null || is_string($description) && mb_strlen($description) <= 1000 || self::bad('', 'description_invalid');
        is_bool($body['enabled'] ?? null) || self::bad('', 'enabled_invalid');
        $steps = $body['steps'] ?? null;
        is_array($steps) && array_is_list($steps) && $steps !== [] && count($steps) <= Catalog::MAX_STEPS || self::bad('', 'steps_count');

        $ids = [];
        foreach ($steps as $s) {
            is_array($s) && is_string($s['id'] ?? null) && preg_match('/^[a-z][a-z0-9_]{0,31}$/', $s['id']) === 1 || self::bad('', 'step_id_invalid');
            isset($ids[$s['id']]) && self::bad($s['id'], 'step_id_duplicate');
            $ids[$s['id']] = count($ids);
        }
        $out = [];
        foreach ($steps as $s) {
            $out[] = $this->step($s, $ids, $platform, $steps);
        }

        return [
            'name' => trim($name),
            'description' => $description === null || trim($description) === '' ? null : trim($description),
            'enabled' => $body['enabled'],
            'trigger' => $this->trigger($body['trigger'] ?? null),
            'steps' => $out,
        ];
    }

    /** @return array<string, mixed> */
    private function trigger(mixed $t): array
    {
        is_array($t) && is_string($t['type'] ?? null) || self::bad('', 'trigger_invalid');

        return match ($t['type']) {
            'event' => $this->eventTrigger($t),
            'webhook' => ['type' => 'webhook'],
            'schedule' => $this->scheduleTrigger($t),
            'integration_route' => $this->routeTrigger($t),
            default => self::bad('', 'trigger_unsupported'),
        };
    }

    /**
     * @param array<string, mixed> $t
     *
     * @return array<string, mixed>
     */
    private function eventTrigger(array $t): array
    {
        $pattern = $t['pattern'] ?? null;
        is_string($pattern) && preg_match('/^(\*|[a-z][a-z0-9_]*(\.[a-z0-9_]+)*(\.\*)?)$/', $pattern) === 1 || self::bad('', 'pattern_invalid');
        str_contains($pattern, '*') || EventCatalog::has($pattern) || self::bad('', 'event_unknown');
        $filter = $t['filter'] ?? [];
        is_array($filter) && count($filter) <= 10 || self::bad('', 'filter_invalid');
        foreach ($filter as $k => $v) {
            is_string($k) && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,40}$/', $k) === 1 && is_scalar($v) || self::bad('', 'filter_invalid');
        }

        return ['type' => 'event', 'pattern' => $pattern] + ($filter === [] ? [] : ['filter' => $filter]);
    }

    /**
     * @param array<string, mixed> $t
     *
     * @return array<string, mixed>
     */
    private function routeTrigger(array $t): array
    {
        foreach (['integrationKey', 'routeKey'] as $field) {
            is_string($t[$field] ?? null) && preg_match('/^[a-z][a-z0-9_]{1,30}$/', $t[$field]) === 1 || self::bad('', 'trigger_invalid');
        }
        $integration = $this->em->getRepository(Integration::class)->findOneBy(['key' => $t['integrationKey']]) ?? self::bad('', 'integration_unknown');
        $this->em->getRepository(IntegrationRoute::class)->findOneBy(['integrationId' => $integration->id, 'key' => $t['routeKey']]) ?? self::bad('', 'route_unknown');
        $filter = $t['filter'] ?? [];
        is_array($filter) && count($filter) <= 10 || self::bad('', 'filter_invalid');
        foreach ($filter as $k => $v) {
            is_string($k) && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,40}$/', $k) === 1 && is_scalar($v) || self::bad('', 'filter_invalid');
        }

        return ['type' => 'integration_route', 'integrationKey' => $t['integrationKey'], 'routeKey' => $t['routeKey']] + ($filter === [] ? [] : ['filter' => $filter]);
    }

    /**
     * Step `integration_action`: an action of an integration (contracts/integrations.md, section 8). An action that writes needs an approved `approval` step
     * before it, unless an operator marked it safe. Integrations are operator business: only platform automations may use the step.
     *
     * @param array<string, mixed>       $c
     * @param list<array<string, mixed>> $all
     *
     * @return array<string, mixed>
     */
    private function integrationAction(string $id, array $c, bool $platform, int $position, array $all): array
    {
        $platform || self::bad($id, 'integration_platform_only');
        is_string($c['integrationKey'] ?? null) && is_string($c['actionKey'] ?? null) || self::bad($id, 'config_invalid');
        $integration = $this->em->getRepository(Integration::class)->findOneBy(['key' => $c['integrationKey']]) ?? self::bad($id, 'integration_unknown');
        $action = $this->em->getRepository(IntegrationAction::class)->findOneBy(['integrationId' => $integration->id, 'key' => $c['actionKey']]) ?? self::bad($id, 'action_unknown');
        $input = $c['input'] ?? [];
        is_array($input) && strlen((string) json_encode($input)) <= 20000 || self::bad($id, 'config_invalid');
        if (($action->def['sideEffects'] ?? 'write') === 'write' && !($action->def['safeForAutomations'] ?? false)) {
            $approved = false;
            foreach (array_slice($all, 0, $position) as $before) {
                $approved = $approved || ($before['type'] ?? '') === 'approval';
            }
            $approved || self::bad($id, 'write_action_needs_approval');
        }

        return ['integrationKey' => $c['integrationKey'], 'actionKey' => $c['actionKey']] + ($input === [] ? [] : ['input' => $input]);
    }

    /**
     * @param array<string, mixed> $c
     *
     * @return array<string, mixed>
     */
    private function lookupRef(string $id, array $c, bool $platform): array
    {
        $platform || self::bad($id, 'integration_platform_only');
        is_string($c['integrationKey'] ?? null) && is_string($c['externalId'] ?? null) && $c['externalId'] !== '' && strlen($c['externalId']) <= 200 || self::bad($id, 'config_invalid');
        $this->em->getRepository(Integration::class)->findOneBy(['key' => $c['integrationKey']]) ?? self::bad($id, 'integration_unknown');
        $type = $c['resourceType'] ?? null;
        $type === null || in_array($type, ExternalRefs::TYPES, true) || self::bad($id, 'config_invalid');

        return ['integrationKey' => $c['integrationKey'], 'externalId' => $c['externalId']] + ($type === null ? [] : ['resourceType' => $type]);
    }

    /**
     * @param array<string, mixed> $t
     *
     * @return array<string, mixed>
     */
    private function scheduleTrigger(array $t): array
    {
        $cron = $t['cron'] ?? null;
        $tz = $t['timezone'] ?? null;
        is_string($cron) && is_string($tz) || self::bad('', 'schedule_invalid');
        in_array($tz, \DateTimeZone::listIdentifiers(), true) || self::bad('', 'timezone_invalid');
        try {
            CronSchedule::parse($cron);
        } catch (ProblemException $e) {
            self::bad('', $e->errorCode === 'cron.interval_too_short' ? 'schedule_too_frequent' : 'schedule_invalid');
        }

        return ['type' => 'schedule', 'cron' => preg_replace('/\s+/', ' ', trim($cron)), 'timezone' => $tz];
    }

    /**
     * @param array<string, mixed> $s
     * @param array<string, int>   $ids step id => position
     * @param list<array<string, mixed>> $all all steps in order (for rules that look at earlier steps)
     *
     * @return array<string, mixed>
     */
    private function step(array $s, array $ids, bool $platform, array $all): array
    {
        $id = $s['id'];
        $type = $s['type'] ?? null;
        is_string($type) && in_array($type, Catalog::STEP_TYPES, true) || self::bad($id, 'step_type_unsupported');
        $name = $s['name'] ?? null;
        $name === null || is_string($name) && mb_strlen($name) <= 120 || self::bad($id, 'name_invalid');
        $onError = $s['onError'] ?? 'stop';
        in_array($onError, ['stop', 'continue'], true) || self::bad($id, 'on_error_invalid');
        $c = $s['config'] ?? null;
        is_array($c) || self::bad($id, 'config_invalid');
        Template::problems($c) === [] || self::bad($id, Template::problems($c)[0]);

        $config = match ($type) {
            'api' => $this->api($id, $c),
            'http' => $this->http($id, $c),
            'notify' => $this->notify($id, $c, $platform),
            'ai' => $this->ai($id, $c),
            'approval' => $this->approval($id, $c),
            'integration_action' => $this->integrationAction($id, $c, $platform, $ids[$id], $all),
            'lookup_ref' => $this->lookupRef($id, $c, $platform),
            'condition' => $this->condition($id, $c, $ids),
            default => $this->wait($id, $c),
        };

        return ['id' => $id, 'type' => $type] + ($name === null || $name === '' ? [] : ['name' => $name]) + ['onError' => $onError, 'config' => $config];
    }

    /**
     * @param array<string, mixed> $c
     *
     * @return array<string, mixed>
     */
    private function api(string $id, array $c): array
    {
        $op = $c['operationId'] ?? null;
        is_string($op) && Catalog::isApiOperation($op) || self::bad($id, 'operation_unknown');
        $params = $c['params'] ?? [];
        $body = $c['body'] ?? [];
        is_array($params) && is_array($body) || self::bad($id, 'config_invalid');
        $spec = Catalog::API_OPERATIONS[$op];
        foreach (array_keys($spec['path']) as $name) {
            is_scalar($params[$name] ?? null) && (string) $params[$name] !== '' || self::bad($id, 'param_missing');
        }
        array_diff(array_keys($params), array_keys($spec['path'])) === [] || self::bad($id, 'param_unknown');
        array_diff(array_keys($body), $spec['body']) === [] || self::bad($id, 'body_field_unknown');
        foreach ($body as $v) {
            is_scalar($v) || self::bad($id, 'config_invalid');
        }

        return ['operationId' => $op, 'params' => $params] + ($body === [] ? [] : ['body' => $body]);
    }

    /**
     * @param array<string, mixed> $c
     *
     * @return array<string, mixed>
     */
    private function http(string $id, array $c): array
    {
        in_array($c['method'] ?? null, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true) || self::bad($id, 'method_invalid');
        $url = $c['url'] ?? null;
        is_string($url) && strlen($url) <= 2048 && str_starts_with($url, 'https://') || self::bad($id, 'url_not_https');
        if (!str_contains($url, '{{')) {
            try {
                $this->guard->check($url);
            } catch (UnsafeWebhookUrl) {
                throw new ProblemException(422, 'automation.invalid', ['stepId' => $id, 'reason' => 'url_forbidden']);
            }
        }
        $headers = $c['headers'] ?? [];
        is_array($headers) && count($headers) <= 20 || self::bad($id, 'headers_invalid');
        foreach ($headers as $k => $v) {
            is_string($k) && preg_match('/^[A-Za-z0-9-]{1,60}$/', $k) === 1 && is_string($v) && strlen($v) <= 1000 || self::bad($id, 'headers_invalid');
            in_array(strtolower($k), Catalog::FORBIDDEN_HEADERS, true) && self::bad($id, 'header_forbidden');
        }
        $timeout = $c['timeoutSeconds'] ?? 10;
        is_int($timeout) && $timeout >= 1 && $timeout <= 30 || self::bad($id, 'timeout_invalid');
        $body = $c['body'] ?? null;
        $body === null || is_scalar($body) || is_array($body) || self::bad($id, 'config_invalid');
        $body === null || strlen((string) json_encode($body)) <= 20000 || self::bad($id, 'body_too_large');

        return ['method' => $c['method'], 'url' => $url] + ($headers === [] ? [] : ['headers' => $headers]) + ($body === null ? [] : ['body' => $body]) + ['timeoutSeconds' => $timeout];
    }

    /**
     * @param array<string, mixed> $c
     *
     * @return array<string, mixed>
     */
    private function notify(string $id, array $c, bool $platform): array
    {
        in_array($c['channel'] ?? null, ['notification', 'email'], true) || self::bad($id, 'channel_invalid');
        $to = $c['to'] ?? 'owners';
        in_array($to, ['owners', 'members', 'operators'], true) || self::bad($id, 'recipient_invalid');
        $to === 'operators' && !$platform && self::bad($id, 'operators_only_platform');
        $severity = $c['severity'] ?? 'info';
        in_array($severity, self::SEVERITIES, true) || self::bad($id, 'severity_invalid');
        $subject = $c['subject'] ?? null;
        $subject === null || is_string($subject) && mb_strlen($subject) <= 200 || self::bad($id, 'subject_invalid');
        $message = $c['message'] ?? null;
        is_string($message) && trim($message) !== '' && mb_strlen($message) <= 5000 || self::bad($id, 'message_invalid');

        return ['channel' => $c['channel'], 'to' => $to, 'severity' => $severity] + ($subject === null ? [] : ['subject' => $subject]) + ['message' => $message];
    }

    /**
     * @param array<string, mixed> $c
     *
     * @return array<string, mixed>
     */
    private function ai(string $id, array $c): array
    {
        $task = $c['task'] ?? null;
        in_array($task, ['diagnose', 'summarize'], true) || self::bad($id, 'task_invalid');
        $out = ['task' => $task];
        if ($task === 'diagnose') {
            is_string($c['serviceId'] ?? null) && $c['serviceId'] !== '' || self::bad($id, 'param_missing');
            $out['serviceId'] = $c['serviceId'];
            $lines = $c['lines'] ?? 200;
            is_int($lines) && $lines >= 10 && $lines <= 1000 || self::bad($id, 'lines_invalid');
            $out['lines'] = $lines;
        } else {
            is_string($c['input'] ?? null) && $c['input'] !== '' && mb_strlen($c['input']) <= 20000 || self::bad($id, 'param_missing');
            $out['input'] = $c['input'];
        }
        isset($c['modelId']) && (!is_string($c['modelId']) || strlen($c['modelId']) > 26) && self::bad($id, 'config_invalid');
        isset($c['modelId']) && $out['modelId'] = $c['modelId'];
        $instruction = $c['instruction'] ?? null;
        $instruction === null || is_string($instruction) && mb_strlen($instruction) <= 2000 || self::bad($id, 'config_invalid');
        $instruction === null || $out['instruction'] = $instruction;

        return $out;
    }

    /**
     * @param array<string, mixed> $c
     *
     * @return array<string, mixed>
     */
    private function approval(string $id, array $c): array
    {
        $message = $c['message'] ?? null;
        is_string($message) && trim($message) !== '' && mb_strlen($message) <= 1000 || self::bad($id, 'message_invalid');
        $timeout = $c['timeoutMinutes'] ?? 1440;
        is_int($timeout) && $timeout >= 5 && $timeout <= 10080 || self::bad($id, 'timeout_invalid');

        return ['message' => $message, 'timeoutMinutes' => $timeout];
    }

    /**
     * @param array<string, mixed> $c
     * @param array<string, int>   $ids
     *
     * @return array<string, mixed>
     */
    private function condition(string $id, array $c, array $ids): array
    {
        $expression = $c['expression'] ?? null;
        is_string($expression) || self::bad($id, 'expression_invalid');
        try {
            Expression::validate($expression);
        } catch (\InvalidArgumentException) {
            self::bad($id, 'expression_invalid');
        }
        $out = ['expression' => $expression];
        foreach (['then', 'else'] as $branch) {
            if (isset($c[$branch])) {
                is_string($c[$branch]) && ($c[$branch] === 'end' || isset($ids[$c[$branch]]) && $ids[$c[$branch]] > $ids[$id]) || self::bad($id, 'branch_invalid');
                $out[$branch] = $c[$branch];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $c
     *
     * @return array<string, mixed>
     */
    private function wait(string $id, array $c): array
    {
        $seconds = $c['seconds'] ?? null;
        is_int($seconds) && $seconds >= 10 && $seconds <= 86400 || self::bad($id, 'seconds_invalid');

        return ['seconds' => $seconds];
    }

    private static function bad(string $stepId, string $reason): never
    {
        throw new ProblemException(422, 'automation.invalid', ['stepId' => $stepId, 'reason' => $reason]);
    }
}
