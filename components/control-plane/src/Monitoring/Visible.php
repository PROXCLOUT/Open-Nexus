<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Entity\Subscription;
use App\Entity\User;
use App\Security\Visibility;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/** The SQL side of `Grants::canSee` for the monitoring tables, which carry `subscriptionId` (null = platform: operators only). */
final readonly class Visible
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** Restricts a query on a table with `subscriptionId` (and, for project-bound tokens, `projectId`) to what the user may see. */
    public function restrict(QueryBuilder $qb, string $alias, User $user, bool $hasProject = true): QueryBuilder
    {
        $grants = $user->grants();
        if ($grants->operator) {
            return $qb;
        }
        $subscriptions = Visibility::subscriptions($this->em->createQueryBuilder()->select('s.id')->from(Subscription::class, 's'), 's', $user)->getQuery()->getSingleColumnResult();
        $qb->andWhere("{$alias}.subscriptionId IN (:vis_subs)")->setParameter('vis_subs', $subscriptions ?: ['']);
        if ($grants->projectId !== null && $hasProject) {
            $qb->andWhere("{$alias}.projectId = :vis_project")->setParameter('vis_project', $grants->projectId);
        }

        return $qb;
    }
}
