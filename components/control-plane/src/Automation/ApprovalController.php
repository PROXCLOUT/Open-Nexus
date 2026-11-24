<?php

declare(strict_types=1);

namespace App\Automation;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Approval;
use App\Entity\User;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The approvals inbox: whoever holds `approval.decide` at the subscription of the automation (operators for platform automations) sees and decides.
 * Open ones that ran out are closed here as well as by the clock (`nexus:automations:tick`), so nobody can approve a stale request.
 */
final class ApprovalController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly Engine $engine,
        private readonly Audit $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Op('GET', '/approvals', 'listApprovals', 'approval.decide')]
    public function list(Request $request): JsonResponse
    {
        $page = Page::from($request);
        $status = $request->query->get('status', Approval::PENDING);
        in_array($status, [Approval::PENDING, Approval::APPROVED, Approval::REJECTED, Approval::EXPIRED], true) || throw ProblemException::invalid('status', 'pending, approved, rejected or expired');
        $qb = $this->em->createQueryBuilder()->select('a')->from(Approval::class, 'a')->where('a.status = :s')->setParameter('s', $status);
        foreach (['subscriptionId', 'automationId'] as $filter) {
            if (is_string($request->query->get($filter))) {
                $qb->andWhere("a.{$filter} = :{$filter}")->setParameter($filter, $request->query->get($filter));
            }
        }
        $sort = $page->sortField(['requestedAt'], '-requestedAt');
        $qb->orderBy('a.requestedAt', str_starts_with($sort, '-') ? 'DESC' : 'ASC');
        $visible = array_values(array_filter($qb->getQuery()->getResult(), fn (Approval $a) => $this->access->can('approval.decide', $a)));

        return $this->json($page->slice(array_map(static fn (Approval $a) => $a->toArray(), $visible), static fn (array $a) => $a['automationName'].' '.$a['message']));
    }

    #[Op('GET', '/approvals/{approvalId}', 'getApproval', 'approval.decide')]
    public function show(string $approvalId): JsonResponse
    {
        return $this->json($this->access->load(Approval::class, $approvalId)->toArray());
    }

    #[Op('POST', '/approvals/{approvalId}/approve', 'approveApproval', 'approval.decide')]
    public function approve(string $approvalId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->decide($approvalId, Approval::APPROVED, $request, $user);
    }

    #[Op('POST', '/approvals/{approvalId}/reject', 'rejectApproval', 'approval.decide')]
    public function reject(string $approvalId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->decide($approvalId, Approval::REJECTED, $request, $user);
    }

    private function decide(string $approvalId, string $status, Request $request, User $user): JsonResponse
    {
        $approval = $this->access->load(Approval::class, $approvalId);
        if ($approval->isPending() && $approval->getExpiresAt() <= $this->clock->now()) {
            $this->engine->decide($approval, Approval::EXPIRED, null, null);
        }
        $approval->getStatus() === Approval::EXPIRED && throw ProblemException::conflict('approval.expired');
        $approval->isPending() || throw ProblemException::conflict('approval.already_decided');
        $comment = Body::from($request)->optionalString('comment', 1, 1000);

        $this->engine->decide($approval, $status, $user->getEmail(), $comment);
        $this->audit->recordIds($user->getEmail(), 'automation.approval_'.$status, $approval->getId(), ['automation_id' => $approval->getAutomationId(), 'run_id' => $approval->getRunId(), 'step_id' => $approval->getStepId(), 'with_comment' => $comment !== null], $approval->customerId() ?: null, $approval->subscriptionId());

        return $this->json($approval->toArray());
    }
}
