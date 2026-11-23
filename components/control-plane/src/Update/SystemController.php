<?php

declare(strict_types=1);

namespace App\Update;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\AuditEntry;
use App\Entity\User;
use App\Job\JobQueue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Operator area: audit log, updates and maintenance window (all `system.*`). */
final class SystemController extends ApiController
{
    public function __construct(
        private readonly UpdateChecker $updates,
        private readonly MaintenanceSettings $maintenance,
        private readonly JobQueue $jobs,
        private readonly Audit $audit,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Op('GET', '/system/audit', 'listAudit', 'system.read')]
    public function audit(Request $request): JsonResponse
    {
        $qb = $this->em->createQueryBuilder()->select('a')->from(AuditEntry::class, 'a');
        foreach (['actor' => 'a.actor', 'customerId' => 'a.customerId', 'subscriptionId' => 'a.subscriptionId'] as $filter => $field) {
            if (is_string($value = $request->query->get($filter))) {
                $qb->andWhere("{$field} = :{$filter}")->setParameter($filter, $value);
            }
        }
        if (is_string($action = $request->query->get('action'))) {
            str_ends_with($action, '*')
                ? $qb->andWhere('a.action LIKE :action')->setParameter('action', addcslashes(substr($action, 0, -1), '%_\\').'%')
                : $qb->andWhere('a.action = :action')->setParameter('action', $action);
        }
        foreach (['from' => '>=', 'to' => '<='] as $bound => $operator) {
            if (is_string($value = $request->query->get($bound))) {
                try {
                    $qb->andWhere("a.at {$operator} :{$bound}")->setParameter($bound, new \DateTimeImmutable($value));
                } catch (\Exception) {
                    throw ProblemException::invalid($bound, 'RFC 3339 time');
                }
            }
        }

        return $this->json(Page::from($request)->query($qb, 'a', ['a.actor', 'a.action', 'a.target'], ['at' => 'a.at'], '-at', static fn (AuditEntry $e) => $e->toArray()));
    }

    #[Op('GET', '/system/updates', 'getUpdateStatus', 'system.read')]
    public function status(): JsonResponse
    {
        return $this->json($this->updates->status());
    }

    #[Op('POST', '/system/updates/check', 'checkUpdates', 'system.update')]
    public function check(): JsonResponse
    {
        $this->updates->check();

        return $this->json($this->updates->status());
    }

    #[Op('PUT', '/system/updates/channel', 'setUpdateChannel', 'system.update')]
    public function channel(Request $request): JsonResponse
    {
        $this->updates->switchChannel(Body::from($request)->enum('channel', Channel::class));

        return $this->json($this->updates->status());
    }

    #[Op('POST', '/system/updates/apply', 'applyUpdate', 'system.update')]
    public function apply(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $available = $this->updates->status()['available'] ?? throw ProblemException::notFound('update.none_available');
        $version = $available['version'];
        $body = Body::from($request);
        if ($body->confirmed() && $body->string('version', 1, 64) !== $version) { // confirm only what the operator saw
            throw ProblemException::conflict('update.version_changed', ['available' => $version]);
        }

        return $this->planOrJob($request, Plan::systemUpdate($version), fn () => $this->jobs->enqueue(
            'system.update', $user, 'host', ['version' => $version], null, ['type' => 'system', 'id' => 'host'],
        ));
    }

    #[Op('POST', '/system/updates/postpone', 'postponeUpdates', 'system.update')]
    public function postpone(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $body = Body::from($request);
        try {
            $until = new \DateTimeImmutable($body->string('until'));
        } catch (\Exception) {
            throw ProblemException::invalid('until', 'RFC 3339 time');
        }
        $this->updates->postpone($until, $body->optionalString('reason', 1, 500) ?? '');
        $this->audit->record($user->getEmail(), 'system.updates.postpone', 'host', ['until' => $until->format(DATE_ATOM)]);
        $this->em->flush();

        return $this->json($this->updates->status());
    }

    #[Op('DELETE', '/system/updates/postpone', 'cancelUpdatePostponement', 'system.update')]
    public function cancelPostponement(#[CurrentUser] User $user): JsonResponse
    {
        $this->updates->cancelPostponement();
        $this->audit->record($user->getEmail(), 'system.updates.unpostpone', 'host');
        $this->em->flush();

        return $this->json($this->updates->status());
    }

    #[Op('GET', '/system/maintenance', 'getMaintenance', 'system.read')]
    public function maintenance(): JsonResponse
    {
        return $this->json($this->maintenance->get());
    }

    #[Op('PUT', '/system/maintenance', 'setMaintenance', 'system.update')]
    public function setMaintenance(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $saved = $this->maintenance->save(Body::from($request)->all());
        $this->audit->record($user->getEmail(), 'system.maintenance.update', 'host', $saved);
        $this->em->flush();

        return $this->json($saved);
    }
}
