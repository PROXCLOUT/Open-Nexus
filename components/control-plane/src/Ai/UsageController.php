<?php

declare(strict_types=1);

namespace App\Ai;

use App\Api\ApiController;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Entity\AiUsage;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** KI consumption per month: operators see everything, customers only their own customer/subscriptions (the filters are narrowed to that). */
final class UsageController extends ApiController
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    #[Op('GET', '/ai/usage', 'getAiUsage', 'ai.usage.read')]
    public function usage(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $month = $request->query->get('month', gmdate('Y-m'));
        is_string($month) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1 || throw ProblemException::invalid('month', 'YYYY-MM');
        $filter = function (QueryBuilder $qb) use ($request, $user, $month): QueryBuilder {
            $qb->where('u.period = :month')->setParameter('month', $month);
            foreach (['customerId' => 'customerId', 'subscriptionId' => 'subscriptionId', 'modelId' => 'modelId'] as $param => $field) {
                is_string($value = $request->query->get($param)) && $qb->andWhere("u.{$field} = :f_{$param}")->setParameter('f_'.$param, $value);
            }
            $grants = $user->grants();
            if (!$grants->operator) {
                $qb->andWhere('(u.customerId IN (:vis_c) OR u.subscriptionId IN (:vis_s))')
                    ->setParameter('vis_c', array_keys($grants->customers) ?: [''])
                    ->setParameter('vis_s', array_keys($grants->subscriptions) ?: ['']);
            }

            return $qb;
        };

        $sum = $filter($this->em->createQueryBuilder()->select('COALESCE(SUM(u.requests),0) AS requests, COALESCE(SUM(u.tokensIn),0) AS tokensIn, COALESCE(SUM(u.tokensOut),0) AS tokensOut, COALESCE(SUM(u.costMicro),0) AS cost')->from(AiUsage::class, 'u'))->getQuery()->getSingleResult();
        $page = Page::from($request)->query($filter($this->em->createQueryBuilder()->select('u')->from(AiUsage::class, 'u')), 'u', [], ['tokensIn' => 'u.tokensIn', 'tokensOut' => 'u.tokensOut', 'requests' => 'u.requests'], '-tokensIn', static fn (AiUsage $u) => $u->toArray());

        return $this->json($page + ['month' => $month, 'totals' => ['requests' => (int) $sum['requests'], 'tokensIn' => (int) $sum['tokensIn'], 'tokensOut' => (int) $sum['tokensOut'], 'costEur' => round((int) $sum['cost'] / 1_000_000, 6)]]);
    }
}
