<?php

declare(strict_types=1);

namespace App\Automation;

use App\Api\Plan;
use App\Entity\Automation;

/**
 * The trial run (`testAutomation`): walks the steps with sample trigger data and says per step what would happen. Nothing is executed, called or sent.
 * Conditions are evaluated with the sample; values of earlier steps are unknown and read as empty.
 */
final class DryRun
{
    /** @param array<string, mixed> $sample `trigger.params` */
    public static function plan(Automation $automation, array $sample): Plan
    {
        $steps = $automation->getSteps();
        $ids = array_column($steps, 'id');
        $context = ['trigger' => ['type' => 'manual', 'eventKey' => null, 'params' => $sample], 'steps' => [], 'automation' => ['id' => $automation->getId(), 'name' => $automation->getName()], 'run' => ['id' => '']];
        $out = [];
        $i = 0;
        while ($i < count($steps)) {
            $s = $steps[$i];
            $c = Template::resolve($s['config'], $context);
            $next = $i + 1;
            $out[] = match ($s['type']) {
                'api' => ['plan.automation_step_api', ['stepId' => $s['id'], 'operationId' => (string) $c['operationId']]],
                'http' => ['plan.automation_step_http', ['stepId' => $s['id'], 'method' => (string) $c['method'], 'host' => (string) (parse_url((string) $c['url'], PHP_URL_HOST) ?: '')]],
                'notify' => ['plan.automation_step_notify', ['stepId' => $s['id'], 'channel' => (string) $c['channel']]],
                'ai' => ['plan.automation_step_ai', ['stepId' => $s['id'], 'task' => (string) $c['task']]],
                'approval' => ['plan.automation_step_approval', ['stepId' => $s['id']]],
                'integration_action' => ['plan.automation_step_integration_action', ['stepId' => $s['id'], 'integration' => (string) $c['integrationKey'], 'action' => (string) $c['actionKey']]],
                'lookup_ref' => ['plan.automation_step_lookup_ref', ['stepId' => $s['id'], 'integration' => (string) $c['integrationKey']]],
                'wait' => ['plan.automation_step_wait', ['stepId' => $s['id'], 'seconds' => (int) $c['seconds']]],
                default => self::condition($s, $context, $ids, count($steps), $next),
            };
            $i = $next;
        }

        return new Plan('automation.test', $out);
    }

    /**
     * @param array<string, mixed> $s
     * @param array<string, mixed> $context
     * @param list<string>         $ids
     *
     * @return array{string, array<string, scalar>}
     */
    private static function condition(array $s, array $context, array $ids, int $count, int &$next): array
    {
        try {
            $result = Expression::evaluate((string) $s['config']['expression'], $context);
        } catch (\InvalidArgumentException) {
            $result = false;
        }
        $target = $s['config'][$result ? 'then' : 'else'] ?? null;
        $target === null || $next = $target === 'end' ? $count : (int) array_search($target, $ids, true);

        return ['plan.automation_step_condition', ['stepId' => $s['id'], 'result' => $result ? 'true' : 'false']];
    }
}
