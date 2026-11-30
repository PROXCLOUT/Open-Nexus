<?php

declare(strict_types=1);

namespace App\Audit;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Entity\AuditEvent;
use App\Entity\User;
use App\Entity\Wire;
use App\Entity\Subscription;
use App\Event\Events;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** The audit: list and filter (operators: everything; customers: their subscription, customer view), chain verification, checkpoints, the copy outside. */
final class AuditController extends ApiController
{
    /** Metadata keys a customer may see (`kundentauglich`) */
    private const CUSTOMER_METADATA = ['previous_role', 'new_role', 'service', 'revision', 'grant_id', 'impersonation_id', 'mode', 'content', 'method', 'count', 'name', 'prefix', 'duration_minutes', 'status', 'scope', 'operation', 'content_type', 'purge_reason', 'purged_kind', 'delete_reason', 'deleted_kind', 'access_reason', 'as_root', 'purpose', 'delivery', 'hours'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AuditChain $chain,
        private readonly AuditCheckpoints $checkpoints,
        private readonly AuditExport $export,
        private readonly Access $access,
        private readonly Audit $audit,
        private readonly Events $events,
    ) {
    }

    #[Op('GET', '/system/audit', 'listAudit', 'system.read')]
    public function list(Request $request): JsonResponse
    {
        return $this->json($this->page($request, $this->filtered($request, $this->em->createQueryBuilder()->select('e')->from(AuditEvent::class, 'e'), true), static fn (AuditEvent $e) => $e->toArray()));
    }

    #[Op('GET', '/subscriptions/{subscriptionId}/audit', 'listSubscriptionAudit', 'subscription.audit.read')]
    public function listForSubscription(string $subscriptionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $qb = $this->em->createQueryBuilder()->select('e')->from(AuditEvent::class, 'e')->where('e.subscriptionId = :own')->setParameter('own', $subscription->getId());

        return $this->json($this->page($request, $this->filtered($request, $qb, false), fn (AuditEvent $e) => self::customerView($e->toArray(), $user->getId())));
    }

    #[Op('GET', '/system/audit/verify', 'verifyAudit', 'system.read')]
    public function verify(Request $request): JsonResponse
    {
        $latest = $this->checkpoints->latest();
        $from = $this->intParam($request, 'fromSeq') ?? $latest?->getSeq() ?? 1;
        $to = $this->intParam($request, 'toSeq');
        $result = $this->chain->verify($from, $to);
        $result['brokenAt'] ??= $this->checkCheckpoints($result['fromSeq'], $result['toSeq']);
        $offsite = $this->export->state();
        if ($result['brokenAt'] !== null) {
            $reason = $result['brokenAt']['reason'];
            $this->events->publish('audit.chain_broken', ['seq' => $result['brokenAt']['seq'], 'reason' => $reason], [], 'audit.chain_broken:'.$result['brokenAt']['seq'].':'.$reason);
            $this->audit->log('audit.chain_broken', ['result' => 'failure', 'severity' => 'critical', 'category' => 'audit', 'metadata' => ['seq' => $result['brokenAt']['seq'], 'reason' => $reason]]);
        }

        return $this->json([
            'ok' => $result['ok'] && $result['brokenAt'] === null,
            'fromSeq' => $result['fromSeq'],
            'toSeq' => $result['toSeq'],
            'events' => $result['events'],
            'checkedAt' => Wire::iso(new \DateTimeImmutable()),
            'lastCheckpointSeq' => $latest?->getSeq(),
            'brokenAt' => $result['brokenAt'],
            'offsite' => ['ok' => $offsite['enabled'] && $offsite['protected'] && $offsite['lagEvents'] < 1000 && $offsite['error'] === null, 'lastExportedSeq' => $offsite['lastExportedSeq'], 'lagEvents' => $offsite['lagEvents']],
        ]);
    }

    #[Op('GET', '/system/audit/checkpoints', 'listAuditCheckpoints', 'system.read')]
    public function listCheckpoints(Request $request): JsonResponse
    {
        $qb = $this->em->createQueryBuilder()->select('c')->from(\App\Entity\AuditCheckpoint::class, 'c');

        return $this->json(Page::from($request)->query($qb, 'c', [], ['seq' => 'c.seq'], '-seq', static fn (\App\Entity\AuditCheckpoint $c) => $c->toArray()));
    }

    #[Op('GET', '/system/audit/export', 'getAuditExport', 'system.read')]
    public function getExport(): JsonResponse
    {
        return $this->json($this->export->view());
    }

    #[Op('PUT', '/system/audit/export', 'setAuditExport', 'audit.manage')]
    public function setExport(Request $request): JsonResponse
    {
        $view = $this->export->set(Body::from($request));
        $this->audit->log('audit.export.changed', ['category' => 'audit', 'metadata' => ['type' => $view['type'], 'enabled' => $view['enabled'], 'credentials_set' => $view['credentialsSet']]]);

        return $this->json($view);
    }

    #[Op('POST', '/system/audit/export/test', 'testAuditExport', 'audit.manage')]
    public function testExport(): JsonResponse
    {
        $result = $this->export->test();
        $this->audit->log('audit.export.tested', ['category' => 'audit', 'result' => $result['ok'] ? 'success' : 'failure', 'metadata' => ['ok' => $result['ok']]]);
        $checkpoint = $this->checkpoints->create();
        $checkpoint !== null && $this->export->push($checkpoint);

        return $this->json($result);
    }

    /** Checkpoints inside the range must match the chain and carry a valid signature @return array<string, mixed>|null */
    private function checkCheckpoints(int $from, int $to): ?array
    {
        foreach ($this->em->getRepository(\App\Entity\AuditCheckpoint::class)->findBy([], ['seq' => 'ASC']) as $checkpoint) {
            if ($checkpoint->getSeq() < $from || $checkpoint->getSeq() > $to) {
                continue;
            }
            $stored = $this->em->getConnection()->fetchOne('SELECT hash FROM audit_events WHERE seq = ?', [$checkpoint->getSeq()]);
            if ($stored !== $checkpoint->getHash()) {
                return ['seq' => $checkpoint->getSeq(), 'reason' => 'hash_mismatch', 'expectedPrevHash' => null, 'actualPrevHash' => null];
            }
            if (!$this->checkpoints->signatureValid($checkpoint)) {
                return ['seq' => $checkpoint->getSeq(), 'reason' => 'checkpoint_signature_invalid', 'expectedPrevHash' => null, 'actualPrevHash' => null];
            }
        }

        return null;
    }

    private function intParam(Request $request, string $name): ?int
    {
        $raw = $request->query->get($name);
        if ($raw === null || $raw === '') {
            return null;
        }

        return is_numeric($raw) && (int) $raw >= 1 ? (int) $raw : throw ProblemException::invalid($name, 'positive integer');
    }

    /** @param \Closure(AuditEvent): array<string, mixed> $map */
    private function page(Request $request, QueryBuilder $qb, \Closure $map): array
    {
        return Page::from($request)->query($qb, 'e', ['e.action', 'e.actorId', 'e.resourceId'], ['seq' => 'e.seq', 'timestamp' => 'e.at'], '-seq', $map);
    }

    private function filtered(Request $request, QueryBuilder $qb, bool $operator): QueryBuilder
    {
        $filters = ['layer' => 'e.layer', 'severity' => 'e.severity', 'category' => 'e.category', 'result' => 'e.result', 'actorType' => 'e.actorType', 'actorId' => 'e.actorId', 'projectId' => 'e.projectId',
            'resourceType' => 'e.resourceType', 'resourceId' => 'e.resourceId', 'requestId' => 'e.requestId'];
        $operator && $filters += ['customerId' => 'e.customerId', 'subscriptionId' => 'e.subscriptionId', 'nodeId' => 'e.nodeId'];
        foreach ($filters as $name => $field) {
            if (is_string($value = $request->query->get($name)) && $value !== '') {
                $qb->andWhere("{$field} = :f_{$name}")->setParameter("f_{$name}", $value);
            }
        }
        if (is_string($action = $request->query->get('action')) && $action !== '') {
            str_ends_with($action, '*')
                ? $qb->andWhere("e.action LIKE :f_action ESCAPE '\\'")->setParameter('f_action', addcslashes(substr($action, 0, -1), '%_\\').'%')
                : $qb->andWhere('e.action = :f_action')->setParameter('f_action', $action);
        }
        foreach (['from' => '>=', 'to' => '<='] as $bound => $operatorSign) {
            if (is_string($value = $request->query->get($bound)) && $value !== '') {
                try {
                    $qb->andWhere("e.at {$operatorSign} :f_{$bound}")->setParameter("f_{$bound}", new \DateTimeImmutable($value));
                } catch (\Exception) {
                    throw ProblemException::invalid($bound, 'RFC 3339 time');
                }
            }
        }

        return $qb;
    }

    /**
     * The event as a customer sees it: no `node_id`; address and session only of the viewer's own events; support and system actors by role
     * (the grant id stays in the metadata); only customer-suitable metadata keys.
     *
     * @param array<string, mixed> $event
     *
     * @return array<string, mixed>
     */
    public static function customerView(array $event, string $viewerId): array
    {
        unset($event['node_id']);
        $actor = $event['actor'];
        if (in_array($actor['type'], ['support', 'system'], true)) {
            $event['actor'] = ['type' => $actor['type'], 'id' => $actor['type'], 'on_behalf_of' => null];
        }
        if (!($actor['type'] === 'user' && $actor['id'] === $viewerId)) {
            $event['source'] = ['ip' => null, 'session_id' => null, 'token_id' => null];
        }
        $metadata = array_intersect_key((array) $event['metadata'], array_flip(self::CUSTOMER_METADATA));
        $event['metadata'] = $metadata === [] ? new \stdClass() : $metadata;

        return $event;
    }
}
