<?php

declare(strict_types=1);

namespace App\Placeholder;

use App\Api\Op;
use App\Api\ProblemException;

/**
 * AI module and automation engine arrive in Phase 3 (ADR-0008, ADR-0009): `/system/ai/*`, `/customers/{id}/ai-assignments`, `/subscriptions/{id}/ai*`, `/assistant/*`, `/services/{id}/diagnose`, `/automations*`, `/approvals*`, `/hooks/*`.
 * Every operation is routed (so `tests/Contract` can prove contract and code agree) and answers 501 `feature.not_available`.
 * The capability of each operation is already enforced by `CapabilityListener`.
 */
final class NotAvailableController
{
    #[Op('POST', '/services/{serviceId}/diagnose', 'diagnoseService', 'ai.use')]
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
    #[Op('GET', '/system/ai/providers', 'listAiProviders', 'ai.manage')]
    #[Op('POST', '/system/ai/providers', 'createAiProvider', 'ai.manage')]
    #[Op('GET', '/system/ai/providers/{providerId}', 'getAiProvider', 'ai.manage')]
    #[Op('PATCH', '/system/ai/providers/{providerId}', 'updateAiProvider', 'ai.manage')]
    #[Op('DELETE', '/system/ai/providers/{providerId}', 'deleteAiProvider', 'ai.manage')]
    #[Op('POST', '/system/ai/providers/{providerId}/check', 'checkAiProvider', 'ai.manage')]
    #[Op('POST', '/system/ai/providers/{providerId}/pull', 'pullAiModel', 'ai.manage')]
    #[Op('GET', '/system/ai/models', 'listAiModels', 'ai.manage')]
    #[Op('POST', '/system/ai/models', 'createAiModel', 'ai.manage')]
    #[Op('GET', '/system/ai/models/{aiModelId}', 'getAiModel', 'ai.manage')]
    #[Op('PATCH', '/system/ai/models/{aiModelId}', 'updateAiModel', 'ai.manage')]
    #[Op('DELETE', '/system/ai/models/{aiModelId}', 'deleteAiModel', 'ai.manage')]
    #[Op('POST', '/system/ai/models/{aiModelId}/purge', 'purgeAiModel', 'ai.manage')]
    #[Op('GET', '/customers/{customerId}/ai-assignments', 'listAiAssignments', 'ai.use')]
    #[Op('POST', '/customers/{customerId}/ai-assignments', 'createAiAssignment', 'ai.assign')]
    #[Op('GET', '/customers/{customerId}/ai-assignments/{assignmentId}', 'getAiAssignment', 'ai.use')]
    #[Op('PUT', '/customers/{customerId}/ai-assignments/{assignmentId}', 'updateAiAssignment', 'ai.assign')]
    #[Op('DELETE', '/customers/{customerId}/ai-assignments/{assignmentId}', 'deleteAiAssignment', 'ai.assign')]
    #[Op('GET', '/ai/usage', 'getAiUsage', 'ai.usage.read')]
    #[Op('GET', '/subscriptions/{subscriptionId}/ai', 'getSubscriptionAi', 'ai.use')]
    #[Op('POST', '/subscriptions/{subscriptionId}/ai/consent', 'grantAiConsent', 'ai.consent')]
    #[Op('DELETE', '/subscriptions/{subscriptionId}/ai/consent', 'revokeAiConsent', 'ai.consent')]
    #[Op('GET', '/subscriptions/{subscriptionId}/ai/keys', 'listAiKeys', 'ai.keys.manage')]
    #[Op('POST', '/subscriptions/{subscriptionId}/ai/keys', 'createAiKey', 'ai.keys.manage')]
    #[Op('DELETE', '/subscriptions/{subscriptionId}/ai/keys/{keyId}', 'revokeAiKey', 'ai.keys.manage')]
    #[Op('POST', '/assistant/ask', 'askAssistant', 'ai.use')]
    public function __invoke(): never
    {
        throw new ProblemException(501, 'feature.not_available');
    }
}
