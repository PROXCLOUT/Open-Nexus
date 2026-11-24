<?php

declare(strict_types=1);

namespace App\Placeholder;

use App\Api\Op;
use App\Api\ProblemException;

/**
 * The automation engine arrives in Phase 3 (ADR-0008): `/automations*`, `/approvals*`, `/hooks/*`.
 * Every operation is routed (so `tests/Contract` can prove contract and code agree) and answers 501 `feature.not_available`.
 * The capability of each operation is already enforced by `CapabilityListener`.
 */
final class NotAvailableController
{
    #[Op('GET', '/automations', 'listAutomations', 'automation.read')]
    #[Op('POST', '/automations', 'createAutomation', 'automation.manage')]
    #[Op('GET', '/automations/templates', 'listAutomationTemplates', 'automation.read')]
    #[Op('GET', '/automations/{automationId}', 'getAutomation', 'automation.read')]
    #[Op('PUT', '/automations/{automationId}', 'updateAutomation', 'automation.manage')]
    #[Op('PATCH', '/automations/{automationId}', 'setAutomationEnabled', 'automation.manage')]
    #[Op('DELETE', '/automations/{automationId}', 'deleteAutomation', 'automation.manage')]
    #[Op('POST', '/automations/{automationId}/webhook/rotate-secret', 'rotateAutomationWebhookSecret', 'automation.manage')]
    #[Op('POST', '/automations/{automationId}/run', 'runAutomation', 'automation.manage')]
    #[Op('POST', '/automations/{automationId}/test', 'testAutomation', 'automation.manage')]
    #[Op('GET', '/automations/{automationId}/runs', 'listAutomationRuns', 'automation.read')]
    #[Op('GET', '/automations/{automationId}/runs/{runId}', 'getAutomationRun', 'automation.read')]
    #[Op('POST', '/automations/{automationId}/runs/{runId}/retry', 'retryAutomationRun', 'automation.manage')]
    #[Op('GET', '/approvals', 'listApprovals', 'approval.decide')]
    #[Op('GET', '/approvals/{approvalId}', 'getApproval', 'approval.decide')]
    #[Op('POST', '/approvals/{approvalId}/approve', 'approveApproval', 'approval.decide')]
    #[Op('POST', '/approvals/{approvalId}/reject', 'rejectApproval', 'approval.decide')]
    #[Op('POST', '/hooks/{token}', 'receiveHook', 'public')]
    public function __invoke(): never
    {
        throw new ProblemException(501, 'feature.not_available');
    }
}
