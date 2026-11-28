<?php

declare(strict_types=1);

namespace App\Support;

use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Backup;
use App\Entity\Environment;
use App\Entity\Evidence;
use App\Entity\MailDomain;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Entity\SupportAccess;
use App\Entity\User;
use App\Event\Events;
use App\Security\OperatorRoles;
use App\System\Settings\SettingsEngine;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * `x-content`: customer content (logs, environment values, database access, backups, evidence). An operator without a membership in the subscription
 * needs an active support grant for the scope and the content type (`403 support.access_required`); every use is recorded (`support_access.used`:
 * audit event for the chain and an event for the customer). An impersonation session counts as use as well. Members see their own content.
 * An operator whose role holds `content.access` (ADR-0021) needs no grant, but every access is recorded as `operator.content_access` (audit with the
 * customer, visible in the customer's access log) and, by default, announced to the customer (`security.notifyCustomerOnOperatorAccess`).
 */
final class ContentAccess
{
    /** operationId => content type of the grant (`SupportContentType`); operations not listed need a grant of any type */
    private const TYPE = [
        'getServiceLogs' => 'logs', 'diagnoseService' => 'logs', 'listSystemHelpRequests' => 'logs',
        'listServiceEnv' => 'env', 'patchServiceEnv' => 'env', 'listEnvironmentVariables' => 'env', 'patchEnvironmentVariables' => 'env', 'getServiceEffectiveEnv' => 'env',
        'rotateDatabasePassword' => 'database', 'setDatabaseExternalAccess' => 'database', 'createDatabaseAdminSession' => 'database',
        'downloadBackup' => 'backups',
        'downloadEvidence' => 'evidence',
        'createMailWebmailSession' => 'mail',
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Audit $audit,
        private readonly Events $events,
        private readonly SettingsEngine $settings,
    ) {
    }

    public function authorize(Request $request, User $user, string $operation, ?SupportAccess $impersonation): void
    {
        $resource = $this->resource($request);
        if ($resource === null) {
            return; // lists across customers (e.g. help requests) filter their content themselves; there is no resource to scope a grant to
        }
        [$subscription, $projectId, $environmentId] = $resource;
        $type = self::TYPE[$operation] ?? null;

        if ($impersonation !== null) {
            $this->used($impersonation, $subscription, $operation, $type, $user);

            return;
        }
        if (!$user->isOperator() || $this->isMember($user, $subscription)) {
            return;
        }
        if ($user->grants()->has(OperatorRoles::CONTENT)) {
            $this->operatorAccess($subscription, $projectId, $environmentId, $operation, $type, $user);

            return;
        }
        foreach ($this->em->getRepository(SupportAccess::class)->findBy(['kind' => SupportAccess::GRANT, 'subscription' => $subscription, 'status' => 'active']) as $grant) {
            if ($grant->isActive() && ($grant->getGrantee() === null || $grant->getGrantee()->getId() === $user->getId())
                && ($grant->getScopeType() === 'subscription' || $grant->getScopeType() === 'project' && $grant->getScopeId() === $projectId || $grant->getScopeType() === 'environment' && $grant->getScopeId() === $environmentId)
                && ($type === null || in_array($type, $grant->getContentTypes(), true))) {
                $this->used($grant, $subscription, $operation, $type, $user);

                return;
            }
        }
        $this->audit->log('support_access.denied', [
            'result' => 'denied', 'severity' => 'warning', 'actor' => ['type' => 'user', 'id' => $user->getId()], 'customer_id' => $subscription->customerId(), 'subscription_id' => $subscription->getId(),
            'metadata' => ['operation' => $operation, 'content' => $type],
        ]);
        throw new ProblemException(403, 'support.access_required', ['content' => $type ?? 'any']);
    }

    private function operatorAccess(Subscription $subscription, ?string $projectId, ?string $environmentId, string $operation, ?string $type, User $user): void
    {
        $scope = $environmentId !== null ? ['type' => 'environment', 'id' => $environmentId] : ($projectId !== null ? ['type' => 'project', 'id' => $projectId] : ['type' => 'subscription', 'id' => $subscription->getId()]);
        $this->audit->log('operator.content_access', [
            'actor' => ['type' => 'support', 'id' => $user->getId()], 'category' => 'support', 'severity' => 'info',
            'customer_id' => $subscription->customerId(), 'subscription_id' => $subscription->getId(), 'project_id' => $projectId, 'environment_id' => $environmentId,
            'metadata' => ['operation' => $operation, 'content_type' => $type, 'scope' => $scope, 'operator_role' => $user->getMemberships()->filter(static fn ($m) => $m->getRole() === \App\Security\Role::Operator)->first()?->getOperatorRole()],
        ]);
        if ($this->settings->value('security', 'notifyCustomerOnOperatorAccess') !== false) {
            $this->events->publish('operator.content_access', ['scope' => $subscription->getName(), 'content' => $type ?? 'any', 'operator' => $user->getName(), 'operation' => $operation], ['customerId' => $subscription->customerId(), 'subscriptionId' => $subscription->getId()]);
        }
    }

    private function used(SupportAccess $access, Subscription $subscription, string $operation, ?string $type, User $user): void
    {
        $access->used();
        $this->em->flush();
        $this->audit->log('support_access.used', [
            'actor' => $access->isImpersonation() ? ['type' => 'support', 'id' => (string) $access->getOperator()?->getId(), 'on_behalf_of' => $access->getTargetUser()?->getId()] : ['type' => 'support', 'id' => $user->getId(), 'on_behalf_of' => $access->getGrantedBy()->getId()],
            'category' => 'support', 'customer_id' => $subscription->customerId(), 'subscription_id' => $subscription->getId(),
            'metadata' => [($access->isImpersonation() ? 'impersonation_id' : 'grant_id') => $access->getId(), 'content' => $type, 'operation' => $operation],
        ]);
        $this->events->publish('support_access.used', ['scope' => $subscription->getName(), 'content' => $type ?? 'any', 'count' => 1], ['customerId' => $subscription->customerId(), 'subscriptionId' => $subscription->getId(), 'grantId' => $access->getId()]);
    }

    private function isMember(User $user, Subscription $subscription): bool
    {
        foreach ($user->getMemberships() as $m) {
            if ($m->isActive() && ($m->getSubscription()?->getId() === $subscription->getId() || $m->getCustomer()?->getId() === $subscription->customerId())) {
                return true;
            }
        }

        return false;
    }

    /** @return array{Subscription, string|null, string|null}|null subscription, project id, environment id of the resource in the route */
    private function resource(Request $request): ?array
    {
        $attributes = $request->attributes;
        if ($attributes->has('evidenceId')) {
            $evidence = $this->em->find(Evidence::class, (string) $attributes->get('evidenceId'));
            $subscription = $evidence?->getSubscriptionId() === null ? null : $this->em->find(Subscription::class, $evidence->getSubscriptionId());

            return $subscription === null ? null : [$subscription, $evidence->getProjectId(), $evidence->getEnvironmentId()];
        }
        if ($attributes->has('scanId') || $attributes->has('quarantineFileId') || $attributes->has('exportToken')) {
            $scan = match (true) {
                $attributes->has('scanId') => $this->em->find(\App\Entity\MalwareScan::class, (string) $attributes->get('scanId')),
                $attributes->has('quarantineFileId') => $this->em->find(\App\Entity\MalwareQuarantineFile::class, (string) $attributes->get('quarantineFileId')),
                default => ($export = $this->em->find(\App\Entity\MalwareExport::class, hash('sha256', (string) $attributes->get('exportToken')))) === null ? null : $this->em->find(\App\Entity\MalwareScan::class, $export->getScanId()),
            };
            $subscription = $scan?->subscriptionId() === null ? null : $this->em->find(Subscription::class, $scan->subscriptionId());

            return $subscription === null ? null : [$subscription, $scan->projectId() ?: null, $scan->getEnvironmentId()];
        }
        $found = match (true) {
            $attributes->has('serviceId') => $this->em->find(Service::class, $attributes->get('serviceId'))?->getEnvironment(),
            $attributes->has('environmentId') => $this->em->find(Environment::class, $attributes->get('environmentId')),
            $attributes->has('backupId') => $this->em->find(Backup::class, $attributes->get('backupId'))?->getEnvironment(),
            $attributes->has('mailDomainId') => $this->em->find(MailDomain::class, (string) $attributes->get('mailDomainId')),
            default => null,
        };
        if ($found instanceof MailDomain) {
            $subscription = $this->em->find(Subscription::class, (string) $found->subscriptionId());

            return $subscription === null ? null : [$subscription, null, null];
        }
        if ($found instanceof Environment) {
            $subscription = $this->em->find(Subscription::class, (string) $found->subscriptionId());

            return $subscription === null ? null : [$subscription, $found->projectId(), $found->getId()];
        }

        return null;
    }
}
