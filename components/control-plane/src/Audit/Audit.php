<?php

declare(strict_types=1);

namespace App\Audit;

use App\Entity\ApiToken;
use App\Entity\Customer;
use App\Entity\SupportAccess;
use App\Entity\Subscription;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Uid\Ulid;

/**
 * The only way to write an audit event (contracts/audit-events.md). Redaction happens here, at the source: whatever metadata a caller passes
 * goes through `Redactor` before the event is hashed into the chain. Inside a request the source (address, session, token) is taken from the
 * request; during an impersonation in `act` mode the actor is always `support` (the operator) acting on behalf of the target user.
 */
final class Audit
{
    public const CATEGORIES = ['authentication', 'access_control', 'configuration', 'resource', 'deployment', 'secret', 'backup', 'extension', 'ai', 'support', 'data_export', 'security', 'network', 'system', 'audit'];
    /** First segment of an action => category (anything else: `resource`) */
    private const CATEGORY_OF = [
        'login' => 'authentication', 'invite' => 'access_control', 'password' => 'authentication', 'session' => 'authentication', 'mfa' => 'authentication', 'passkey' => 'authentication', 'reauth' => 'authentication', 'token' => 'secret',
        'support' => 'support', 'operator' => 'access_control', 'support_access' => 'support', 'impersonation' => 'support',
        'approval' => 'security', 'quarantine' => 'security', 'finding' => 'security', 'policy' => 'security', 'evidence' => 'security',
        'audit' => 'audit', 'billing' => 'configuration', 'settings' => 'configuration', 'webhook' => 'configuration', 'domain' => 'configuration', 'egress' => 'network',
        'backup' => 'backup', 'snapshot' => 'backup', 'stack' => 'deployment', 'stacks' => 'deployment', 'extension' => 'extension', 'ai' => 'ai', 'service' => 'deployment', 'deployment' => 'deployment',
        'update' => 'system', 'system' => 'system', 'maintenance' => 'system', 'node' => 'system', 'nexusd' => 'system',
        'member' => 'access_control', 'security' => 'security', 'integration' => 'configuration', 'external_ref' => 'configuration', 'service_account' => 'access_control', 'ssh' => 'access_control', 'database' => 'access_control', 'git_key' => 'secret',
    ];

    private ?string $fallbackRequestId = null;

    public function __construct(
        private readonly AuditChain $chain,
        private readonly EntityManagerInterface $em,
        private readonly RequestStack $requests,
    ) {
    }

    /**
     * Compatible entry point of the modules: `$actor` is an e-mail address or `system`/`automation:…`, `$target` names the resource.
     *
     * @param array<string, mixed> $params
     */
    public function record(string $actor, string $action, string $target, array $params = [], Subscription|Customer|null $scope = null): void
    {
        $this->recordIds($actor, $action, $target, $params, $scope?->customerId(), $scope?->subscriptionId());
    }

    /** @param array<string, mixed> $params */
    public function recordIds(string $actor, string $action, string $target, array $params = [], ?string $customerId = null, ?string $subscriptionId = null, ?string $projectId = null): void
    {
        $this->log($action, [
            'actor' => $actor,
            'resource' => ['type' => explode('.', $action)[0], 'id' => $target],
            'metadata' => $params,
            'customer_id' => $customerId,
            'subscription_id' => $subscriptionId,
            'project_id' => $projectId ?? ($params['projectId'] ?? null),
            'result' => str_ends_with($action, '.failed') ? 'failure' : 'success',
        ]);
    }

    /**
     * @param array{actor?: string|array{type: string, id: string, on_behalf_of?: string|null}, result?: string, severity?: string, category?: string, layer?: string,
     *     resource?: array{type: string, id: string}|null, metadata?: array<mixed>, customer_id?: string|null, subscription_id?: string|null, project_id?: string|null,
     *     node_id?: string|null, environment?: string|null, environment_id?: string|null, request_id?: string|null, policy_id?: string|null,
     *     timestamp?: string, source?: array{ip?: string|null, session_id?: string|null, token_id?: string|null}} $event
     *
     * @return array<string, mixed> the stored event
     */
    public function log(string $action, array $event = []): array
    {
        $request = $this->requests->getCurrentRequest();
        $actor = $this->actor($event['actor'] ?? null);
        $metadata = $event['metadata'] ?? [];
        $impersonation = $request?->attributes->get('_impersonation');
        if ($impersonation instanceof SupportAccess && $impersonation->isActing()) {
            $actor = ['type' => 'support', 'id' => $impersonation->getOperator()?->getId() ?? 'support', 'on_behalf_of' => $impersonation->getTargetUser()?->getId()];
            $metadata += ['impersonation_id' => $impersonation->getId(), 'mode' => $impersonation->getMode()];
        }
        $serviceAccount = $request?->attributes->get('_service_account');
        if ($serviceAccount instanceof \App\Entity\ServiceAccount) { // calls through a service account: actor `extension`, on behalf of its creator (contracts/integrations.md)
            $actor = ['type' => 'extension', 'id' => 'sa_'.$serviceAccount->id, 'on_behalf_of' => $serviceAccount->creatorId];
        }
        $session = $request?->attributes->get('_token');
        $source = ($event['source'] ?? []) + [
            'ip' => $request?->getClientIp(),
            'session_id' => $session instanceof ApiToken ? $session->getId() : null,
            'token_id' => $session instanceof ApiToken && $session->isPersonal() ? $session->getId() : $request?->attributes->get('_service_account_token')?->id,
        ];
        $project = $event['project_id'] ?? null;
        $layer = $event['layer'] ?? match (true) {
            ($event['node_id'] ?? null) !== null && ($event['subscription_id'] ?? null) === null => 'server',
            $project !== null => 'project',
            ($event['subscription_id'] ?? null) !== null => 'subscription',
            default => 'server',
        };
        $result = $event['result'] ?? 'success';

        return $this->chain->append([
            'timestamp' => $event['timestamp'] ?? gmdate('Y-m-d\TH:i:s\Z'),
            'layer' => $layer,
            'severity' => $event['severity'] ?? ($result === 'success' ? 'info' : 'warning'),
            'category' => $event['category'] ?? self::CATEGORY_OF[explode('.', $action)[0]] ?? 'resource',
            'action' => mb_substr($action, 0, 120),
            'result' => $result,
            'actor' => $actor,
            'source' => $source,
            'node_id' => $event['node_id'] ?? null,
            'customer_id' => $event['customer_id'] ?? null,
            'subscription_id' => $event['subscription_id'] ?? null,
            'project_id' => $project,
            'environment' => $event['environment'] ?? null,
            'environment_id' => $event['environment_id'] ?? null,
            'resource' => isset($event['resource']) ? ['type' => $event['resource']['type'], 'id' => Redactor::redactString((string) $event['resource']['id'])] : null,
            'request_id' => $event['request_id'] ?? $this->requestId(),
            'policy_id' => $event['policy_id'] ?? null,
            'metadata' => Redactor::redact($metadata) ?: new \stdClass(),
        ]);
    }

    /** `req_<ulid>`: one per request (the same id goes to jobs and nexusd), else one per process */
    private function requestId(): string
    {
        $request = $this->requests->getCurrentRequest();
        if ($request === null) {
            return $this->fallbackRequestId ??= 'req_'.strtolower((string) new Ulid());
        }

        return $request->attributes->get('_request_id') ?? ($request->attributes->set('_request_id', $id = 'req_'.strtolower((string) new Ulid())) ?? $id);
    }

    /** @return array{type: string, id: string, on_behalf_of: string|null} */
    private function actor(string|array|null $actor): array
    {
        if (is_array($actor)) {
            return ['type' => $actor['type'], 'id' => $actor['id'], 'on_behalf_of' => $actor['on_behalf_of'] ?? null];
        }
        $actor ??= $this->requests->getCurrentRequest()?->attributes->get('_user_id') ?? 'system';
        if (str_contains($actor, '@')) {
            $user = $this->em->getRepository(User::class)->findOneBy(['email' => mb_strtolower($actor)]);

            return ['type' => 'user', 'id' => $user?->getId() ?? $actor, 'on_behalf_of' => null];
        }
        if (preg_match('/^(user|automation|agent|extension|support|system):(.+)$/', $actor, $m) === 1) {
            return ['type' => $m[1], 'id' => $m[2], 'on_behalf_of' => null];
        }

        return ['type' => $actor === 'system' ? 'system' : 'user', 'id' => $actor, 'on_behalf_of' => null];
    }
}
