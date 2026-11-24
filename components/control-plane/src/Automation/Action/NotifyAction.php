<?php

declare(strict_types=1);

namespace App\Automation\Action;

use App\Entity\AutomationRun;
use App\Event\Events;

/**
 * Step `notify`: the one event `automation.message` (contracts/events.md) to the owners, the members or the operators. The text comes from the owner
 * of the automation and is not translated; who receives it follows the notification settings of each person. Once per run and step.
 */
final readonly class NotifyAction
{
    private const AUDIENCES = ['owners' => ['customer'], 'members' => ['customer', 'developer'], 'operators' => ['operator']];

    public function __construct(private Events $events)
    {
    }

    /**
     * @param array<string, mixed> $config resolved config: channel, to, severity, subject, message
     *
     * @return array{input: array<string, mixed>, output: array<string, mixed>}
     */
    public function run(AutomationRun $run, string $stepId, string $automationName, array $config): array
    {
        $platform = $run->getSubscriptionId() === null;
        $audiences = $platform ? ['operator'] : self::AUDIENCES[$config['to'] ?? 'owners'];
        $subject = trim((string) ($config['subject'] ?? '')) !== '' ? (string) $config['subject'] : $automationName;
        $ids = ['automationId' => $run->getAutomationId(), 'runId' => $run->getId()]
            + ($run->getCustomerId() === null ? [] : ['customerId' => $run->getCustomerId()])
            + ($run->getSubscriptionId() === null ? [] : ['subscriptionId' => $run->getSubscriptionId()]);
        $event = $this->events->publish(
            'automation.message',
            ['subject' => mb_substr($subject, 0, 200), 'message' => mb_substr((string) $config['message'], 0, 5000), 'automation' => $automationName, 'depth' => $run->getDepth() + 1],
            $ids,
            'automation.message:'.$run->getId().':'.$stepId,
            (string) ($config['severity'] ?? 'info'),
            $audiences,
        );

        return ['input' => ['channel' => $config['channel'] ?? 'notification', 'to' => $platform ? 'operators' : ($config['to'] ?? 'owners'), 'severity' => $config['severity'] ?? 'info', 'subject' => $subject, 'message' => $config['message']], 'output' => ['sent' => $event !== null]];
    }
}
