<?php

declare(strict_types=1);

namespace App\Automation;

/**
 * The ready-made automations (`AutomationTemplate`): complete definitions to adopt. Names and descriptions are i18n keys
 * `automation.template.<id>.name|description`. Places the owner has to fill in carry an upper-case marker such as `ENVIRONMENT_ID`.
 */
final class Templates
{
    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        $notify = static fn (string $message, string $to = 'owners', string $severity = 'warning'): array => ['id' => 'notify', 'type' => 'notify', 'config' => ['channel' => 'notification', 'to' => $to, 'severity' => $severity, 'message' => $message]];

        return [
            self::t('restart-on-health-failure', 'subscription', 'Restart on failed health check', false, ['type' => 'event', 'pattern' => 'service.health_failed'], [
                ['id' => 'restart', 'type' => 'api', 'config' => ['operationId' => 'restartService', 'params' => ['serviceId' => '{{trigger.params.serviceId}}']]],
                $notify('{{trigger.params.service}} was restarted after a failed health check.', 'owners', 'info'),
            ]),
            self::t('diagnose-on-health-failure', 'subscription', 'Diagnose a failing service', false, ['type' => 'event', 'pattern' => 'service.health_failed'], [
                ['id' => 'diagnose', 'type' => 'ai', 'config' => ['task' => 'diagnose', 'serviceId' => '{{trigger.params.serviceId}}', 'lines' => 200]],
                ['id' => 'check', 'type' => 'condition', 'config' => ['expression' => "steps.diagnose.output.severity == 'critical'", 'else' => 'end']],
                $notify('{{steps.diagnose.output.answer}}', 'owners', 'critical'),
            ]),
            self::t('deploy-failed-notify', 'subscription', 'Tell the team when a deployment fails', false, ['type' => 'event', 'pattern' => 'service.deploy_failed'], [
                $notify('The deployment of {{trigger.params.service}} failed ({{trigger.params.code}}).', 'members'),
            ]),
            self::t('weekly-backup', 'subscription', 'Weekly backup', false, ['type' => 'schedule', 'cron' => '0 3 * * 1', 'timezone' => 'Europe/Berlin'], [
                ['id' => 'backup', 'type' => 'api', 'config' => ['operationId' => 'createBackup', 'params' => ['environmentId' => 'ENVIRONMENT_ID'], 'body' => ['label' => 'weekly']]],
                $notify('The weekly backup was started.', 'owners', 'info'),
            ]),
            self::t('rollback-with-approval', 'subscription', 'Roll back only after approval', false, ['type' => 'webhook'], [
                ['id' => 'ask', 'type' => 'approval', 'config' => ['message' => 'Roll back the service to deployment {{trigger.params.body.deploymentId}}?', 'timeoutMinutes' => 120]],
                ['id' => 'rollback', 'type' => 'api', 'config' => ['operationId' => 'rollbackService', 'params' => ['serviceId' => 'SERVICE_ID'], 'body' => ['deploymentId' => '{{trigger.params.body.deploymentId}}']]],
            ]),
            self::t('quota-exceeded-notify', 'subscription', 'Warn at an exceeded limit', false, ['type' => 'event', 'pattern' => 'subscription.quota_exceeded'], [
                $notify('The limit {{trigger.params.resource}} is exceeded ({{trigger.params.used}} of {{trigger.params.limit}}).', 'owners'),
            ]),
            self::t('node-offline-notify', 'platform', 'Tell the operators when a server is offline', false, ['type' => 'event', 'pattern' => 'node.offline'], [
                $notify('The server {{trigger.params.node}} is offline.', 'operators', 'critical'),
            ]),
            self::t('update-failed-webhook', 'platform', 'Forward a failed update to a chat or ticket system', false, ['type' => 'event', 'pattern' => 'update.failed'], [
                ['id' => 'forward', 'type' => 'http', 'config' => ['method' => 'POST', 'url' => 'https://example.com/hooks/PATH', 'body' => ['text' => 'Update {{trigger.params.version}} failed ({{trigger.params.code}})'], 'timeoutSeconds' => 10]],
            ]),
        ];
    }

    /**
     * @param array<string, mixed>       $trigger
     * @param list<array<string, mixed>> $steps
     *
     * @return array<string, mixed>
     */
    private static function t(string $id, string $scope, string $name, bool $enabled, array $trigger, array $steps): array
    {
        $seen = [];
        $steps = array_map(static function (array $s) use (&$seen): array {
            $seen[$s['id']] = ($seen[$s['id']] ?? 0) + 1;
            $s['id'] = $seen[$s['id']] > 1 ? $s['id'].$seen[$s['id']] : $s['id'];

            return $s + ['onError' => 'stop'];
        }, $steps);

        return [
            'id' => $id,
            'scope' => $scope,
            'nameKey' => "automation.template.{$id}.name",
            'descriptionKey' => "automation.template.{$id}.description",
            'definition' => ['name' => $name, 'description' => null, 'enabled' => $enabled, 'trigger' => $trigger, 'steps' => $steps],
        ];
    }
}
